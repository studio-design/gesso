<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use Closure;
use Faker\Generator;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiPathMatcher;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\UnresolvedRef;
use Studio\Gesso\Validation\Request\CollectionResult;
use Studio\Gesso\Validation\Request\ParameterCollector;
use Studio\Gesso\Validation\Request\RequestBodyValidationResult;
use Studio\Gesso\Validation\Request\RequestBodyValidator;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Studio\Gesso\Validation\Support\ParameterStyle;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use ValueError;
use WeakMap;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function get_object_vars;
use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_ends_with;
use function strtoupper;
use function ucfirst;

/**
 * Generate N happy-path request cases for a single (method, path) operation
 * in an OpenAPI spec. Framework-agnostic — the Laravel adapter wraps this in
 * a trait, but the same primitive can be used from PSR-7 / Symfony tests.
 *
 * Path resolution: the user's `$path` may be either the spec template form
 * (`/v1/pets/{petId}`) or a concrete URI (`/api/v1/pets/123`). Both resolve
 * via {@see OpenApiPathMatcher} configured with the loader's stripPrefixes.
 * The matcher's captured variables are intentionally discarded — values for
 * `in:path` parameters are always (re)generated from the operation's spec
 * so callers never depend on whichever URI form they passed.
 *
 * Only JSON-compatible and `application/x-www-form-urlencoded` request
 * bodies and schema-form parameters are generated; unsupported
 * media/parameter forms fail loudly.
 */
final class OpenApiEndpointExplorer
{
    private const DEFAULT_BODY_CONTENT_TYPE = 'application/json';

    /**
     * @throws InvalidArgumentException when $cases < 1, the spec path is not
     *                                  found, or the operation is not declared.
     */
    public static function explore(
        string $specName,
        string $method,
        string $path,
        int $cases = 30,
        ?int $seed = null,
        QuerySyntax $querySyntax = QuerySyntax::OpenApi,
    ): ExplorationCases {
        return self::buildValidCases($specName, $method, $path, $cases, $seed, $querySyntax)[0];
    }

