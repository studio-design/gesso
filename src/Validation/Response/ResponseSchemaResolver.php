<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Response;

use LogicException;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiPathItems;
use Studio\Gesso\Spec\OpenApiPathMatcher;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\BodyStructureInspector;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\DiscriminatorEnforcement;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Studio\Gesso\Validation\Support\MalformedSpecNode;
use Studio\Gesso\Validation\Support\PathDiagnosticsFormatter;
use Studio\Gesso\Validation\Support\SequentialBodyDecoder;
use Studio\Gesso\Validation\Support\SpecResponseKeyResolver;

use function array_key_exists;
use function array_keys;
use function implode;
use function sprintf;

/**
 * Resolves the response schema selected by `(method, path, status, content
 * type)` in a named spec: path matching, operation lookup, status-key
 * resolution (exact → range → `default`), content-type negotiation, and
 * schema conversion with the selected dialect and discriminator enforcement.
 *
 * This is the single implementation behind both the response validator and
 * schema-driven consumers that need a response schema outside an assertion
 * flow (the response-payload explorer, #441). Alternate entry points MUST
 * route through it rather than re-inline the pipeline — that is the
 * invariant that keeps discriminator enforcement, dialect selection, and
 * doctor/runtime malformed-node diagnostics from drifting apart (issue #442).
 *
 * The two-stage API ({@see resolveOperation()} then
 * {@see resolveResponseSchema()}) exists for
 * {@see OpenApiResponseValidator}, whose skip-by-status-code policy applies
 * after the operation's `responses` map is structurally verified but before
 * status-key resolution. Callers without an interleaved policy use
 * {@see resolve()}.
 *
 * Failure diagnostics are formatted here, verbatim to what the validator
 * historically produced, so both consumers surface identical messages.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ResponseSchemaResolver
{
    private const NO_SEQUENTIAL_WIRE_TYPE = 'no sequential media type was given as the response Content-Type, so the raw stream was not read';

    /** @var array<string, OpenApiPathMatcher> */
    private array $pathMatchers = [];

    /** @var array<string, OpenApiPathItems> */
    private array $pathItems = [];

    /**
     * Stage 0: load the spec, match the path, and resolve the operation —
     * without inspecting its `responses` map. This is also the request
     * validator's traversal, so the `paths` / path-item / operation guard
     * diagnostics exist exactly once.
     *
     * Spec-loading failures (unknown name, undecodable document) throw the
     * loader's usual exceptions; everything below that surfaces as a
     * structured outcome.
     *
     * With a `$target`, the Path Item is the webhook or callback it names and
     * `$requestPath` is not matched; the resolution's matched path is the
     * target's address and it carries no path variables.
     */
    public function locateOperation(string $specName, string $method, string $requestPath, ?OpenApiPathItem $target = null): ResponseOperationResolution
    {
        $spec = OpenApiSpecLoader::load($specName);

        $version = OpenApiVersion::fromSpec($spec);
        $jsonSchemaDialect = OpenApiSchemaDialect::fromSpec($spec, $version);

        if ($target !== null) {
            $address = $target->address();
            $pathItems = $this->pathItems[$specName] ??= OpenApiPathItems::of($spec);
            $entry = $pathItems->entries[$address] ?? null;
            if ($entry === null) {
                $miss = $pathItems->explainMiss($spec, $target, $specName, $method);

                return $miss['malformed']
                    ? ResponseOperationResolution::malformedSpec($specName, $method, $miss['message'], $address)
                    : ResponseOperationResolution::pathNotFound($specName, $method, $miss['message']);
            }

            return $this->locateInPathItem($specName, $method, $address, $entry['label'], $entry['pathItem'], [], $spec, $version, $jsonSchemaDialect);
        }

        // The root `paths` must decode to a JSON object; a scalar, `null`, or
        // a JSON list is a malformed spec ({@see MalformedSpecNode}).
        // Unguarded, a non-array reaches the `array_keys()` call below
        // (uncaught TypeError) and a list mis-resolves silently. The presence
        // test uses `array_key_exists` (not `isset`) so a present-but-`null`
        // `paths` is caught here rather than coalesced to an empty map by
        // `?? []` (issue #259).
        if (array_key_exists('paths', $spec) && MalformedSpecNode::isMalformed($spec['paths'])) {
            return ResponseOperationResolution::malformedSpec($specName, $method, sprintf(
                "Malformed 'paths' for %s %s in '%s' spec: expected object, got %s.",
                $method,
                $requestPath,
                $specName,
                MalformedSpecNode::describe($spec['paths']),
            ));
        }

        /** @var string[] $specPaths */
        $specPaths = array_keys($spec['paths'] ?? []);
        // Validators are rebuilt per test case, so the compiled matcher comes
        // from the process-wide memo; this map only skips rebuilding its key.
        $matcher = $this->pathMatchers[$specName] ??= OpenApiPathMatcher::shared($specPaths, OpenApiSpecLoader::getStripPrefixes(), OpenApiSpecLoader::serverBasePaths($specName));
        $matched = $matcher->matchWithVariables($requestPath);

        if ($matched === null) {
            return ResponseOperationResolution::pathNotFound(
                $specName,
                $method,
                PathDiagnosticsFormatter::pathNotFound($specName, $method, $requestPath, $matcher, $spec),
            );
        }

        $matchedPath = $matched['path'];

        // `$matchedPath` is always a key of `$spec['paths']` (the matcher was
        // built from its `array_keys()`), so `?? null` here only fires for an
        // explicit `null` *value* — which the guard below then treats as
        // malformed, exactly like a scalar path item (issue #259).
        $pathSpec = $spec['paths'][$matchedPath] ?? null;

        return $this->locateInPathItem($specName, $method, $matchedPath, sprintf('paths["%s"]', $matchedPath), $pathSpec, $matched['variables'], $spec, $version, $jsonSchemaDialect);
    }

    /**
     * Stage 1: stage 0 plus the operation's `responses` map guard. The guard
     * lives here, not in stage 0, because the request validator reads
     * `responses` leniently (its skip-downgrade) and must not gain a failure
     * mode (ADR 0004 reduction rule).
     */
    public function resolveOperation(string $specName, string $method, string $requestPath, ?OpenApiPathItem $target = null): ResponseOperationResolution
    {
        $located = $this->locateOperation($specName, $method, $requestPath, $target);
        if ($located->outcome !== ResponseSchemaResolutionOutcome::Resolved) {
            return $located;
        }

        if ($located->matchedPath === null ||
            $located->spec === null ||
            $located->version === null ||
            $located->jsonSchemaDialect === null ||
            $located->pathVariables === null ||
            $located->pathSpec === null ||
            $located->operation === null
        ) {
            throw new LogicException('Located operation resolution must carry the spec, dialect, matched path, variables, path item, and operation.');
        }

        $matchedPath = $located->matchedPath;
        $operation = $located->operation;

        // `array_key_exists` (not `?? []`) so a present-but-`null` `responses`
        // is caught by the guard below as malformed, while a genuinely absent
        // `responses` key still falls back to an empty map (resolved later as
        // "status code not defined").
        $responses = array_key_exists('responses', $operation) ? $operation['responses'] : [];

        if (MalformedSpecNode::isMalformed($responses)) {
            return ResponseOperationResolution::malformedSpec($specName, $method, sprintf(
                "Malformed '%s.%s.responses' for %s %s in '%s' spec: expected object, got %s.",
                $target === null ? sprintf('paths["%s"]', $matchedPath) : ($this->pathItems[$specName]->entries[$matchedPath]['label'] ?? $matchedPath),
                OpenApiOperationResolver::resolve($located->pathSpec, $method)['location'],
                $method,
                $matchedPath,
                $specName,
                MalformedSpecNode::describe($responses),
            ), $matchedPath);
        }

        /** @var array<array-key, mixed> $responses */
        return ResponseOperationResolution::resolved(
            $specName,
            $method,
            $matchedPath,
            $located->spec,
            $located->version,
            $located->jsonSchemaDialect,
            $located->pathVariables,
            $located->pathSpec,
            $operation,
            $responses,
        );
    }

    /**
     * Stage 2: resolve the response entry for the wire status, negotiate the
     * media type against the optional actual response Content-Type, and hand
     * back the selected raw schema with lazy conversion.
     *
     * `$responseContentType` may carry parameters (`; charset=utf-8`) and any
     * casing — it is normalized before matching, exactly like the validator's
     * body path always did.
     */
    public function resolveResponseSchema(
        ResponseOperationResolution $operation,
        int $statusCode,
        ?string $responseContentType = null,
    ): ResponseSchemaResolution {
        if ($operation->outcome !== ResponseSchemaResolutionOutcome::Resolved ||
            $operation->matchedPath === null ||
            $operation->spec === null ||
            $operation->version === null ||
            $operation->jsonSchemaDialect === null ||
            $operation->responses === null
        ) {
            throw new LogicException(sprintf(
                'resolveResponseSchema() requires a Resolved operation resolution; got %s.',
                $operation->outcome->name,
            ));
        }

        $specName = $operation->specName;
        $method = $operation->method;
        $matchedPath = $operation->matchedPath;
        $responses = $operation->responses;
        $statusCodeStr = (string) $statusCode;

        // Spec lookup priority per OpenAPI 3.0/3.1: exact code, then range
        // key (`5XX`), then `default`. Without this fallback, a spec that
        // documents only `default` (or only `5XX`) would fail every real
        // status — both patterns are common (Problem Details responses
        // typically use `default` for the error envelope).
        $matchedResponseKey = SpecResponseKeyResolver::resolve($statusCodeStr, $responses);
        if ($matchedResponseKey === null) {
            return ResponseSchemaResolution::statusNotDeclared(
                $matchedPath,
                "Status code {$statusCode} not defined for {$method} {$matchedPath} in '{$specName}' spec.",
            );
        }

        // Before silently surfacing a `default` fallback, surface any keys
        // that LOOK like attempted spec keys but don't satisfy the exact /
        // range / default form. The wire status is never the literal
        // `default`, so landing on `default` always means a real fallback.
        // Fired here — not in the validator — so every consumer of the
        // shared resolution sees the same typo diagnostic.
        if ($matchedResponseKey === 'default') {
            SpecResponseKeyResolver::warnSuspiciousKeys($specName, $method, $matchedPath, $responses);
        }

        $responseSpec = $responses[$matchedResponseKey];

        // A response entry must decode to a JSON object; a scalar, `null`, or
        // a JSON list is a malformed spec — e.g. an unresolved $ref. The
        // message keys off the matched spec key, not the wire status, so it
        // points at a map entry the spec author actually wrote (issue #258).
        if (MalformedSpecNode::isMalformed($responseSpec)) {
            return ResponseSchemaResolution::malformedResponse($matchedPath, $matchedResponseKey, sprintf(
                "Malformed 'responses[%s]' for %s %s in '%s' spec: expected object, got %s.",
                $matchedResponseKey,
                $method,
                $matchedPath,
                $specName,
                MalformedSpecNode::describe($responseSpec),
            ));
        }

        /** @var array<string, mixed> $responseSpec */
        // 204 No Content (and similar) declare no `content` block. Check key
        // presence so an explicit `content: null` reaches the malformed-node
        // guard below.
        if (!array_key_exists('content', $responseSpec)) {
            return ResponseSchemaResolution::noContent($matchedPath, $matchedResponseKey, $responseSpec);
        }

        // A `content` block must decode to a JSON object; a scalar or a JSON
        // list is a malformed spec — e.g. an unresolved $ref (issue #256).
        // Content-level malformed diagnostics key off the wire status (the
        // caller's request context), matching the historical validator
        // messages.
        if (MalformedSpecNode::isMalformed($responseSpec['content'])) {
            return ResponseSchemaResolution::malformedContent($matchedPath, $matchedResponseKey, $responseSpec, sprintf(
                "Malformed 'responses[%s].content' for %s %s in '%s' spec: expected object, got %s.",
                $statusCode,
                $method,
                $matchedPath,
                $specName,
                MalformedSpecNode::describe($responseSpec['content']),
            ));
        }

        /** @var array<string, mixed> $content */
        $content = $responseSpec['content'];

        // Check every declared media type before content negotiation.
        // OAS 3.2 lets a response's form media type carry `encoding`; before
        // that it "SHALL only apply to Request Body Objects".
        $inspectEncoding = $operation->version === OpenApiVersion::V3_2;
        foreach (BodyStructureInspector::content($content, sprintf('responses[%s].content', $statusCode), $inspectEncoding) as $defect) {
            return ResponseSchemaResolution::malformedContent($matchedPath, $matchedResponseKey, $responseSpec, sprintf(
                "Malformed '%s' for %s %s in '%s' spec: expected object, got %s.",
                $defect['location'],
                $method,
                $matchedPath,
                $specName,
                MalformedSpecNode::describe($defect['node']),
            ));
        }

        // When the actual response Content-Type is provided, handle content
        // negotiation: non-JSON types are checked for spec presence only,
        // while JSON-compatible types fall through to schema selection. For
        // JSON-flavoured Content-Types we prefer the spec key that exactly
        // matches before falling back to the first JSON key — this lets
        // multi-JSON specs (e.g. `application/json` +
        // `application/problem+json` for the same status) resolve each
        // Content-Type to its own schema.
        $jsonContentType = null;
        $undeclaredJsonType = null;
        if ($responseContentType !== null) {
            $normalizedType = ContentTypeMatcher::normalizeMediaType($responseContentType);

            if (!ContentTypeMatcher::isJsonContentType($normalizedType)) {
                $matchedKey = ContentTypeMatcher::findContentTypeKey($normalizedType, $content);
                if ($matchedKey !== null) {
                    if (isset($content[$matchedKey]['itemSchema'])) {
                        // Items are decoded by the wire type the adapters read the raw body by.
                        $kind = SequentialBodyDecoder::kind($normalizedType);
                        if ($kind !== null && $operation->version === OpenApiVersion::V3_2) {
                            return ResponseSchemaResolution::decodableItemSchemaStreaming(
                                $matchedPath,
                                $matchedResponseKey,
                                $matchedKey,
                                $responseSpec,
                                $kind,
                                $operation->version,
                                $operation->jsonSchemaDialect,
                                new DiscriminatorContext($operation->spec, DiscriminatorEnforcement::isEnabled()),
                            );
                        }

                        return ResponseSchemaResolution::itemSchemaStreaming(
                            $matchedPath,
                            $matchedResponseKey,
                            $matchedKey,
                            $responseSpec,
                            self::itemSchemaSkipReason(
                                $normalizedType,
                                $kind === null ? 'no item decoder exists for this media type' : 'the document is not OpenAPI 3.2',
                            ),
                        );
                    }

                    // A matched non-JSON media type that declares a `schema`
                    // is an unvalidatable contract: OpenAPI permits a schema
                    // on any media type, but this engine only evaluates JSON
                    // Schema (issue #254). A non-JSON entry with no `schema`
                    // has nothing to resolve — `isset` is deliberate: an
                    // explicit `schema: null` was already rejected loudly by
                    // the per-media-type guard above.
                    if (isset($content[$matchedKey]['schema'])) {
                        // A urlencoded body parses into fields the schema can
                        // judge (issue #488); multipart would need a part parser.
                        if ($normalizedType === FormBodyDecoder::URLENCODED) {
                            /** @var array<string, mixed> $schema */
                            $schema = $content[$matchedKey]['schema'];

                            return ResponseSchemaResolution::formSchema(
                                $matchedPath,
                                $matchedResponseKey,
                                $matchedKey,
                                $responseSpec,
                                $schema,
                                $operation->version,
                                $operation->jsonSchemaDialect,
                                new DiscriminatorContext($operation->spec, DiscriminatorEnforcement::isEnabled()),
                            );
                        }

                        return ResponseSchemaResolution::nonJsonSchema(
                            $matchedPath,
                            $matchedResponseKey,
                            $matchedKey,
                            $responseSpec,
                            sprintf(
                                $normalizedType === FormBodyDecoder::MULTIPART
                                    ? "response Content-Type '%s' matched spec media type '%s', "
                                      . 'which is a multipart response this validator does not reassemble into parts'
                                    : "response Content-Type '%s' matched non-JSON spec media type '%s', "
                                      . 'which declares a schema this validator cannot evaluate (JSON Schema engine only)',
                                $normalizedType,
                                $matchedKey,
                            ),
                        );
                    }

                    return ResponseSchemaResolution::missingSchema($matchedPath, $matchedResponseKey, $matchedKey, $responseSpec);
                }

                $defined = implode(', ', array_keys($content));

                return ResponseSchemaResolution::contentTypeNotDeclared(
                    $matchedPath,
                    $matchedResponseKey,
                    $responseSpec,
                    "Response Content-Type '{$normalizedType}' is not defined for {$method} {$matchedPath} "
                    . "(status {$statusCode}) in '{$specName}' spec. Defined content types: {$defined}",
                );
            }

            $jsonContentType = ContentTypeMatcher::findJsonContentTypeForResponse($normalizedType, $content);

            // The fallback above is deliberate (a `+json` variant the spec
            // does not enumerate still validates against the first JSON key),
            // but it can only produce a meaningful verdict when the two
            // schemas agree. Remember that it fired so the validator can name
            // the undeclared media type instead of reporting the resulting
            // shape mismatch alone (issue #435). `findContentTypeKey()` is the
            // "declared at all" question: an exact key, an `application/*`
            // range, or a full wildcard all count as declared.
            if (ContentTypeMatcher::findContentTypeKey($normalizedType, $content) === null) {
                $undeclaredJsonType = $normalizedType;
            }
        }

        if ($jsonContentType === null) {
            $jsonContentType = ContentTypeMatcher::findJsonContentType($content);
        }

        // No JSON-compatible content type is defined. A declared `itemSchema`
        // stream stays a loud dedicated outcome; everything else is the
        // "nothing this JSON-Schema engine can select" case.
        if ($jsonContentType === null) {
            foreach ($content as $mediaType => $mediaTypeSpec) {
                if (isset($mediaTypeSpec['itemSchema'])) {
                    return ResponseSchemaResolution::itemSchemaStreaming(
                        $matchedPath,
                        $matchedResponseKey,
                        (string) $mediaType,
                        $responseSpec,
                        self::itemSchemaSkipReason((string) $mediaType, self::NO_SEQUENTIAL_WIRE_TYPE),
                    );
                }
            }

            return ResponseSchemaResolution::noJsonContent($matchedPath, $matchedResponseKey, $responseSpec);
        }

        if (!isset($content[$jsonContentType]['schema'])) {
            if (isset($content[$jsonContentType]['itemSchema'])) {
                return ResponseSchemaResolution::itemSchemaStreaming(
                    $matchedPath,
                    $matchedResponseKey,
                    $jsonContentType,
                    $responseSpec,
                    self::itemSchemaSkipReason($jsonContentType, self::NO_SEQUENTIAL_WIRE_TYPE),
                );
            }

            return ResponseSchemaResolution::missingSchema($matchedPath, $matchedResponseKey, $jsonContentType, $responseSpec);
        }

        /** @var array<string, mixed> $schema */
        $schema = $content[$jsonContentType]['schema'];

        // Carry the resolved root + enforce gate so conversion can lower
        // `discriminator.mapping` into enforceable conditionals (#262). The
        // mapping pointers reference subtype schemas elsewhere in the
        // document, which only the root can resolve.
        $discriminatorContext = new DiscriminatorContext($operation->spec, DiscriminatorEnforcement::isEnabled());

        return ResponseSchemaResolution::resolved(
            $matchedPath,
            $matchedResponseKey,
            $jsonContentType,
            $responseSpec,
            $schema,
            $operation->version,
            $operation->jsonSchemaDialect,
            $discriminatorContext,
            $undeclaredJsonType === null ? null : sprintf(
                "Note: response Content-Type '%s' is not defined for %s %s (status %d) in '%s' spec; "
                . "the reported body errors come from validating it against '%s'. Defined content types: %s",
                $undeclaredJsonType,
                $method,
                $matchedPath,
                $statusCode,
                $specName,
                $jsonContentType,
                implode(', ', array_keys($content)),
            ),
        );
    }

    /**
     * Composed resolution for callers without an interleaved policy between
     * operation lookup and status resolution.
     */
    public function resolve(
        string $specName,
        string $method,
        string $requestPath,
        int $statusCode,
        ?string $responseContentType = null,
        ?OpenApiPathItem $target = null,
    ): ResponseSchemaResolution {
        $operation = $this->resolveOperation($specName, $method, $requestPath, $target);
        if ($operation->outcome !== ResponseSchemaResolutionOutcome::Resolved) {
            return ResponseSchemaResolution::fromOperationFailure($operation);
        }

        return $this->resolveResponseSchema($operation, $statusCode, $responseContentType);
    }

    private static function itemSchemaSkipReason(string $actualMediaType, string $cause): string
    {
        return sprintf(
            "response Content-Type '%s' uses OpenAPI 3.2 itemSchema streaming semantics, "
            . 'but its items were not validated: %s',
            $actualMediaType,
            $cause,
        );
    }

    /**
     * The Path-Item half of stage 0, shared by `paths` matching and targets.
     * `$label` names the Path Item in malformed-node diagnostics
     * (`paths["/pets"]`, `webhooks["newPet"]`).
     *
     * @param array<string, mixed> $spec
     * @param array<string, string> $pathVariables
     */
    private function locateInPathItem(
        string $specName,
        string $method,
        string $matchedPath,
        string $label,
        mixed $pathSpec,
        array $pathVariables,
        array $spec,
        OpenApiVersion $version,
        string $jsonSchemaDialect,
    ): ResponseOperationResolution {
        if (MalformedSpecNode::isMalformed($pathSpec)) {
            return ResponseOperationResolution::malformedSpec($specName, $method, sprintf(
                "Malformed '%s' for %s %s in '%s' spec: expected object, got %s.",
                $label,
                $method,
                $matchedPath,
                $specName,
                MalformedSpecNode::describe($pathSpec),
            ), $matchedPath);
        }

        /** @var array<string, mixed> $pathSpec */
        $resolvedOperation = OpenApiOperationResolver::resolve($pathSpec, $method);
        if (!$resolvedOperation['found']) {
            return ResponseOperationResolution::methodNotDefined(
                $specName,
                $method,
                PathDiagnosticsFormatter::methodNotDefined($specName, $method, $matchedPath, $pathSpec),
                $matchedPath,
            );
        }

        $operation = $resolvedOperation['operation'];
        $operationLocation = $resolvedOperation['location'];

        if (MalformedSpecNode::isMalformed($operation)) {
            return ResponseOperationResolution::malformedSpec($specName, $method, sprintf(
                "Malformed '%s.%s' for %s %s in '%s' spec: expected object, got %s.",
                $label,
                $operationLocation,
                $method,
                $matchedPath,
                $specName,
                MalformedSpecNode::describe($operation),
            ), $matchedPath);
        }

        /** @var array<string, mixed> $operation */
        return ResponseOperationResolution::resolved(
            $specName,
            $method,
            $matchedPath,
            $spec,
            $version,
            $jsonSchemaDialect,
            $pathVariables,
            $pathSpec,
            $operation,
        );
    }
}
