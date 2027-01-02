<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

use stdClass;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Internal\RequestUriBuilder;
use Studio\Gesso\Internal\WireQueryParser;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiPathMatcher;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Request\HeaderParameterValidator;
use Studio\Gesso\Validation\Request\PathParameterValidator;
use Studio\Gesso\Validation\Request\QueryParameterValidator;
use Studio\Gesso\Validation\Support\HeaderNormalizer;
use Studio\Gesso\Validation\Support\NamedError;
use Studio\Gesso\Validation\Support\ParameterStyleDeserializer;
use Studio\Gesso\Validation\Support\ParameterStyleSerializer;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\TypeCoercer;
use WeakMap;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function count;
use function explode;
use function get_object_vars;
use function html_entity_decode;
use function in_array;
use function ini_get;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_scalar;
use function is_string;
use function json_encode;
use function ksort;
use function parse_str;
use function preg_match;
use function rawurldecode;
use function rawurlencode;
use function serialize;
use function sprintf;
use function str_contains;
use function strcasecmp;
use function strlen;
use function strrpos;
use function strtolower;
use function strtr;
use function substr;
use function trim;

/**
 * Checks an explored case the way its receiver reads it: the query through
 * the case's {@see QuerySyntax} reader (`WireQueryParser` for `OpenApi`,
 * `parse_str` as `Request::create()` does for `Php`), headers as a transport
 * sends them (trimmed), and the path through the spec's path matcher. The
 * read-back values go through the same deserializers as the validators.
 *
 * - {@see self::arrival()}: every generated value reaches the server as
 *   generated. Otherwise the case is not generatable.
 * - {@see self::errors()}: arrival, then the validators accept the request.
 * - {@see self::rejects()}: an invalid candidate is sendable and the
 *   validator reports the targeted constraint on the targeted parameter.
 *
 * @internal Fuzz plumbing; not public API.
 */
final class ParameterWireCheck
{
    /** Headers an HTTP transport supplies itself, so a case cannot omit or choose them. */
    public const TRANSPORT_HEADERS = ['host'];

    /** Headers Symfony's `Request::create()` (Laravel's `call()`) fills in when a request omits them. */
    public const PHP_CLIENT_HEADERS = ['user-agent', 'accept', 'accept-language', 'accept-charset'];

    /** Keywords reported at the object holding the mutated property, not at the property. */
    private const PARENT_KEYWORDS = ['required', 'additionalProperties', 'unevaluatedProperties'];

    /** A name every reader keeps as is: no brackets, dots, spaces, or percent signs. */
    private const PLAIN_NAME = '/^[A-Za-z_][A-Za-z0-9_-]*$/';

    /** Most remembered verdicts per check; past it they are forgotten at once. */
    private const MAX_VERDICTS = 1024;

    /** Longest mutation text whose verdict is remembered. */
    private const MAX_VERDICT_KEY_BYTES = 512;

    /** Most checks {@see self::shared()} keeps, least recently used first out. */
    private const MAX_SHARED = 8;

    /** @var array<string, self> {@see self::shared()} */
    private static array $shared = [];

    /** Test seam: when set, no check takes a shortcut and every request is read back in full. */
    private static bool $fullReadBack = false;

    /** Test seam: how many candidates {@see self::rejects()} has read back. */
    private static int $readBacks = 0;
    private readonly QueryParameterValidator $queryValidator;
    private readonly HeaderParameterValidator $headerValidator;
    private readonly PathParameterValidator $pathValidator;

    /** {@see self::cookies()} */
    private ?CookieWireCheck $cookies = null;
    private readonly OpenApiPathMatcher $matcher;

    /** @var array<array-key, array<array-key, mixed>> the Path Items the matcher knows */
    private readonly array $paths;
    private readonly SchemaValidatorRunner $runner;

    /** The operation in the loader's cached spec, so the validators remember its schemas by location. */
    private readonly string $scope;

    /** @var array<string, array<string, array<string, mixed>>> in => name (lower-case for headers) => first declaration */
    private readonly array $declarations;

    /** @var array<string, array<string, array{mixed, mixed, null|'array'|'object', ?string}>> as {@see self::$declarations}: style, explode, schema kind, and the primitive type a scalar coerces to, of a schema-form one */
    private readonly array $shapes;

    /**
     * Whether a location's declarations let a value's arrival be told
     * without reading it back: schema-form, plain names, no `querystring`,
     * and header names unique once lower-cased.
     *
     * @var array{path: bool, query: bool, header: bool, cookie: bool}
     */
    private readonly array $plain;

    /** PHP's `max_input_vars`: `parse_str()` drops the pairs past it. */
    private readonly int $maxInputVars;

    /** @var WeakMap<ExploredCase, array<string, list<array{string, string}>>> */
    private WeakMap $pairs;

    /** @var WeakMap<ExploredCase, int> {@see self::queryPairCount()}, -1 for null */
    private WeakMap $pairCounts;

    /** @var array<string, bool> "in\0name\0keyword\0pointer\0serialized text" => {@see self::violates()} */
    private array $verdicts = [];

    /** @var array<string, bool> "in\0name" => whether the validator reports the parameter missing */
    private array $removals = [];