    /**
     * Generate request cases that each violate one identified schema keyword.
     * Expected response classes are explicit by design: negative contract
     * tests must assert the documented client-error behavior, not merely
     * accept every response that is not a 5xx.
     *
     * A parameter mutation is kept only when the request, written in
     * `$querySyntax` and read back the way its receiver reads it, still
     * violates the mutated keyword on that parameter.
     *
     * @param list<int> $expectedStatusClasses
     */
    public static function exploreInvalid(
        string $specName,
        string $method,
        string $path,
        array $expectedStatusClasses,
        int $cases = 30,
        ?int $seed = null,
        QuerySyntax $querySyntax = QuerySyntax::OpenApi,
    ): ExplorationCases {
        if ($expectedStatusClasses === []) {
            throw new InvalidArgumentException('exploreInvalid() requires at least one expected HTTP status class.');
        }
        foreach ($expectedStatusClasses as $statusClass) {
            if ($statusClass < 1 || $statusClass > 5) {
                throw new InvalidArgumentException(sprintf('Expected HTTP status class must be between 1 and 5, got %d.', $statusClass));
            }
        }

        [$validCases, $bodySchema, $parameterSchemas, $bodyRequired, $bodyWire, $wire, $parameters] = self::buildValidCases($specName, $method, $path, $cases, $seed, $querySyntax);
        $faker = SchemaDataGenerator::createFaker($seed);
        $built = [];
        $turns = [];

        foreach ($validCases as $index => $validCase) {
            $targets = [];
            if ($bodyRequired) {
                $targets[] = [
                    'location' => 'body',
                    'name' => null,
                    'mutation' => new SchemaMutation(null, 'required', ''),
                    'remove' => true,
                ];
            }
            if ($bodySchema !== null) {
                try {
                    foreach (SchemaMutationGenerator::generate($bodySchema, 100, $faker, $index) as $mutation) {
                        // A form carries strings, drops empty / null fields
                        // and reads a lone value as a one-item list, so a
                        // mutation can turn valid on the wire or break
                        // another constraint (#1122). So can one of a
                        // constraint only the finite form has.
                        if ($bodyWire !== null && !ParameterWireCheck::reported(self::violated($bodyWire($validCase->withBody($mutation->value))), $mutation)) {
                            continue;
                        }
                        $targets[] = ['location' => 'body', 'name' => null, 'mutation' => $mutation, 'remove' => false];
                    }
                } catch (InvalidArgumentException) {
                    // Try parameter constraints before declaring the operation unsupported.
                }
            }
            foreach ($parameterSchemas as $parameter) {
                // An absent path parameter leaves the literal `{name}` in the
                // URI, which the route reads as a valid value (#839).
                $removal = new SchemaMutation(null, 'required', '');
                if ($parameter['required'] && $parameter['in'] !== 'path' && $wire->rejects($validCase, $parameter['in'], $parameter['name'], $removal, remove: true)) {
                    $targets[] = [
                        'location' => $parameter['in'],
                        'name' => $parameter['name'],
                        'mutation' => $removal,
                        'remove' => true,
                    ];
                }

                try {
                    /** @var WeakMap<SchemaMutation, ?bool> $judged */
                    $judged = new WeakMap();
                    $judge = static fn(SchemaMutation $mutation): ?bool => $judged[$mutation] = $wire->judged($validCase, $parameter['in'], $parameter['name'], $mutation);
                    foreach (SchemaMutationGenerator::generate($parameter['schema'], 100, $faker, $index, textOnWire: true, judge: $judge) as $mutation) {
                        // Keep a mutation only if the request as written and
                        // read back still breaks that keyword on this
                        // parameter: values vanish (#840), delimiters split,
                        // and a lone value reads as a one-item list (#843).
                        // A verdict the generator already took stands.
                        if (($judged[$mutation] ?? null) !== true && !$wire->rejects($validCase, $parameter['in'], $parameter['name'], $mutation)) {
                            continue;
                        }
                        $targets[] = [
                            'location' => $parameter['in'],
                            'name' => $parameter['name'],
                            'mutation' => $mutation,
                            'remove' => false,
                        ];
                    }
                } catch (InvalidArgumentException) {
                    // This parameter has no supported deterministic mutation.
                }
            }

            if ($targets === []) {
                throw new InvalidArgumentException(sprintf(
                    "Operation %s '%s' in spec '%s' has no supported invalid mutation target.",
                    strtoupper($method),
                    $validCase->matchedPath,
                    $specName,
                ));
            }

            // The number of form targets can follow the parity of $index, where
            // `$index % $count` never reaches some of them: rotate per number.
            // Every other operation keeps the cases its replay tokens name.
            $count = count($targets);
            $turn = $bodyWire === null ? $index : $turns[$count] = ($turns[$count] ?? -1) + 1;
            $target = $targets[$turn % $count];
            /** @var SchemaMutation $mutation */
            $mutation = $target['mutation'];
            $mutated = $target['remove'] === true
                ? self::removeInput($validCase, $target['location'], $target['name'], $wire)
                : match ($target['location']) {
                    'body' => $validCase->withBody($mutation->value),
                    'query' => $validCase->withQuery(self::replaceValue($validCase->query, $target['name'], $mutation->value)),
                    'header' => $validCase->withHeaders(self::replaceValue($validCase->headers, $target['name'], $mutation->value)),
                    'path' => $validCase->withPathParams(self::replaceValue($validCase->pathParams, $target['name'], $mutation->value)),
                    'cookie' => $validCase->withCookies($wire->cookies()->with($validCase, (string) $target['name'], $mutation->value, false) ?? $validCase->cookies),
                    default => $validCase,
                };
            $invalid = new ExploredCase(
                $mutated->body,
                $mutated->query,
                $mutated->headers,
                $mutated->pathParams,
                $mutated->method,
                $mutated->matchedPath,
                ExplorationCaseKind::Invalid,
                $mutation->keyword,
                $target['location'] . $mutation->pointer,
                $expectedStatusClasses,
                $seed,
                $index,
                cookies: $mutated->cookies,
                contentType: $mutated->contentType,
                parameters: $parameters,
                querySyntax: $querySyntax,
                targetParameter: $target['name'],
            );
            // The mutated cookies are generated too: curlSnippet() shows them.
            $built[] = $mutated->cookies === [] ? $invalid : $invalid->withGeneratedCookies($mutated->cookies);
        }

        return new ExplorationCases($built);
    }

    /**
     * Generate cases that carry only concrete path-parameter values — no
     * body, query, or headers. Contract probes that dispatch a different
     * method against the path (issue #439) only need a concrete URI, so the
     * generatability of a documented operation's body, query, and header
     * inputs must not gate them. Fails loudly only when a required path
     * parameter cannot be generated — a real inability to construct a URI.
     *
     * @internal probe-construction primitive for the named contract checks (src/Contract), not public API
     *
     * @throws InvalidArgumentException when $cases < 1, the spec path is not
     *                                  found, the operation is not declared,
     *                                  or a path parameter is not generatable.
     */
    public static function exploreUriOnly(
        string $specName,
        string $method,
        string $path,
        int $cases = 1,
        ?int $seed = null,
        QuerySyntax $querySyntax = QuerySyntax::OpenApi,
    ): ExplorationCases {
        [$spec, $methodEnum, $matchedPath, $pathSpec, $operation] = self::resolveOperationContext($specName, $method, $path, $cases);

        $version = OpenApiVersion::fromSpec($spec);
        $jsonSchemaDialect = OpenApiSchemaDialect::fromSpec($spec, $version);
        /** @var list<array<string, mixed>> $parameters */
        $parameters = self::generatableParameters(ParameterCollector::collect($methodEnum->value, $matchedPath, $pathSpec, $operation, $version), $specName);
        $pathParameters = array_values(array_filter($parameters, static fn(array $p): bool => ($p['in'] ?? null) === 'path'));
        self::assertParametersGeneratable($pathParameters, $methodEnum->value, $matchedPath, $specName, $version);
        $wire = ParameterWireCheck::shared($specName, $parameters, $methodEnum->value, $matchedPath, $version, $jsonSchemaDialect, $querySyntax, pathOnly: true);

        $faker = SchemaDataGenerator::createFaker($seed);
        $built = [];
        $converted = [];
        for ($i = 0; $i < $cases; $i++) {
            $case = new ExploredCase(
                body: null,
                query: [],
                headers: [],
                pathParams: self::generateParameterValues($pathParameters, 'path', $version, $jsonSchemaDialect, $faker, $i, $converted),
                method: $methodEnum,
                matchedPath: $matchedPath,
                seed: $seed,
                caseIndex: $i,
                parameters: $parameters,
                querySyntax: $querySyntax,
            );
            self::assertSendable($wire->errors($case), $methodEnum->value, $matchedPath, $specName, $i);
            $built[] = $case;
        }

        return new ExplorationCases($built);
    }

