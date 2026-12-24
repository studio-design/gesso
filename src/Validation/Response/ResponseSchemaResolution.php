<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Response;

use InvalidArgumentException;
use LogicException;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\SequentialBodyDecoder;

use function serialize;
use function sprintf;

/**
 * Result of resolving a response schema by `(method, path, status, content
 * type)` through {@see ResponseSchemaResolver} (issue #442).
 *
 * Field availability follows the outcome:
 *
 *  - `message` carries the failure diagnostic — verbatim what the response
 *    validator historically rendered — for every non-`Resolved` outcome
 *    except the deliberate skips and empty successes (`NoContent`,
 *    `NoJsonContent`, `MissingSchema`, `NonJsonSchema`,
 *    `ItemSchemaStreaming`).
 *  - `skipReason` is set on `NonJsonSchema` / `ItemSchemaStreaming` only:
 *    the media type matched but its schema is deliberately not evaluated.
 *    An `ItemSchemaStreaming` resolution whose items can be decoded carries
 *    `sequentialKind` ({@see SequentialBodyDecoder::kind()}) instead.
 *  - `responseSpec` is the raw `responses[<statusKey>]` node, available once
 *    the entry resolved as an object (content-level outcomes and later).
 *  - `schema` is the raw media-type `schema` node on `Resolved` / `FormSchema` only;
 *    {@see convertedSchema()} lowers it on demand.
 *  - `contentTypeNote` is set on `Resolved` only, and only when the response's
 *    JSON-flavoured Content-Type is not declared for the matched status so the
 *    first-JSON-key fallback picked `contentType` instead (issue #435). It is
 *    context for a body failure, not a failure of its own: the fallback stays
 *    a pass when the body satisfies the schema it landed on.
 *
 * Conversion is deliberately lazy: the response validator reports an absent
 * body *before* converting the schema, so an eagerly-converted (and
 * possibly throwing) schema would change which diagnostic wins. Callers that
 * only need the metadata never pay for — or trip over — the conversion.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final readonly class ResponseSchemaResolution
{
    /**
     * @param null|array<string, mixed> $responseSpec
     * @param null|array<string, mixed> $schema
     */
    private function __construct(
        public ResponseSchemaResolutionOutcome $outcome,
        public ?string $matchedPath,
        public ?string $statusKey,
        public ?string $contentType,
        public ?string $message,
        public ?string $skipReason,
        public ?array $responseSpec,
        public ?array $schema,
        private ?OpenApiVersion $version,
        private ?string $jsonSchemaDialect,
        private ?DiscriminatorContext $discriminatorContext,
        public ?string $contentTypeNote = null,
        public ?string $sequentialKind = null,
    ) {}

    /**
     * Map a failed first-stage resolution into the composed result shape so
     * {@see ResponseSchemaResolver::resolve()} reports one type.
     */
    public static function fromOperationFailure(ResponseOperationResolution $operation): self
    {
        if ($operation->outcome === ResponseSchemaResolutionOutcome::Resolved) {
            throw new LogicException('fromOperationFailure() requires a failed operation resolution.');
        }

        return new self(
            $operation->outcome,
            $operation->matchedPath,
            statusKey: null,
            contentType: null,
            message: $operation->message,
            skipReason: null,
            responseSpec: null,
            schema: null,
            version: null,
            jsonSchemaDialect: null,
            discriminatorContext: null,
        );
    }

    public static function statusNotDeclared(string $matchedPath, string $message): self
    {
        return self::failure(ResponseSchemaResolutionOutcome::StatusNotDeclared, $matchedPath, null, $message);
    }

    public static function malformedResponse(string $matchedPath, string $statusKey, string $message): self
    {
        return self::failure(ResponseSchemaResolutionOutcome::MalformedResponse, $matchedPath, $statusKey, $message);
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    public static function malformedContent(
        string $matchedPath,
        string $statusKey,
        array $responseSpec,
        string $message,
    ): self {
        return new self(
            ResponseSchemaResolutionOutcome::MalformedContent,
            $matchedPath,
            $statusKey,
            contentType: null,
            message: $message,
            skipReason: null,
            responseSpec: $responseSpec,
            schema: null,
            version: null,
            jsonSchemaDialect: null,
            discriminatorContext: null,
        );
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    public static function contentTypeNotDeclared(
        string $matchedPath,
        string $statusKey,
        array $responseSpec,
        string $message,
    ): self {
        return new self(
            ResponseSchemaResolutionOutcome::ContentTypeNotDeclared,
            $matchedPath,
            $statusKey,
            contentType: null,
            message: $message,
            skipReason: null,
            responseSpec: $responseSpec,
            schema: null,
            version: null,
            jsonSchemaDialect: null,
            discriminatorContext: null,
        );
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    public static function noContent(string $matchedPath, string $statusKey, array $responseSpec): self
    {
        return self::withoutSchema(ResponseSchemaResolutionOutcome::NoContent, $matchedPath, $statusKey, null, $responseSpec);
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    public static function noJsonContent(string $matchedPath, string $statusKey, array $responseSpec): self
    {
        return self::withoutSchema(ResponseSchemaResolutionOutcome::NoJsonContent, $matchedPath, $statusKey, null, $responseSpec);
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    public static function missingSchema(
        string $matchedPath,
        string $statusKey,
        string $contentType,
        array $responseSpec,
    ): self {
        return self::withoutSchema(ResponseSchemaResolutionOutcome::MissingSchema, $matchedPath, $statusKey, $contentType, $responseSpec);
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    public static function nonJsonSchema(
        string $matchedPath,
        string $statusKey,
        string $contentType,
        array $responseSpec,
        string $skipReason,
    ): self {
        return self::skipped(ResponseSchemaResolutionOutcome::NonJsonSchema, $matchedPath, $statusKey, $contentType, $responseSpec, $skipReason);
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    public static function itemSchemaStreaming(
        string $matchedPath,
        string $statusKey,
        string $contentType,
        array $responseSpec,
        string $skipReason,
    ): self {
        return self::skipped(ResponseSchemaResolutionOutcome::ItemSchemaStreaming, $matchedPath, $statusKey, $contentType, $responseSpec, $skipReason);
    }

    /**
     * An OpenAPI 3.2 `itemSchema` stream whose items {@see SequentialBodyDecoder}
     * decodes: the item schema and any sibling `schema` are read from
     * `responseSpec['content'][$contentType]` and lowered by {@see convert()}.
     *
     * @param array<string, mixed> $responseSpec
     */
    public static function decodableItemSchemaStreaming(
        string $matchedPath,
        string $statusKey,
        string $contentType,
        array $responseSpec,
        string $sequentialKind,
        OpenApiVersion $version,
        string $jsonSchemaDialect,
        DiscriminatorContext $discriminatorContext,
    ): self {
        return new self(
            ResponseSchemaResolutionOutcome::ItemSchemaStreaming,
            $matchedPath,
            $statusKey,
            $contentType,
            message: null,
            skipReason: null,
            responseSpec: $responseSpec,
            schema: null,
            version: $version,
            jsonSchemaDialect: $jsonSchemaDialect,
            discriminatorContext: $discriminatorContext,
            sequentialKind: $sequentialKind,
        );
    }

    /**
     * @param array<string, mixed> $responseSpec
     * @param array<string, mixed> $schema
     */
    public static function resolved(
        string $matchedPath,
        string $statusKey,
        string $contentType,
        array $responseSpec,
        array $schema,
        OpenApiVersion $version,
        string $jsonSchemaDialect,
        DiscriminatorContext $discriminatorContext,
        ?string $contentTypeNote = null,
    ): self {
        return new self(
            ResponseSchemaResolutionOutcome::Resolved,
            $matchedPath,
            $statusKey,
            $contentType,
            message: null,
            skipReason: null,
            responseSpec: $responseSpec,
            schema: $schema,
            version: $version,
            jsonSchemaDialect: $jsonSchemaDialect,
            discriminatorContext: $discriminatorContext,
            contentTypeNote: $contentTypeNote,
        );
    }

    /**
     * @param array<string, mixed> $responseSpec
     * @param array<string, mixed> $schema
     */
    public static function formSchema(
        string $matchedPath,
        string $statusKey,
        string $contentType,
        array $responseSpec,
        array $schema,
        OpenApiVersion $version,
        string $jsonSchemaDialect,
        DiscriminatorContext $discriminatorContext,
    ): self {
        return new self(
            ResponseSchemaResolutionOutcome::FormSchema,
            $matchedPath,
            $statusKey,
            $contentType,
            message: null,
            skipReason: null,
            responseSpec: $responseSpec,
            schema: $schema,
            version: $version,
            jsonSchemaDialect: $jsonSchemaDialect,
            discriminatorContext: $discriminatorContext,
        );
    }

    /** The OpenAPI version selected at resolution time; set on `Resolved` / `FormSchema` and a decodable stream. */
    public function version(): ?OpenApiVersion
    {
        return $this->version;
    }

    /**
     * Convert the resolved raw schema for validation, preserving the schema
     * dialect and discriminator enforcement selected at resolution time.
     *
     * Throws the converter's usual `RuntimeException` subclasses for schemas
     * it rejects (unsupported dialect, malformed discriminator, ...) — the
     * caller decides whether that is a test failure or a fatal error.
     *
     * `$forGeneration` refuses a recursive schema, for which no cases are
     * generated.
     *
     * @return array<string, mixed>
     */
    public function convertedSchema(bool $forGeneration = false): array
    {
        if (($this->outcome !== ResponseSchemaResolutionOutcome::Resolved &&
                $this->outcome !== ResponseSchemaResolutionOutcome::FormSchema) ||
            $this->schema === null ||
            $this->version === null
        ) {
            throw new LogicException(sprintf(
                'convertedSchema() is only available on a Resolved or FormSchema response schema resolution; got %s.',
                $this->outcome->name,
            ));
        }

        return $this->convert($this->schema, $forGeneration);
    }

    /**
     * Convert one schema of the matched media type (the `schema`, or a
     * stream's `itemSchema`) with the context selected at resolution time.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public function convert(array $schema, bool $forGeneration = false): array
    {
        if ($this->version === null) {
            throw new LogicException(sprintf('convert() needs a resolution that carries a schema context; got %s.', $this->outcome->name));
        }

        return OpenApiSchemaConverter::convert(
            $schema,
            $this->version,
            SchemaContext::Response,
            $this->discriminatorContext,
            $this->jsonSchemaDialect,
            $forGeneration,
        );
    }

    /**
     * Where the schema sits and everything else {@see convertedSchema()}
     * reads, for {@see SchemaValidatorRunner::validateAt()}. `$scope` names
     * the operation in the loader-cached spec this resolution came from;
     * `$field` the media type field holding the schema.
     */
    public function schemaLocation(string $scope, string $field = 'schema'): string
    {
        return serialize([
            $scope,
            'response-body',
            $this->statusKey,
            $this->contentType,
            $field,
            $this->version,
            $this->jsonSchemaDialect,
            $this->discriminatorContext?->enforce,
        ]);
    }

    /**
     * Throw when resolution stopped on a malformed spec node, so callers that
     * enumerate declared responses (spec exploration, SDK coverage) fail
     * loudly instead of silently skipping the entry.
     */
    public function throwIfMalformed(): void
    {
        if ($this->outcome !== ResponseSchemaResolutionOutcome::MalformedSpec &&
            $this->outcome !== ResponseSchemaResolutionOutcome::MalformedResponse &&
            $this->outcome !== ResponseSchemaResolutionOutcome::MalformedContent
        ) {
            return;
        }

        throw new InvalidArgumentException($this->message ?? sprintf(
            'Response schema resolution stopped with outcome=%s.',
            $this->outcome->name,
        ));
    }

    private static function failure(
        ResponseSchemaResolutionOutcome $outcome,
        string $matchedPath,
        ?string $statusKey,
        string $message,
    ): self {
        return new self(
            $outcome,
            $matchedPath,
            $statusKey,
            contentType: null,
            message: $message,
            skipReason: null,
            responseSpec: null,
            schema: null,
            version: null,
            jsonSchemaDialect: null,
            discriminatorContext: null,
        );
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    private static function withoutSchema(
        ResponseSchemaResolutionOutcome $outcome,
        string $matchedPath,
        string $statusKey,
        ?string $contentType,
        array $responseSpec,
    ): self {
        return new self(
            $outcome,
            $matchedPath,
            $statusKey,
            $contentType,
            message: null,
            skipReason: null,
            responseSpec: $responseSpec,
            schema: null,
            version: null,
            jsonSchemaDialect: null,
            discriminatorContext: null,
        );
    }

    /**
     * @param array<string, mixed> $responseSpec
     */
    private static function skipped(
        ResponseSchemaResolutionOutcome $outcome,
        string $matchedPath,
        string $statusKey,
        string $contentType,
        array $responseSpec,
        string $skipReason,
    ): self {
        return new self(
            $outcome,
            $matchedPath,
            $statusKey,
            $contentType,
            message: null,
            skipReason: $skipReason,
            responseSpec: $responseSpec,
            schema: null,
            version: null,
            jsonSchemaDialect: null,
            discriminatorContext: null,
        );
    }
}