    /** Whether the template routes to itself, for an operation without path parameters. */
    private ?bool $routes = null;

    /**
     * @param list<array<string, mixed>> $parameters the operation's collected Parameter Objects
     */
    public function __construct(
        string $specName,
        private readonly array $parameters,
        private readonly string $method,
        private readonly string $matchedPath,
        private readonly OpenApiVersion $version,
        private readonly string $dialect,
        private readonly QuerySyntax $syntax,
        private readonly bool $pathOnly = false,
    ) {
        $this->scope = serialize([$specName, $method, $matchedPath]);
        $declarations = [];
        $shapes = [];
        foreach ($parameters as $parameter) {
            $in = $parameter['in'] ?? null;
            $name = $parameter['name'] ?? null;
            if (!is_string($in) || !is_string($name) || isset($declarations[$in][$key = $in === 'header' ? strtolower($name) : $name])) {
                continue;
            }
            $declarations[$in][$key] = $parameter;
            $schema = $parameter['schema'] ?? null;
            if (is_array($schema)) {
                /** @var array<string, mixed> $schema */
                $style = $parameter['style'] ?? ($in === 'query' || $in === 'cookie' ? 'form' : 'simple');
                $types = TypeCoercer::typeCandidates($schema);
                $shapes[$in][$key] = [
                    $style,
                    $parameter['explode'] ?? $style === 'form',
                    TypeCoercer::isArraySchema($schema) ? 'array' : (TypeCoercer::isObjectSchema($schema) ? 'object' : null),
                    $types === null ? null : TypeCoercer::firstPrimitiveType($types),
                ];
            }
        }
        $this->declarations = $declarations;
        $this->shapes = $shapes;
        // parse_str() splits on `arg_separator.input`; the shortcuts assume `&`.
        $plain = ['path' => true, 'query' => !isset($declarations['querystring']) && ($syntax === QuerySyntax::OpenApi || ini_get('arg_separator.input') === '&'), 'header' => true, 'cookie' => true];
        $headers = 0;
        foreach ($parameters as $parameter) {
            $in = $parameter['in'] ?? null;
            if ($in !== 'path' && $in !== 'query' && $in !== 'header' && $in !== 'cookie') {
                continue;
            }
            $headers += $in === 'header' ? 1 : 0;
            $plain[$in] = $plain[$in] && is_array($parameter['schema'] ?? null) &&
                ($in === 'path' || (is_string($parameter['name'] ?? null) && preg_match(self::PLAIN_NAME, $parameter['name']) === 1));
        }
        $plain['header'] = $plain['header'] && $headers === count($declarations['header'] ?? []);
        $this->plain = $plain;
        $this->maxInputVars = (int) ini_get('max_input_vars');
        $this->runner = new SchemaValidatorRunner(20);
        $this->queryValidator = new QueryParameterValidator($this->runner);
        $this->headerValidator = new HeaderParameterValidator($this->runner);
        $this->pathValidator = new PathParameterValidator($this->runner);
        $paths = OpenApiSpecLoader::loadConfined($specName)['paths'] ?? [];
        $this->paths = is_array($paths) ? array_filter($paths, is_array(...)) : [];
        // Cases carry spec-relative paths: no prefix to strip, no base path to try.
        $this->matcher = OpenApiPathMatcher::shared(array_keys($this->paths));
        $this->pairs = new WeakMap();
        $this->pairCounts = new WeakMap();
    }

    /**
     * The check for an operation, kept across explorations of it so that
     * its verdicts are remembered; {@see OpenApiSpecLoader::clearCache()}
     * forgets them with the spec they came from. The arguments must come
     * from the loader's cached spec named `$specName`.
     *
     * @param list<array<string, mixed>> $parameters the operation's collected Parameter Objects
     */
    public static function shared(
        string $specName,
        array $parameters,
        string $method,
        string $matchedPath,
        OpenApiVersion $version,
        string $dialect,
        QuerySyntax $syntax,
        bool $pathOnly = false,
    ): self {
        $key = serialize([$specName, $method, $matchedPath, $syntax, $pathOnly]);
        $check = self::$shared[$key] ?? new self($specName, $parameters, $method, $matchedPath, $version, $dialect, $syntax, $pathOnly);
        // Re-appending keeps the map ordered least recently used first.
        unset(self::$shared[$key]);
        if (count(self::$shared) >= self::MAX_SHARED) {
            unset(self::$shared[array_key_first(self::$shared)]);
        }

        return self::$shared[$key] = $check;
    }

    /**
     * Forget every {@see self::shared()} check.
     *
     * @internal for {@see OpenApiSpecLoader::clearCache()}
     */
    public static function clearShared(): void
    {
        self::$shared = [];
    }

    /**
     * Make every check read the request back in full, so a test can compare
     * the shortcuts against it.
     *
     * @internal test seam
     */
    public static function forceFullReadBackForTesting(bool $force): void
    {
        self::$fullReadBack = $force;
    }

    /**
     * How many candidates {@see self::rejects()} has read back in full.
     *
     * @internal test seam
     */
    public static function readBacksForTesting(): int
    {
        return self::$readBacks;
    }