    /**
     * Names of the operation's `required: true` `in: header` parameters, in
     * collection order. Reserved header names (`Accept` / `Content-Type` /
     * `Authorization`) never appear: {@see ParameterCollector} drops them per
     * OAS §4.7.12.1, so a generated valid case carries no value to omit for
     * them either.
     *
     * @internal probe-construction primitive for the named contract checks (src/Contract), not public API
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException when the method is unsupported, the
     *                                  spec path is not found, or the
     *                                  operation is not declared.
     */
    public static function requiredHeaderNames(string $specName, string $method, string $path): array
    {
        [$spec, $methodEnum, $matchedPath, $pathSpec, $operation] = self::resolveOperationContext($specName, $method, $path, 1);

        $names = [];
        foreach (ParameterCollector::collect($methodEnum->value, $matchedPath, $pathSpec, $operation, OpenApiVersion::fromSpec($spec))->parameters as $parameter) {
            if (($parameter['in'] ?? null) !== 'header' || ($parameter['required'] ?? false) !== true) {
                continue;
            }
            $name = $parameter['name'] ?? null;
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Whether the operation's cases carry a generated body. A case whose body
     * is null is then a JSON `null` body, unless it is the missing-required-body
     * probe; otherwise it is a request without a body.
     *
     * @internal for `gesso fuzz:export`, which must tell the two apart.
     */
    public static function generatesRequestBody(string $specName, string $method, string $path): bool
    {
        return self::schemasForOperation($specName, $method, $path)[0] !== null;
    }

    /**
     * The check that reads the operation's cases back as `$querySyntax`'s
     * receiver does.
     *
     * @internal for the Link follow-up re-check and the contract checks, not public API
     */
    public static function wireCheck(string $specName, string $method, string $path, QuerySyntax $querySyntax): ParameterWireCheck
    {
        [$spec, $methodEnum, $matchedPath, $pathSpec, $operation] = self::resolveOperationContext($specName, $method, $path, 1);
        $version = OpenApiVersion::fromSpec($spec);
        /** @var list<array<string, mixed>> $parameters */
        $parameters = self::generatableParameters(ParameterCollector::collect($methodEnum->value, $matchedPath, $pathSpec, $operation, $version), $specName);

        return ParameterWireCheck::shared($specName, $parameters, $methodEnum->value, $matchedPath, $version, OpenApiSchemaDialect::fromSpec($spec, $version), $querySyntax);
    }

    /**
     * Refuse a case whose parameters do not reach the server as generated,
     * or that the validators would not accept as read back.
     *
     * @param list<string> $problems
     *
     * @throws InvalidArgumentException
     */
    private static function assertSendable(array $problems, string $method, string $matchedPath, string $specName, int $caseIndex): void
    {
        if ($problems === []) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            "Operation %s '%s' in spec '%s': generated case %d cannot be sent in its parameters' declared style (%s). "
            . 'The explorer cannot synthesize these parameters — skip this operation.',
            $method,
            $matchedPath,
            $specName,
            $caseIndex,
            implode('; ', $problems),
        ));
    }

