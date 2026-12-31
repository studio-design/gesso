<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Response;

use LogicException;
use stdClass;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\SchemaViolation;
use Studio\Gesso\Validation\Support\SequentialBodyDecoder;
use Studio\Gesso\Validation\Support\TypeCoercer;

use function is_array;
use function is_string;
use function sprintf;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ResponseBodyValidator
{
    public function __construct(
        private readonly SchemaValidatorRunner $runner,
    ) {}

    /**
     * Validate the decoded response body against a `Resolved` (JSON) or
     * `FormSchema` (urlencoded) response-schema resolution. Content negotiation, media-type guards, and schema
     * selection happen upstream in {@see ResponseSchemaResolver}; every
     * non-`Resolved` outcome is mapped to a result by
     * {@see OpenApiResponseValidator} before this validator is invoked —
     * receiving one here is a wiring bug and throws.
     *
     * Returns a {@see ResponseBodyValidationResult} with an empty `errors`
     * list when the body passes schema validation. Hard failures (empty body
     * against a JSON schema, schema mismatch) are returned as error strings
     * so the orchestrator can assemble the final result.
     *
     * @param null|string $scope names the operation in a loader-cached spec, so the converted schema is
     *                           remembered by location; pass it only when `$resolution` came from that spec
     * @param bool $keepObservedBody also return a copy of the JSON body untouched by validation (issue #742)
     */
    public function validate(
        string $specName,
        string $method,
        string $matchedPath,
        int $statusCode,
        ResponseSchemaResolution $resolution,
        DecodedBody $responseBody,
        ?string $scope = null,
        bool $keepObservedBody = false,
    ): ResponseBodyValidationResult {
        if ($resolution->sequentialKind !== null) {
            return $this->validateSequentialBody($resolution, $resolution->sequentialKind, $responseBody, $scope);
        }

        $jsonContentType = $resolution->contentType;
        $schema = $resolution->schema;
        $isForm = $resolution->outcome === ResponseSchemaResolutionOutcome::FormSchema;
        if (($resolution->outcome !== ResponseSchemaResolutionOutcome::Resolved && !$isForm) ||
            $jsonContentType === null ||
            $schema === null
        ) {
            throw new LogicException(sprintf(
                'ResponseBodyValidator requires a Resolved or FormSchema response schema resolution; got %s.',
                $resolution->outcome->name,
            ));
        }

        // An absent body fails the contract: this validator only runs once the
        // spec is known to declare a JSON-compatible schema for the response.
        // A literal JSON `null` body is distinct — `$responseBody->present` is
        // true with a `null` value (issues #246 / #248), so it falls through
        // to schema type-checking below instead of taking this branch. The
        // check deliberately runs BEFORE schema conversion so a spec whose
        // schema the converter rejects still reports the missing body first.
        if (!$responseBody->present) {
            return new ResponseBodyValidationResult(
                [
                    sprintf(
                        "Response body is empty but %s %s (status %d) defines a %s response schema in '%s' spec.",
                        $method,
                        $matchedPath,
                        $statusCode,
                        $isForm ? 'form' : 'JSON-compatible',
                        $specName,
                    ),
                ],
                $jsonContentType,
            );
        }

        if ($isForm) {
            return $this->validateFormBody($resolution, $jsonContentType, $schema, $responseBody, $scope);
        }

        $bodyValue = $responseBody->value;

        // Only legacy assoc-array callers need the ambiguous [] -> {} shim.
        // Adapters retain JSON types, so a wire [] must stay an array.
        if (!$responseBody->preservesJsonTypes && $bodyValue === [] && TypeCoercer::acceptsObject($schema)) {
            $bodyValue = new stdClass();
        }

        // May be the caller's own value: opis only reads it, and the
        // schema-branch observer edits copies.
        $data = ObjectConverter::forReading($bodyValue);
        $violations = $this->validateResolved($resolution, $data, $scope);

        $errors = [];
        foreach ($violations as $violation) {
            $errors[] = "[{$violation->displayPath()}] {$violation->message}";
        }

        return new ResponseBodyValidationResult($errors, $jsonContentType, violations: $violations, observedBody: $keepObservedBody ? $data : null);
    }

    /**
     * Whether a JSON body (objects as `stdClass`) passes the same schema,
     * at the same cached location, as {@see self::validate()} checks for
     * `$resolution` (issue #857).
     */
    public function accepts(ResponseSchemaResolution $resolution, mixed $body, ?string $scope): bool
    {
        return $this->runner->acceptsAt(
            $scope === null ? null : $resolution->schemaLocation($scope),
            static fn(): mixed => ObjectConverter::convertSchema($resolution->convertedSchema()),
            $body,
        );
    }

    /**
     * Whether `$value` passes one `oneOf` / `anyOf` branch of the schema
     * {@see self::accepts()} checks, converted as that schema is (issue #867).
     * `$key` names the branch within the schema, for the cache.
     *
     * @param array<array-key, mixed> $branch
     */
    public function acceptsBranch(ResponseSchemaResolution $resolution, string $key, array $branch, mixed $value, ?string $scope): bool
    {
        return $this->runner->acceptsAt(
            $scope === null ? null : $resolution->schemaLocation($scope, 'schema-branch:' . $key),
            static fn(): mixed => ObjectConverter::convertSchema($resolution->convert($branch)),
            $value,
        );
    }

    /**
     * Parse an urlencoded response body (the adapters hand over the raw
     * string; direct callers may pass a field map) and validate it with the
     * request-side form rules, `writeOnly` forbidden (issue #488).
     *
     * @param array<string, mixed> $schema
     */
    private function validateFormBody(
        ResponseSchemaResolution $resolution,
        string $contentType,
        array $schema,
        DecodedBody $responseBody,
        ?string $scope,
    ): ResponseBodyValidationResult {
        $fields = FormBodyDecoder::toFieldMap($responseBody->value, FormBodyDecoder::URLENCODED);
        if ($fields === null) {
            return new ResponseBodyValidationResult([], $contentType, sprintf(
                "response Content-Type matched spec media type '%s', but the form body was not available as a "
                . 'parsed field map or raw urlencoded string, so its schema was not applied',
                $contentType,
            ));
        }

        $version = $resolution->version();
        // OAS 3.0 / 3.1: the Media Type `encoding` "SHALL only apply to
        // Request Body Objects"; 3.2 applies it to any form media type.
        $media = $resolution->responseSpec['content'][$contentType] ?? null;
        /** @var array<string, mixed> $encoding */
        $encoding = $version === OpenApiVersion::V3_2 && is_array($media) && is_array($media['encoding'] ?? null)
            ? $media['encoding']
            : [];
        $rawValues = is_string($responseBody->value) ? FormBodyDecoder::rawUrlencodedValues($responseBody->value) : [];

        // urlencoded never yields unverifiable parts or header skips — both
        // are multipart-only — so only the data and errors matter here.
        [$data, $errors] = FormBodyDecoder::prepare(
            $fields,
            $schema,
            $encoding,
            FormBodyDecoder::URLENCODED,
            $version ?? OpenApiVersion::V3_1,
            $rawValues,
        );

        $dataObject = ObjectConverter::convert($data === [] ? new stdClass() : $data);
        $violations = $this->validateResolved($resolution, $dataObject, $scope);
        foreach ($violations as $violation) {
            $errors[] = "[{$violation->displayPath()}] {$violation->message}";
        }

        return new ResponseBodyValidationResult($errors, $contentType, violations: $violations, formData: $dataObject);
    }

    /**
     * Validate each item of an OpenAPI 3.2 sequential body against the media
     * type's `itemSchema`, and the item array against a sibling `schema`.
     * The adapters hand over the raw stream text; a direct caller that passes
     * anything else gets a skip, as a form body does.
     */
    private function validateSequentialBody(
        ResponseSchemaResolution $resolution,
        string $kind,
        DecodedBody $responseBody,
        ?string $scope,
    ): ResponseBodyValidationResult {
        $contentType = (string) $resolution->contentType;
        $raw = $responseBody->present ? $responseBody->value : '';
        if (!is_string($raw)) {
            return new ResponseBodyValidationResult([], $contentType, sprintf(
                "response Content-Type matched spec media type '%s', but the stream body was not available as a "
                . 'raw string, so its itemSchema was not applied',
                $contentType,
            ));
        }

        /** @var array<string, mixed> $media */
        $media = $resolution->responseSpec['content'][$contentType] ?? [];
        /** @var array<string, mixed> $itemSchema */
        $itemSchema = $media['itemSchema'];
        /** @var null|array<string, mixed> $schema */
        $schema = $media['schema'] ?? null;

        $violations = SequentialBodyDecoder::validate(
            $this->runner,
            $raw,
            $kind,
            $scope === null ? null : $resolution->schemaLocation($scope, 'itemSchema'),
            static fn(): mixed => ObjectConverter::convertSchema($resolution->convert($itemSchema)),
            $scope === null ? null : $resolution->schemaLocation($scope),
            $schema === null ? null : static fn(): mixed => ObjectConverter::convertSchema($resolution->convert($schema)),
        );
        $errors = [];
        foreach ($violations as $violation) {
            $errors[] = "[{$violation->displayPath()}] {$violation->message}";
        }

        return new ResponseBodyValidationResult($errors, $contentType, violations: $violations);
    }

    /**
     * @return list<SchemaViolation>
     */
    private function validateResolved(ResponseSchemaResolution $resolution, mixed $data, ?string $scope): array
    {
        // Keep in step with accepts().
        return $this->runner->validateAt(
            $scope === null ? null : $resolution->schemaLocation($scope),
            static fn(): mixed => ObjectConverter::convertSchema($resolution->convertedSchema()),
            $data,
        );
    }
}