    /**
     * Whether the request reaches the server without a header the case
     * omits: the transport supplies `Host`, and in `QuerySyntax::Php` PHP's
     * test client supplies {@see self::PHP_CLIENT_HEADERS}.
     */
    public static function suppliesHeader(string $name, QuerySyntax $syntax): bool
    {
        $name = strtolower($name);

        return in_array($name, self::TRANSPORT_HEADERS, true) ||
            ($syntax === QuerySyntax::Php && in_array($name, self::PHP_CLIENT_HEADERS, true));
    }

    /**
     * The query string as the syntax's receiver parses it.
     *
     * @return array<array-key, mixed>
     */
    public static function readQuery(string $queryString, QuerySyntax $syntax): array
    {
        if ($syntax === QuerySyntax::OpenApi) {
            return WireQueryParser::parse($queryString);
        }
        // Symfony's Request::create() (and Laravel's call()) parse the query this way.
        @parse_str(html_entity_decode($queryString), $map);

        return $map;
    }

    /**
     * The keyword and instance pointer of each error on the parameter.
     *
     * @param list<NamedError> $errors
     *
     * @return list<array{string, string}>
     */
    public static function violated(array $errors, string $name): array
    {
        $violated = [];
        foreach ($errors as $error) {
            if ($error->name === $name && $error->keyword !== null && $error->instancePath !== null) {
                $violated[] = [$error->keyword, $error->instancePath];
            }
        }

        return $violated;
    }