    /**
     * For a form body, a check that judges a case the way the runtime
     * validator judges what it receives: the body serialized as a form and
     * read back through {@see RequestBodyValidator} — coercion, `encoding`,
     * and dropped empty / null fields included. A JSON body needs it only
     * when its schema is recursive: cases are generated from a finite form of
     * it. Otherwise null. The closure returns the validator's result, or null
     * when the body is not a form-serializable object at all.
     *
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $spec
     *
     * @return null|Closure(ExploredCase): ?RequestBodyValidationResult
     */
    private static function bodyWireCheck(
        string $contentType,
        bool $recursive,
        string $specName,
        array $operation,
        OpenApiVersion $version,
        string $jsonSchemaDialect,
        array $spec,
    ): ?Closure {
        $form = $contentType === FormBodyDecoder::URLENCODED;
        if (!$form && !$recursive) {
            return null;
        }

        $validator = new RequestBodyValidator(new SchemaValidatorRunner(20));

        return static function (ExploredCase $case) use ($form, $validator, $specName, $operation, $version, $jsonSchemaDialect, $spec): ?RequestBodyValidationResult {
            try {
                $wire = $case->bodyAsString();
            } catch (LogicException) {
                return null;
            }

            return $validator->validate(
                $specName,
                $case->method->value,
                $case->matchedPath,
                $operation,
                match (true) {
                    !$form => DecodedBody::fromJsonValue(json_decode($wire)),
                    // The adapters read an empty form body as absent; so does this check.
                    $wire === '' => DecodedBody::absent(),
                    default => DecodedBody::present($wire),
                },
                $case->contentType,
                $version,
                new DiscriminatorContext($spec, true),
                $jsonSchemaDialect,
            );
        };
    }

    /**
     * The keyword and instance pointer of each violation, as
     * {@see ParameterWireCheck::reported()} takes them. The validator reports
     * a failed composition through its branches only, so the outermost one a
     * violation sits in is listed too.
     *
     * @return list<array{string, string}>
     */
    private static function violated(?RequestBodyValidationResult $result): array
    {
        $violated = [];
        foreach ($result->violations ?? [] as $violation) {
            $violated[] = [(string) $violation->keyword, $violation->instancePath];
            if (preg_match('#^((?:/properties/[^/]*)*)/(allOf|anyOf|oneOf)/#', (string) $violation->schemaPointer, $match) === 1) {
                $violated[] = [$match[2], (string) preg_replace('#/properties(/[^/]*)#', '$1', $match[1])];
            }
        }

        return $violated;
    }

    /**
     * The valid cases, and what {@see self::exploreInvalid()} mutates them
     * with, from one resolution of the operation: the request body schema,
     * the converted schema of each schema-form parameter (collection order),
     * whether a body is required, the body wire check, the parameter wire
     * check, and the collected parameters.
     *
     * @return array{0: ExplorationCases, 1: null|array<string, mixed>, 2: list<array{in: string, name: string, required: bool, schema: array<string, mixed>}>, 3: bool, 4: null|Closure(ExploredCase): ?RequestBodyValidationResult, 5: ParameterWireCheck, 6: list<array<string, mixed>>}
     */
    private static function buildValidCases(
        string $specName,
        string $method,
        string $path,
        int $cases,
        ?int $seed,
        QuerySyntax $querySyntax,
    ): array {
        [$spec, $methodEnum, $matchedPath, $pathSpec, $operation] = self::resolveOperationContext($specName, $method, $path, $cases);
        $methodUpper = $methodEnum->value;

        $version = OpenApiVersion::fromSpec($spec);
        $jsonSchemaDialect = OpenApiSchemaDialect::fromSpec($spec, $version);
        [$declaredSchema, $bodyContentType] = self::extractRequestBodySchema($operation, $version, $methodUpper, $matchedPath, $specName, $jsonSchemaDialect, $spec);
        $bodySchema = $declaredSchema === null ? null : FiniteSchema::of($declaredSchema);
        $bodyWire = self::bodyWireCheck($bodyContentType, $bodySchema !== $declaredSchema, $specName, $operation, $version, $jsonSchemaDialect, $spec);
        /** @var list<array<string, mixed>> $parameters */
        $parameters = self::generatableParameters(ParameterCollector::collect($methodUpper, $matchedPath, $pathSpec, $operation, $version), $specName);
        $sendsCookies = self::assertParametersGeneratable($parameters, $methodUpper, $matchedPath, $specName, $version);
        $wire = ParameterWireCheck::shared($specName, $parameters, $methodUpper, $matchedPath, $version, $jsonSchemaDialect, $querySyntax);

        $faker = SchemaDataGenerator::createFaker($seed);
        $built = [];
        $converted = [];
        for ($i = 0; $i < $cases; $i++) {
            $body = $declaredSchema === null ? null : FiniteSchema::generate($declaredSchema, $bodySchema, $faker, $i);
            $query = self::withoutOptionalEmptyValues(self::generateParameterValues($parameters, 'query', $version, $jsonSchemaDialect, $faker, $i, $converted), $parameters, 'query');
            $headers = self::withoutOptionalEmptyValues(self::generateParameterValues($parameters, 'header', $version, $jsonSchemaDialect, $faker, $i, $converted), $parameters, 'header');
            $pathParams = self::generateParameterValues($parameters, 'path', $version, $jsonSchemaDialect, $faker, $i, $converted);
            $case = new ExploredCase(
                body: $body,
                query: $query,
                headers: $headers,
                pathParams: $pathParams,
                method: $methodEnum,
                matchedPath: $matchedPath,
                seed: $seed,
                caseIndex: $i,
                contentType: $bodyContentType,
                parameters: $parameters,
                querySyntax: $querySyntax,
            );
            // A value the schema accepts can still be inexpressible as a form
            // (a required empty list, a part `encoding` the generator does
            // not apply, a null body that goes out empty) — fail loudly rather
            // than dispatch a broken case.
            $wireErrors = $bodyWire === null ? [] : $bodyWire($case)?->errors;
            if ($wireErrors !== []) {
                throw new InvalidArgumentException(sprintf(
                    "Operation %s '%s' in spec '%s': generated case %d does not satisfy the request body schema "
                    . ($bodyContentType === FormBodyDecoder::URLENCODED
                        ? 'once form-encoded (%s). The explorer cannot synthesize this form body — skip this operation.'
                        : '(%s). The explorer cannot synthesize a body for this recursive schema — skip this operation.'),
                    $methodUpper,
                    $matchedPath,
                    $specName,
                    $i,
                    $wireErrors === null ? 'not a form object' : implode('; ', $wireErrors),
                ));
            }
            self::assertSendable($wire->errors($case), $methodUpper, $matchedPath, $specName, $i);
            $built[] = $case;
        }
        // Cookies are drawn after every other value, so adding a cookie
        // parameter leaves the other values of a seed as they were.
        if ($sendsCookies) {
            foreach ($built as $i => $case) {
                [$cookies, $problems] = $wire->cookies()->valid(self::withoutOptionalEmptyValues(self::generateParameterValues($parameters, 'cookie', $version, $jsonSchemaDialect, $faker, $i, $converted), $parameters, 'cookie'));
                self::assertSendable($problems, $methodUpper, $matchedPath, $specName, $i);
                $built[$i] = $case->withGeneratedCookies($cookies);
            }
        }

        $parameterSchemas = [];
        foreach ($parameters as $index => $parameter) {
            if (!is_string($parameter['in'] ?? null) || !is_string($parameter['name'] ?? null) || !is_array($parameter['schema'] ?? null)) {
                continue;
            }
            $parameterSchemas[] = [
                'in' => $parameter['in'],
                'name' => $parameter['name'],
                'required' => ($parameter['required'] ?? false) === true || $parameter['in'] === 'path',
                'schema' => FiniteSchema::of($converted[$index] ?? OpenApiSchemaConverter::convert($parameter['schema'], $version, SchemaContext::Request, null, $jsonSchemaDialect)),
            ];
        }

        return [
            new ExplorationCases($built),
            $bodySchema,
            $parameterSchemas,
            ($operation['requestBody']['required'] ?? false) === true,
            $bodyWire,
            $wire,
            $parameters,
        ];
    }

