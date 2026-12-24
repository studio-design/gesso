<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\IssueProperties;
use Studio\Gesso\SchemaOrigin;

use function addcslashes;

/**
 * One JSON Schema violation reported by {@see SchemaValidatorRunner}, keeping
 * the structured fields (instance pointer, failing keyword) that the flat
 * `[{pointer}] {message}` string rendering discards (issue #282, stage 2).
 *
 * `instancePath` is an RFC 6901 JSON Pointer into the validated instance:
 * `''` (empty string) is the document root and `'/'` is the property whose
 * name is the empty string. This deliberately diverges from opis's
 * `JsonPointer::pathToString()`, which renders both as `'/'` and cannot
 * distinguish them — {@see self::displayPath()} reproduces that legacy
 * rendering for the human-readable views. `keyword` is the JSON Schema
 * keyword that failed (`type`, `required`, …); it is null only for the
 * runner's defensive "no error detail" synthetic entry. `message` is the
 * human-readable prose without the pointer prefix. `schemaPointer`, `actual`
 * and `expected` locate the failing keyword in the validated schema and give
 * short JSON excerpts of both values; see
 * {@see SchemaValidatorRunner} (`context()`) for when each is null.
 * `origin` names where the failing schema node was declared before `$ref`
 * inlining, or is null when that cannot be established.
 * `properties` names the missing or unexpected members.
 * `truncated` marks the last violation of a schema run that
 * `validation.max_errors` may have stopped before opis collected every
 * violation.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final readonly class SchemaViolation
{
    public function __construct(
        public string $instancePath,
        public ?string $keyword,
        public string $message,
        public ?string $schemaPointer = null,
        public ?string $actual = null,
        public ?string $expected = null,
        public bool $truncated = false,
        public ?SchemaOrigin $origin = null,
        public ?IssueProperties $properties = null,
    ) {}

    /** Without the value and member names the instance brought. */
    public function redacted(): self
    {
        $properties = $this->properties?->kind === IssueProperties::UNEXPECTED ? new IssueProperties(IssueProperties::UNEXPECTED, [], true) : $this->properties;
        $actual = $this->actual === null ? null : CurlCommandFormatter::REDACTED_PLACEHOLDER;

        return new self($this->instancePath, $this->keyword, $this->message, $this->schemaPointer, $actual, $this->expected, $this->truncated, $this->origin, $properties);
    }

    public function withInstancePath(string $instancePath): self
    {
        return new self($instancePath, $this->keyword, $this->message, $this->schemaPointer, $this->actual, $this->expected, $this->truncated, $this->origin, $this->properties);
    }

    public function asTruncated(): self
    {
        return new self($this->instancePath, $this->keyword, $this->message, $this->schemaPointer, $this->actual, $this->expected, true, $this->origin, $this->properties);
    }

    /**
     * The pointer as historically rendered in the `[{pointer}] {message}`
     * error strings the body validators emit: the document root
     * shows as `'/'` (collapsing the RFC distinction with the empty-string
     * key, which also renders `'/'`). Kept so the flat error prose stays
     * byte-identical while `instancePath` itself is unambiguous.
     */
    public function displayPath(): string
    {
        // A property name can hold a line break or an escape sequence.
        return $this->instancePath === '' ? '/' : addcslashes($this->instancePath, "\0..\37\177");
    }
}