    /**
     * Whether one of the parameter's violations is the value mutation's
     * keyword at the mutation's pointer (or, for `required` /
     * `additionalProperties` / `unevaluatedProperties`, at its parent).
     *
     * @param list<array{string, string}> $violated keyword and instance pointer
     */
    public static function reported(array $violated, SchemaMutation $mutation): bool
    {
        foreach ($violated as [$keyword, $pointer]) {
            if ($keyword === $mutation->keyword && (
                $pointer === $mutation->pointer ||
                (in_array($mutation->keyword, self::PARENT_KEYWORDS, true) && $pointer === self::parent($mutation->pointer))
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the value restored for a parameter ({@see self::restored()}) is
     * not the one generated; `null` when it is.
     *
     * @param array<string, mixed> $parameter
     */
    public static function comparison(array $parameter, mixed $value, mixed $restored): ?string
    {
        $expected = self::normalized(ParameterStyleSerializer::text($value));
        $restored = self::normalized($restored);
        // A lone value is a one-item list only where the validator coerces it into one.
        if (is_array($expected) && array_is_list($expected) && is_scalar($restored)) {
            /** @var array<string, mixed> $schema */
            $schema = $parameter['schema'];
            $coerced = TypeCoercer::coerce($restored, $schema);
            if (is_array($coerced) && array_is_list($coerced)) {
                $restored = [$restored];
            }
        }
        /** @var string $name */
        $name = $parameter['name'];

        if ($restored !== null && $restored === $expected) {
            return null;
        }
        // Read back in another shape, a redacted part can no longer be told
        // apart: a value with any is not shown at all.
        $hidden = CurlCommandFormatter::redactValues([$name => $expected]) !== [$name => $expected];

        return sprintf(
            'does not arrive as generated: %s is read back as %s',
            self::shown($name, $expected),
            $hidden ? json_encode(CurlCommandFormatter::REDACTED_PLACEHOLDER) : self::shown($name, $restored),
        );
    }

    /**
     * Why the generated values would not reach the server as generated:
     * a value the transport cannot send, a value of a kind the style cannot
     * carry, or a read-back value that differs. `[]` when they all arrive.
     *
     * @return list<string>
     */
    public function arrival(ExploredCase $case): array
    {
        return $this->arrivalProblems($case, $this->readSent($case));
    }

    /**
     * {@see self::arrival()} problems, then every validator error on the
     * request as read back. `[]` when the case is a valid request. The
     * case's values must satisfy their converted schemas, as generated
     * values do: a case whose values provably arrive as generated is not
     * read back ({@see self::arrivesAsGenerated()}).
     *
     * @return list<string>
     */
    public function errors(ExploredCase $case): array
    {
        if ($this->arrivesAsGenerated($case)) {
            return [];
        }
        $read = $this->readSent($case);
        $problems = $this->arrivalProblems($case, $read);
        if ($problems !== []) {
            return $problems;
        }

        $errors = $read['path'] === null
            ? [new NamedError(null, sprintf("the request path does not route to '%s'", $this->matchedPath))]
            : $this->pathValidator->validate($this->method, $this->matchedPath, $this->parameters, $read['path'], $this->version, $this->dialect, $this->scope);
        if (!$this->pathOnly) {
            $errors = [
                ...$errors,
                ...$this->queryValidator->validate($this->method, $this->matchedPath, $this->parameters, $read['query'], $this->version, $this->dialect, $read['raw'], $this->scope),
                ...$this->headerValidator->validate($this->method, $this->matchedPath, $this->parameters, $read['headers'], $this->version, $this->dialect, $this->scope),
            ];
        }

        return array_map(static fn(NamedError $e): string => $e->message, $errors);
    }

    /**
     * Whether `$valid` with parameter `$in` / `$name` set to the mutation's
     * value (or removed) is a request the server receives as invalid for
     * that mutation: it can be sent, and the validator reports the
     * mutation's keyword at its pointer (or, for `required` /
     * `additionalProperties` / `unevaluatedProperties`, at its parent) on
     * that parameter. A removal must leave the parameter absent and missing.
     */
    public function rejects(ExploredCase $valid, string $in, string $name, SchemaMutation $mutation, bool $remove = false): bool
    {
        if (!in_array($in, ['path', 'query', 'header'], true)) {
            return $in === 'cookie' && $this->cookies()->rejects($valid, $name, $mutation, $remove);
        }
        if ($in === 'header' && (in_array(strtolower($name), self::TRANSPORT_HEADERS, true) || ($remove && self::suppliesHeader($name, $this->syntax)))) {
            return false;
        }
        $declaration = $this->declaration($in, $name);
        if ($declaration === null) {
            return false;
        }
        $judged = $remove ? $this->judgedRemoval($valid, $in, $name, $declaration) : $this->judged($valid, $in, $name, $mutation);
        if ($judged !== null) {
            return $judged;
        }
        self::$readBacks++;

        $queryString = '';
        if ($in === 'query') {
            $pairs = $this->pairsOf($valid);
            $pairs[$name] = $remove ? [] : ParameterStyleSerializer::queryPairs($name, $mutation->value, $declaration, $this->syntax === QuerySyntax::Php);
            if (!$remove && $pairs[$name] === []) {
                return false;
            }
            $queryString = RequestUriBuilder::joinPairs($pairs);
        }
        if (!$remove && $this->transportProblem($in, $name, $mutation->value) !== null) {
            return false;
        }

        // Each location is read only where the mutation went.
        $read = match ($in) {
            'query' => $this->read($valid, $queryString, null, withHeaders: false),
            'header' => $this->read($valid->withHeaders(self::replaced($valid->headers, $name, $mutation->value, $remove, true)), null, null),
            default => $this->read($valid, null, RequestUriBuilder::path($valid->matchedPath, self::replaced($valid->pathParams, $name, $mutation->value, $remove, false), $this->parameters), withHeaders: false),
        };
        $errors = match ($in) {
            'query' => $this->queryValidator->validate($this->method, $this->matchedPath, $this->targeting($name, $in), $read['query'], $this->version, $this->dialect, $read['raw'], $this->scope),
            'header' => $this->headerValidator->validate($this->method, $this->matchedPath, $this->targeting($name, $in), $read['headers'], $this->version, $this->dialect, $this->scope),
            default => $read['path'] === null
                ? []
                : $this->pathValidator->validate($this->method, $this->matchedPath, $this->targeting($name, $in), $read['path'], $this->version, $this->dialect, $this->scope),
        };

        if (!$remove) {
            return self::reported(self::violated($errors, $name), $mutation);
        }
        foreach ($errors as $error) {
            if ($error->name === $name && $error->keyword === $mutation->keyword && $error->instancePath === null && $this->restored($declaration, $read) === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@see self::rejects()} for a value mutation, decided without reading
     * the request back: the mutated value provably arrives as its text
     * ({@see self::plainCount()}) among the valid case's plain values, so
     * the receiver validates `coerce(text(value))`. `null` when only the
     * read-back can tell. The explorer asks it in place of judging a
     * candidate against the schema itself.
     */
    public function judged(ExploredCase $valid, string $in, string $name, SchemaMutation $mutation): ?bool
    {
        $declaration = $this->declaration($in, $name);
        if (self::$fullReadBack || $declaration === null || !($this->plain[$in] ?? false)) {
            return null;
        }
        if ($in === 'header' && in_array(strtolower($name), self::TRANSPORT_HEADERS, true)) {
            return false;
        }
        $plain = match ($in) {
            'query' => $this->plainQueryMutation($valid, $name, $mutation->value),
            'header' => $this->plainHeaders($valid->headers) && $this->plainCount('header', $name, $mutation->value, false) !== null && $this->hasHeader($valid, $name),
            // A scalar cookie is read from its own name alone, which no other one claims.
            'cookie' => $this->plainCount('cookie', $name, $mutation->value, false) !== null,
            default => $this->routesAsText(self::replaced($valid->pathParams, $name, $mutation->value, false, false)),
        };

        return $plain ? $this->violates($in, $declaration, $mutation) : null;
    }

    /**
     * The cookie half of this check, made on first use: most operations
     * declare no cookie.
     */
    public function cookies(): CookieWireCheck
    {
        return $this->cookies ??= new CookieWireCheck($this, $this->parameters, $this->declarations['cookie'] ?? [], $this->method, $this->matchedPath, $this->version, $this->dialect, $this->scope, $this->runner);
    }

    /**
     * The validator's view of the operation for one target: the target's
     * full declaration and every other one reduced to its location and
     * name, which still claims its query keys from an exploded object.
     * Path parameters stay whole: the matcher captures them all.
     *
     * @return list<array<string, mixed>>
     */
    public function targeting(string $name, string $in): array
    {
        $parameters = [];
        foreach ($this->parameters as $parameter) {
            $other = ($parameter['in'] ?? null) !== $in || ($parameter['name'] ?? null) !== $name;
            $parameters[] = $other && $in !== 'path' ? ['in' => $parameter['in'] ?? null, 'name' => $parameter['name'] ?? null] : $parameter;
        }

        return $parameters;
    }

    /** RFC 6901 parent of a non-empty pointer; `null` for the root. */
    private static function parent(string $pointer): ?string
    {
        $slash = strrpos($pointer, '/');

        return $slash === false ? null : substr($pointer, 0, $slash);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function replaced(array $values, string $name, mixed $value, bool $remove, bool $caseInsensitive): array
    {
        foreach (array_keys($values) as $key) {
            if ($caseInsensitive ? strcasecmp((string) $key, $name) === 0 : (string) $key === $name) {
                unset($values[$key]);
            }
        }
        if (!$remove) {
            $values[$name] = $value;
        }

        return $values;
    }

    /**
     * The values the comparison expects: {@see ParameterStyleSerializer::text()},
     * maps sorted by key.
     */
    private static function normalized(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::normalized(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /** A value for a diagnostic, with sensitive names and properties redacted as in curlSnippet(). */
    private static function shown(string $name, mixed $value): string
    {
        return (string) json_encode(CurlCommandFormatter::redactValues([$name => $value])[$name], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Whether every value of the case provably reaches the receiver as its
     * text ({@see self::plainCount()}) and coerces back to itself, so that
     * {@see self::errors()} has nothing to find: the explorer checked the
     * generated values against the same converted schemas the validators
     * use. `false` sends the case through the full read-back.
     */
    private function arrivesAsGenerated(ExploredCase $case): bool
    {
        if (self::$fullReadBack || !$this->routesAsText($case->pathParams) || !$this->coercesBack('path', $case->pathParams)) {
            return false;
        }

        return $this->pathOnly || (
            $this->queryPairCount($case) !== null &&
            $this->plainHeaders($case->headers) &&
            $this->coercesBack('query', $case->query) &&
            $this->coercesBack('header', $case->headers)
        );
    }

    /**
     * Whether the valid case's query is plain, carries the parameter, and
     * stays under PHP's `max_input_vars` with the parameter's pairs
     * replaced by the mutated value's, which must be plain too.
     */
    private function plainQueryMutation(ExploredCase $valid, string $name, mixed $value): bool
    {
        $count = $this->queryPairCount($valid);
        if ($count === null || !array_key_exists($name, $valid->query)) {
            return false;
        }
        $pairs = $this->plainCount('query', $name, $value, false);

        return $pairs !== null && ($this->syntax === QuerySyntax::OpenApi ||
            $count - (int) $this->plainCount('query', $name, $valid->query[$name], true) + $pairs < $this->maxInputVars);
    }

    private function hasHeader(ExploredCase $case, string $name): bool
    {
        foreach (array_keys($case->headers) as $key) {
            if (strcasecmp((string) $key, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@see self::rejects()} for a removal without reading the request
     * back: in a plain valid case nothing else carries the parameter's
     * keys, so the receiver sees it absent, and whether that is reported
     * missing depends on the declaration alone. `null` when only the
     * read-back can tell.
     *
     * @param array<string, mixed> $declaration
     */
    private function judgedRemoval(ExploredCase $valid, string $in, string $name, array $declaration): ?bool
    {
        $plain = !self::$fullReadBack && ($this->plain[$in] ?? false) && match ($in) {
            'query' => $this->queryPairCount($valid) !== null && array_key_exists($name, $valid->query),
            'header' => $this->plainHeaders($valid->headers) && $this->hasHeader($valid, $name),
            default => false,
        };
        if (!$plain) {
            return null;
        }
        $key = $in . "\0" . $name;
        if (!isset($this->removals[$key])) {
            $errors = $in === 'query'
                ? $this->queryValidator->validate($this->method, $this->matchedPath, [$declaration], [], $this->version, $this->dialect, null, $this->scope)
                : $this->headerValidator->validate($this->method, $this->matchedPath, [$declaration], [], $this->version, $this->dialect, $this->scope);
            $this->removals[$key] = false;
            foreach ($errors as $error) {
                if ($error->name === $name && $error->keyword === 'required' && $error->instancePath === null) {
                    $this->removals[$key] = true;
                }
            }
        }

        return $this->removals[$key];
    }

    /**
     * Whether the validator reports the mutation on the parameter when it
     * receives the mutated value as its text, type-coerced as the
     * validators coerce it. Remembered per mutation; a scalar's verdict
     * also per keyword, pointer, and text.
     *
     * @param array<string, mixed> $declaration
     */
    private function violates(string $in, array $declaration, SchemaMutation $mutation): bool
    {
        $text = ParameterStyleSerializer::text($mutation->value);
        /** @var string $name */
        $name = $declaration['name'];
        $key = "{$in}\0{$name}\0{$mutation->keyword}\0{$mutation->pointer}\0" . serialize($text);
        if (isset($this->verdicts[$key])) {
            return $this->verdicts[$key];
        }
        /** @var array<string, mixed> $schema */
        $schema = $declaration['schema'];
        $verdict = self::reported($this->runner->violatedNamed("{$in}.{$name}", $schema, TypeCoercer::coerce($text, $schema), $this->version, SchemaContext::Request, $this->dialect, $this->scope), $mutation);
        if (strlen($key) <= self::MAX_VERDICT_KEY_BYTES) {
            if (count($this->verdicts) >= self::MAX_VERDICTS) {
                $this->verdicts = [];
            }
            $this->verdicts[$key] = $verdict;
        }

        return $verdict;
    }

    /**
     * Whether each value's text, coerced by its declaration's schema, is
     * the value itself. Every name must be declared.
     *
     * @param array<array-key, mixed> $values
     */
    private function coercesBack(string $in, array $values): bool
    {
        foreach ($values as $name => $value) {
            $name = (string) $name;
            $shape = $this->shapes[$in][$in === 'header' ? strtolower($name) : $name] ?? null;
            if ($shape !== null && $shape[2] === null && (
                // TypeCoercer::coercePrimitiveFromType() converts a string only to these types,
                (is_string($value) && !in_array($shape[3], ['integer', 'number', 'boolean'], true)) ||
                // and an int's text is the canonical form it reads back as an integer.
                (is_int($value) && $shape[3] === 'integer')
            )) {
                continue;
            }
            $text = ParameterStyleSerializer::text($value);
            // TypeCoercer::coerce() of a value whose schema is neither an array nor an object.
            if ($shape !== null && $shape[2] === null) {
                $coerced = TypeCoercer::coercePrimitiveFromType($text, $shape[3]);
            } else {
                /** @var array<string, mixed> $schema */
                $schema = $this->declaration($in, $name)['schema'] ?? [];
                $coerced = TypeCoercer::coerce($text, $schema);
            }
            if ($coerced !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * The number of query pairs the case sends when every query value is
     * plain ({@see self::plainCount()}), every name declared, and every
     * required parameter present; `null` otherwise. In `QuerySyntax::Php`
     * also `null` when `parse_str()` would drop pairs.
     */
    private function queryPairCount(ExploredCase $case): ?int
    {
        $count = $this->pairCounts[$case] ??= $this->countQueryPairs($case) ?? -1;

        return $count < 0 ? null : $count;
    }

    private function countQueryPairs(ExploredCase $case): ?int
    {
        if (!$this->plain['query']) {
            return null;
        }
        $count = 0;
        $present = 0;
        foreach ($this->declarations['query'] ?? [] as $name => $parameter) {
            if (!array_key_exists($name, $case->query)) {
                if (($parameter['required'] ?? false) === true) {
                    return null;
                }

                continue;
            }
            $pairs = $this->plainCount('query', $name, $case->query[$name], true);
            if ($pairs === null) {
                return null;
            }
            $count += $pairs;
            $present++;
        }

        return $present === count($case->query) && ($this->syntax === QuerySyntax::OpenApi || $count < $this->maxInputVars) ? $count : null;
    }

    /**
     * Whether every header is declared, sent once, and plain, and every
     * required header is present.
     *
     * @param array<array-key, mixed> $headers
     */
    private function plainHeaders(array $headers): bool
    {
        if (!$this->plain['header']) {
            return false;
        }
        $sent = [];
        foreach ($headers as $name => $value) {
            if (isset($sent[strtolower((string) $name)]) || $this->plainCount('header', (string) $name, $value, true) === null) {
                return false;
            }
            $sent[strtolower((string) $name)] = true;
        }
        foreach ($this->declarations['header'] ?? [] as $name => $parameter) {
            if (!isset($sent[$name]) && ($parameter['required'] ?? false) === true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the path with these values routes to the template and every
     * declared path parameter is captured as its value's text.
     *
     * @param array<array-key, mixed> $pathParams
     */
    private function routesAsText(array $pathParams): bool
    {
        $declared = $this->declarations['path'] ?? [];
        if (count($pathParams) !== count($declared)) {
            return false;
        }
        // A plain `simple` scalar is written as its percent-encoded text.
        $segments = [];
        foreach ($declared as $name => $parameter) {
            if (!array_key_exists($name, $pathParams) || $this->plainCount('path', (string) $name, $pathParams[$name], true) === null) {
                return false;
            }
            $segments['{' . $name . '}'] = rawurlencode((string) ParameterStyleSerializer::text($pathParams[$name]));
        }
        if ($declared === [] && $this->routes !== null) {
            return $this->routes;
        }
        $match = $this->matcher->matchOperation(strtr($this->matchedPath, $segments), $this->method, $this->paths);
        $routes = $match !== null && $match['path'] === $this->matchedPath && count($match['variables']) === count($declared);
        foreach ($routes ? $match['variables'] : [] as $name => $capture) {
            if ($capture !== ($segments['{' . $name . '}'] ?? null)) {
                return false;
            }
        }
        if ($declared === []) {
            $this->routes = $routes;
        }

        return $routes;
    }

    /**
     * How many query pairs (one for a header or path value) the value is
     * sent as, when it provably reads back as its
     * {@see ParameterStyleSerializer::text()} once type-coerced by the
     * declaration's schema; `null` when only a read-back can tell.
     *
     * - A scalar (string, int, bool; a float only in `form`): in `form` with
     *   a primitive schema or `explode: true`; as an invalid value (not
     *   `$valid`) also in `deepObject`. In a header, one with no
     *   surrounding blanks or control characters; in a path, a non-empty
     *   `simple` value, without `/` for PHP's router; in a cookie, a
     *   `form` / `cookie` one that can be sent ({@see CookieWireCheck::sendable()}).
     * - A non-empty list of strings, ints, and bools: exploded `form` with
     *   an array schema.
     * - A non-empty map of plain names to strings, ints, and bools:
     *   `deepObject` with an object schema.
     */
    private function plainCount(string $in, string $name, mixed $value, bool $valid): ?int
    {
        $shape = $this->shapes[$in][$in === 'header' ? strtolower($name) : $name] ?? null;
        if ($shape === null) {
            return null;
        }
        [$style, $explode, $kind] = $shape;
        if (is_string($value) || is_int($value) || is_bool($value) || is_float($value)) {
            $text = (string) ParameterStyleSerializer::text($value);
            $plain = match ($in) {
                'query' => ($style === 'form' && ($kind === null || $explode === true)) || (!$valid && $style === 'deepObject' && !is_float($value)),
                'header' => $style === 'simple' && $kind === null && $text !== '' && trim($text, " \t") === $text && preg_match('/[\x00-\x1F\x7F]/', $text) !== 1,
                'cookie' => $kind === null && CookieWireCheck::sendable($name, $text, $style),
                default => $style === 'simple' && $kind === null && $text !== '' && !($this->syntax === QuerySyntax::Php && str_contains($text, '/')),
            };

            return $plain ? 1 : null;
        }
        $items = $value instanceof stdClass ? get_object_vars($value) : $value;
        if ($in !== 'query' || !is_array($items) || $items === []) {
            return null;
        }
        foreach ($items as $key => $item) {
            if (!is_string($item) && !is_int($item) && !is_bool($item)) {
                return null;
            }
            if (!array_is_list($items) && (!is_string($key) || preg_match(self::PLAIN_NAME, $key) !== 1)) {
                return null;
            }
        }
        $plain = is_array($value) && array_is_list($items)
            ? $style === 'form' && $explode === true && $kind === 'array'
            : $style === 'deepObject' && $kind === 'object' && !array_is_list($items);

        return $plain ? count($items) : null;
    }

    /**
     * @param array{query: array<array-key, mixed>, raw: ?string, rawValues: array<string, list<string>>, headers: array<string, mixed>, path: null|array<string, string>} $read
     *
     * @return list<string>
     */
    private function arrivalProblems(ExploredCase $case, array $read): array
    {
        $problems = [];
        foreach ($this->declared() as $parameter) {
            $in = $parameter['in'];
            $name = $parameter['name'];
            $value = $this->valueOf($case, $in, $name);
            if (!$value[0]) {
                // Another parameter's keys can make an omitted one arrive.
                $restored = $this->restored($parameter, $read);
                if ($restored !== null) {
                    $problems[] = sprintf("%s parameter '%s' is not sent but is read back as %s", $in, $name, self::shown($name, self::normalized($restored)));
                }

                continue;
            }
            $problem = $this->transportProblem($in, $name, $value[1])
                ?? $this->kindProblem($parameter, $value[1])
                ?? self::comparison($parameter, $value[1], $this->restored($parameter, $read));
            if ($problem !== null) {
                $problems[] = sprintf('%s parameter \'%s\' %s', $in, $name, $problem);
            }
        }

        return $problems;
    }

    /**
     * Declared schema-form parameters this check reads, in collection order.
     *
     * @return list<array<string, mixed>&array{in: string, name: string, schema: array<string, mixed>}>
     */
    private function declared(): array
    {
        $declared = [];
        foreach ($this->parameters as $parameter) {
            $in = $parameter['in'] ?? null;
            if (!in_array($in, $this->pathOnly ? ['path'] : ['path', 'query', 'header'], true) ||
                !is_string($parameter['name'] ?? null) || !is_array($parameter['schema'] ?? null)) {
                continue;
            }
            /** @var array<string, mixed>&array{in: string, name: string, schema: array<string, mixed>} $parameter */
            $declared[] = $parameter;
        }

        return $declared;
    }

    /**
     * The Parameter Object declaring `$name` in `$in`, as
     * {@see RequestUriBuilder::declaration()} finds it.
     *
     * @return null|array<string, mixed>
     */
    private function declaration(string $in, string $name): ?array
    {
        return $this->declarations[$in][$in === 'header' ? strtolower($name) : $name] ?? null;
    }

    /**
     * @return array{bool, mixed} whether the case carries the parameter, and its value
     */
    private function valueOf(ExploredCase $case, string $in, string $name): array
    {
        $values = match ($in) {
            'query' => $case->query,
            'header' => $case->headers,
            default => $case->pathParams,
        };
        foreach ($values as $key => $value) {
            if ($in === 'header' ? strcasecmp((string) $key, $name) === 0 : (string) $key === $name) {
                return [true, $value];
            }
        }

        return [false, null];
    }

    /** @return array<string, list<array{string, string}>> */
    private function pairsOf(ExploredCase $case): array
    {
        return $this->pairs[$case] ??= RequestUriBuilder::queryPairs($case->query, $this->parameters, $this->syntax === QuerySyntax::Php);
    }

    /**
     * The request the case itself sends ({@see ExploredCase::uri()}), as its
     * receiver reads it.
     *
     * @return array{query: array<array-key, mixed>, raw: ?string, rawValues: array<string, list<string>>, headers: array<string, mixed>, path: null|array<string, string>}
     */
    private function readSent(ExploredCase $case): array
    {
        $parts = explode('?', $case->uri(), 2);

        return $this->read($case, $parts[1] ?? '', $parts[0]);
    }

    /**
     * The request as its receiver reads it; a null query string or path,
     * or `$withHeaders` false, leaves that part unread (empty).
     *
     * @return array{query: array<array-key, mixed>, raw: ?string, rawValues: array<string, list<string>>, headers: array<string, mixed>, path: null|array<string, string>}
     */
    private function read(ExploredCase $case, ?string $queryString, ?string $path, bool $withHeaders = true): array
    {
        $headers = [];
        if ($withHeaders) {
            foreach (HeaderNormalizer::normalize($case->wireHeaders()) as $name => $value) {
                // Transports trim a header value's surrounding whitespace (RFC 9110 §5.5).
                $headers[$name] = trim((string) $value, " \t");
            }
        }
        $match = $path === null ? null : $this->matcher->matchOperation($path, $this->method, $this->paths);
        $queryString ??= '';

        return [
            'query' => self::readQuery($queryString, $this->syntax),
            'raw' => $queryString === '' ? null : $queryString,
            'rawValues' => $queryString === '' ? [] : ParameterStyleDeserializer::parseRawValues($queryString),
            'headers' => $headers,
            'path' => $match !== null && $match['path'] === $this->matchedPath ? $match['variables'] : null,
        ];
    }

    /**
     * What the receiver restores for a parameter before type coercion;
     * `null` when it did not arrive.
     *
     * @param array<string, mixed> $parameter
     * @param array{query: array<array-key, mixed>, raw: ?string, rawValues: array<string, list<string>>, headers: array<string, mixed>, path: null|array<string, string>} $read
     */
    private function restored(array $parameter, array $read): mixed
    {
        /** @var string $name */
        $name = $parameter['name'];
        /** @var array<string, mixed> $schema */
        $schema = is_array($parameter['schema'] ?? null) ? $parameter['schema'] : [];

        return match ($parameter['in']) {
            'query' => ParameterStyleDeserializer::queryValue(
                $parameter,
                $schema,
                $read['query'],
                $this->parameters,
                $read['rawValues'],
            ),
            'header' => ParameterStyleDeserializer::headerValue($parameter, $schema, $read['headers'][strtolower($name)] ?? null),
            default => match (true) {
                $read['path'] === null, !array_key_exists($name, $read['path']) => null,
                ParameterStyleDeserializer::missingPrefix($read['path'][$name], $parameter, $schema) !== null => null,
                default => ParameterStyleDeserializer::deserialize($read['path'][$name], $parameter, $schema),
            },
        };
    }

    /**
     * A value of a kind the declared style cannot carry: delimited styles
     * need an array or object, `deepObject` an object.
     *
     * @param array<string, mixed> $parameter
     */
    private function kindProblem(array $parameter, mixed $value): ?string
    {
        $style = $parameter['style'] ?? null;
        $isObject = $value instanceof stdClass || (is_array($value) && ($value === [] || !array_is_list($value)));
        $isArray = is_array($value) && array_is_list($value);

        return match (true) {
            in_array($style, ['spaceDelimited', 'pipeDelimited'], true) && !$isObject && !$isArray => "has style {$style}, which carries only an array or object",
            $style === 'deepObject' && !$isObject => 'has style deepObject, which carries only an object',
            default => null,
        };
    }

    /**
     * A value the HTTP transport cannot send as the parameter: a header with
     * control characters (Guzzle refuses to build the request), an empty path
     * segment (the template no longer matches), and, read by PHP, a `/` in a
     * path value (routers match the decoded path, so `%2F` splits it).
     */
    private function transportProblem(string $in, string $name, mixed $value): ?string
    {
        if ($in === 'header') {
            $text = ParameterStyleSerializer::headerValue($value, $this->declaration('header', $name));

            return $text !== null && preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $text) === 1 ? 'contains a control character a header cannot carry' : null;
        }
        if ($in !== 'path') {
            return null;
        }

        $segment = ParameterStyleSerializer::pathSegment($name, $value, $this->declaration('path', $name));
        if ($segment === null) {
            return 'is an empty path segment';
        }

        return $this->syntax === QuerySyntax::Php && str_contains(rawurldecode($segment), '/')
            ? 'contains a / that a PHP router reads as a path separator'
            : null;
    }
}