    /**
     * Resolve the shared generation context: loaded spec, method enum, spec
     * path template, path item, and operation node — failing loudly on an
     * invalid case count, unsupported method, unknown path, or undeclared
     * operation.
     *
     * @return array{0: array<string, mixed>, 1: HttpMethod, 2: string, 3: array<string, mixed>, 4: array<string, mixed>}
     */
    private static function resolveOperationContext(
        string $specName,
        string $method,
        string $path,
        int $cases,
    ): array {
        if ($cases < 1) {
            throw new InvalidArgumentException(sprintf(
                'OpenApiEndpointExplorer::explore() requires cases >= 1, got %d.',
                $cases,
            ));
        }

        $methodUpper = strtoupper($method);

        try {
            $methodEnum = HttpMethod::from($methodUpper);
        } catch (ValueError) {
            throw new InvalidArgumentException(sprintf(
                "Unsupported HTTP method '%s' — explorer accepts %s.",
                $method,
                implode(', ', array_map(static fn(HttpMethod $m): string => $m->value, HttpMethod::cases())),
            ));
        }

        $spec = OpenApiSpecLoader::loadConfined($specName);
        /** @var array<string, mixed> $paths */
        $paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];

        if (($paths[$path] ?? null) instanceof UnresolvedRef) {
            throw $paths[$path]->exception($specName);
        }
        $matchedPath = self::resolveMatchedPath($paths, $methodUpper, $path, OpenApiSpecLoader::serverBasePaths($specName));
        if ($matchedPath === null) {
            throw new InvalidArgumentException(sprintf(
                "Path '%s' is not declared in OpenAPI spec '%s'.",
                $path,
                $specName,
            ));
        }

        /** @var array<string, mixed> $pathSpec */
        $pathSpec = is_array($paths[$matchedPath] ?? null) ? $paths[$matchedPath] : [];
        $resolvedOperation = OpenApiOperationResolver::resolve($pathSpec, $methodUpper);
        $operation = $resolvedOperation['operation'];
        if ($operation instanceof UnresolvedRef) {
            throw $operation->exception($specName);
        }
        if (!$resolvedOperation['found'] || !is_array($operation)) {
            throw new InvalidArgumentException(sprintf(
                "Operation %s '%s' is not declared in OpenAPI spec '%s'.",
                $methodUpper,
                $matchedPath,
                $specName,
            ));
        }

        return [$spec, $methodEnum, $matchedPath, $pathSpec, $operation];
    }

    /**
     * @return array{0: null|array<string, mixed>, 1: list<array{in: string, name: string, required: bool, schema: array<string, mixed>}>, 2: bool, 3: null|Closure(ExploredCase): ?RequestBodyValidationResult}
     */
    private static function schemasForOperation(string $specName, string $method, string $path): array
    {
        [$spec, $methodEnum, $matchedPath, $pathSpec, $operation] = self::resolveOperationContext($specName, $method, $path, 1);
        $methodUpper = $methodEnum->value;
        $version = OpenApiVersion::fromSpec($spec);
        $dialect = OpenApiSchemaDialect::fromSpec($spec, $version);
        [$body, $bodyContentType] = self::extractRequestBodySchema($operation, $version, $methodUpper, $matchedPath, $specName, $dialect, $spec);
        $parameterSchemas = [];
        /** @var list<array<string, mixed>> $parameters */
        $parameters = self::generatableParameters(ParameterCollector::collect($methodUpper, $matchedPath, $pathSpec, $operation, $version), $specName);
        foreach ($parameters as $parameter) {
            if (!is_string($parameter['in'] ?? null) || !is_string($parameter['name'] ?? null) || !is_array($parameter['schema'] ?? null)) {
                continue;
            }
            $parameterSchemas[] = [
                'in' => $parameter['in'],
                'name' => $parameter['name'],
                'required' => ($parameter['required'] ?? false) === true || $parameter['in'] === 'path',
                'schema' => OpenApiSchemaConverter::convert($parameter['schema'], $version, SchemaContext::Request, null, $dialect),
            ];
        }

        return [
            $body,
            $parameterSchemas,
            ($operation['requestBody']['required'] ?? false) === true,
            self::bodyWireCheck($bodyContentType, false, $specName, $operation, $version, $dialect, $spec),
        ];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function replaceValue(array $values, mixed $name, mixed $value): array
    {
        if (is_string($name)) {
            $values[$name] = $value;
        }

        return $values;
    }

    private static function removeInput(ExploredCase $case, mixed $location, mixed $name, ParameterWireCheck $wire): ExploredCase
    {
        if ($location === 'body') {
            return $case->withBody(null);
        }
        if (!is_string($name)) {
            return $case;
        }

        return match ($location) {
            'query' => $case->withQuery(self::withoutKey($case->query, $name)),
            'header' => $case->withHeaders(self::withoutKey($case->headers, $name)),
            'cookie' => $case->withCookies($wire->cookies()->with($case, $name, null, true) ?? $case->cookies),
            default => $case,
        };
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function withoutKey(array $values, string $name): array
    {
        unset($values[$name]);

        return $values;
    }

    /**
     * Resolve a user-supplied path string to its spec template. Accepts both
     * the template form (literal `/v1/pets/{petId}`) and concrete URIs
     * (`/api/v1/pets/123`); literal lookup is tried first so a spec that
     * happens to use placeholder-shaped segments is still selectable.
     *
     * @param array<string, mixed> $paths
     * @param array<string, list<string>> $serverBasePaths
     */
    private static function resolveMatchedPath(array $paths, string $method, string $path, array $serverBasePaths): ?string
    {
        if (isset($paths[$path]) && is_array($paths[$path])) {
            return $path;
        }

        $specPaths = [];
        foreach ($paths as $key => $value) {
            if (is_array($value)) {
                $specPaths[] = $key;
            }
        }

        $matcher = OpenApiPathMatcher::shared($specPaths, OpenApiSpecLoader::getStripPrefixes(), $serverBasePaths);

        return $matcher->matchOperation($path, $method, $paths)['path'] ?? null;
    }

    /**
     * Find the requestBody schema the explorer can synthesize (JSON, else
     * urlencoded form) and convert it to the dialect selected by the OpenAPI
     * document. The schema is null only when the operation declares no
     * `requestBody` at all (or one that isn't required and lacks a
     * synthesizable variant) — that's the "GET-style endpoint" case and the
     * explorer correctly emits cases with `body = null`.
     *
     * Throws when the spec declares `requestBody.required: true` but the
     * explorer cannot synthesize a body. Without this guard every
     * generated case would 4xx at the server with no signal back to the
     * test author about why fuzzing degraded — exactly the silent-failure
     * mode the rest of the library tries to avoid.
     *
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $spec
     *
     * @return array{0: null|array<string, mixed>, 1: string} the converted body schema (null when there is
     *                                                        none to synthesize) and the media type it belongs to
     *
     * @throws InvalidArgumentException
     */
    private static function extractRequestBodySchema(
        array $operation,
        OpenApiVersion $version,
        string $method,
        string $matchedPath,
        string $specName,
        string $jsonSchemaDialect,
        array $spec,
    ): array {
        $none = [null, self::DEFAULT_BODY_CONTENT_TYPE];
        $requestBody = $operation['requestBody'] ?? null;
        if (!is_array($requestBody)) {
            return $none;
        }

        $required = ($requestBody['required'] ?? false) === true;
        $content = $requestBody['content'] ?? null;

        if (!is_array($content) || $content === []) {
            if ($required) {
                throw new InvalidArgumentException(sprintf(
                    "Operation %s '%s' in spec '%s' declares `requestBody.required: true` but no `content` map. "
                    . 'Add at least an `application/json` schema so the explorer can synthesize a body.',
                    $method,
                    $matchedPath,
                    $specName,
                ));
            }

            return $none;
        }

        $picked = self::pickBodyMediaType($content);
        if ($picked === null) {
            if ($required) {
                throw new InvalidArgumentException(sprintf(
                    "Operation %s '%s' in spec '%s' declares `requestBody.required: true` but no media type this "
                    . 'explorer can synthesize (`application/json`, `+json`, `application/x-www-form-urlencoded`) '
                    . 'carries a `schema` definition (saw: %s). '
                    . 'The explorer cannot synthesize a body without one — add a schema or skip this operation.',
                    $method,
                    $matchedPath,
                    $specName,
                    implode(', ', array_keys($content)),
                ));
            }

            return $none;
        }

        return [
            OpenApiSchemaConverter::convert(
                $picked[1],
                $version,
                SchemaContext::Request,
                new DiscriminatorContext($spec, true),
                $jsonSchemaDialect,
            ),
            $picked[0],
        ];
    }

    /**
     * Prefer exact `application/json` over `+json` suffixes (problem+json,
     * merge+json, etc.) so a spec that defines both gets the canonical body
     * generated, and any JSON over `application/x-www-form-urlencoded`. All
     * lookups are case-insensitive and tolerate media-type parameters
     * (`application/json; charset=utf-8`). `multipart/form-data` is never
     * picked: file parts have no bytes to generate.
     *
     * @param array<string, mixed> $content
     *
     * @return null|array{0: string, 1: array<string, mixed>} the bare media type and its schema
     */
    private static function pickBodyMediaType(array $content): ?array
    {
        $jsonFallback = null;
        $formFallback = null;
        foreach ($content as $mediaType => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (!isset($entry['schema']) || !is_array($entry['schema'])) {
                continue;
            }

            $bare = ContentTypeMatcher::normalizeMediaType((string) $mediaType);
            // Of keys that differ in parameters, the one the validator selects for the bare type.
            $selected = $content[ContentTypeMatcher::findContentTypeKey($bare, $content) ?? $mediaType];
            if (is_array($selected) && is_array($selected['schema'] ?? null)) {
                $entry = $selected;
            }
            if ($bare === 'application/json') {
                return [$bare, $entry['schema']];
            }
            if ($jsonFallback === null && str_ends_with($bare, '+json')) {
                $jsonFallback = [$bare, $entry['schema']];
            }
            if ($formFallback === null && $bare === FormBodyDecoder::URLENCODED) {
                $formFallback = [$bare, $entry['schema']];
            }
        }

        return $jsonFallback ?? $formFallback;
    }

    /**
     * Filter spec parameters to a single `in:` location and generate a value
     * per name for the current iteration.
     *
     * `ParameterCollector::collect()` has already deduped on `(in, name)`, so
     * the explorer never sees a duplicate to overwrite — the assignment
     * semantics here are write-once, matching the merged spec view.
     *
     * `content`-form parameters (OAS 3.x §4.7.12.6) are filtered out earlier
     * by {@see self::assertParametersGeneratable()} when they would have made
     * the request unsatisfiable; remaining ones are non-required and skipped.
     *
     * @param list<array<string, mixed>> $parameters
     * @param array<int, array<string, mixed>> $converted each parameter's converted schema by its index in `$parameters`, filled on first use
     *
     * @return array<string, mixed>
     */
    private static function generateParameterValues(
        array $parameters,
        string $location,
        OpenApiVersion $version,
        string $jsonSchemaDialect,
        ?Generator $faker,
        int $iteration,
        array &$converted,
    ): array {
        $filtered = array_filter(
            $parameters,
            static fn(array $p): bool => ($p['in'] ?? null) === $location && is_string($p['name'] ?? null),
        );

        $values = [];
        foreach ($filtered as $index => $param) {
            /** @var string $name */
            $name = $param['name'];
            $schema = isset($param['schema']) && is_array($param['schema']) ? $param['schema'] : null;
            if ($schema === null) {
                continue;
            }
            $converted[$index] ??= OpenApiSchemaConverter::convert($schema, $version, SchemaContext::Request, null, $jsonSchemaDialect);

            try {
                $values[$name] = FiniteSchema::generate($converted[$index], FiniteSchema::of($converted[$index]), $faker, $iteration);
            } catch (FuzzGenerationException $e) {
                $e->input = "{$location} parameter '{$name}'";

                throw $e;
            }
        }

        return $values;
    }

    /**
     * Leave out an optional parameter whose value is `null`, `[]`, or `{}`:
     * a query string or header cannot carry it, so the request goes out
     * without it and the case says so.
     *
     * @param array<string, mixed> $values
     * @param list<array<string, mixed>> $parameters
     *
     * @return array<string, mixed>
     */
    private static function withoutOptionalEmptyValues(array $values, array $parameters, string $location): array
    {
        foreach ($values as $name => $value) {
            if ($value !== null && $value !== [] && !($value instanceof stdClass && get_object_vars($value) === [])) {
                continue;
            }
            foreach ($parameters as $parameter) {
                if (($parameter['in'] ?? null) === $location && ($parameter['name'] ?? null) === (string) $name && ($parameter['required'] ?? false) !== true) {
                    unset($values[$name]);
                }
            }
        }

        return $values;
    }

    /**
     * The collected parameters, refusing an operation that declares a `style`
     * / `explode` invalid for a parameter's location. The collector drops such
     * a parameter, so generating without it would only make cases that every
     * request validation rejects.
     *
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException
     */
    private static function generatableParameters(CollectionResult $collected, string $specName): array
    {
        if ($collected->styleDefects !== []) {
            throw new InvalidArgumentException(sprintf(
                "%s The declaration is invalid in spec '%s' (gesso doctor reports it); the explorer does not generate cases for it.",
                $collected->styleDefects[0],
                $specName,
            ));
        }

        return $collected->parameters;
    }

    /**
     * A valid `style` / `explode` pair with no defined serialization (OAS 3.2
     * §4.12.6 Style Examples has none for an exploded `spaceDelimited` /
     * `pipeDelimited`; OAS 3.0/3.1 leave a non-exploded `deepObject`
     * undefined, while in 3.2 `explode` "has no effect" on it), or null. The
     * location and the value types were already checked by
     * {@see ParameterStyle::defect()}.
     *
     * @param array<string, mixed> $parameter
     */
    private static function styleProblem(array $parameter, OpenApiVersion $version): ?string
    {
        $style = $parameter['style'] ?? null;
        $explode = $parameter['explode'] ?? null;
        $ungeneratable = match ($style) {
            'spaceDelimited', 'pipeDelimited' => $explode === true,
            'deepObject' => $explode === false && $version !== OpenApiVersion::V3_2,
            default => false,
        };

        return $ungeneratable ? sprintf('declares `style: %s` with `explode: %s`, which has no defined serialization', $style, $explode ? 'true' : 'false') : null;
    }

    /**
     * Refuse to explore an operation whose `required: true` parameters can't
     * be synthesized — e.g. `content`-form parameters (OAS 3.x §4.7.12.6) or
     * malformed schema-less entries. Silent skips here would cause every
     * fuzzed request to 4xx with no link back to the explorer.
     *
     * @param list<array<string, mixed>> $parameters
     *
     * @return bool whether a schema-form cookie parameter is declared
     *
     * @throws InvalidArgumentException
     */
    private static function assertParametersGeneratable(
        array $parameters,
        string $method,
        string $matchedPath,
        string $specName,
        OpenApiVersion $version,
    ): bool {
        $cookies = false;
        foreach ($parameters as $param) {
            $name = is_string($param['name'] ?? null) ? $param['name'] : '';
            $location = is_string($param['in'] ?? null) ? $param['in'] : '';
            $required = ($param['required'] ?? false) === true || $location === 'path';
            $hasSchema = isset($param['schema']) && is_array($param['schema']);
            $cookies = $cookies || ($hasSchema && $location === 'cookie');
            $styleProblem = $hasSchema ? self::styleProblem($param, $version) : null;
            if ($styleProblem !== null) {
                throw new InvalidArgumentException(sprintf(
                    "%s parameter '%s' on %s '%s' in spec '%s' %s; the explorer cannot write it.",
                    ucfirst($location),
                    $name,
                    $method,
                    $matchedPath,
                    $specName,
                    $styleProblem,
                ));
            }
            if (!$required || $hasSchema) {
                continue;
            }

            $reason = isset($param['content']) && is_array($param['content'])
                ? 'declares a `content` map instead of `schema` (the explorer only generates `schema`-form parameters)'
                : 'is missing a `schema` definition';

            throw new InvalidArgumentException(sprintf(
                "Required %s parameter '%s' on %s '%s' in spec '%s' %s.",
                $location !== '' ? $location : 'parameter',
                $name,
                $method,
                $matchedPath,
                $specName,
                $reason,
            ));
        }

        return $cookies;
    }
}
