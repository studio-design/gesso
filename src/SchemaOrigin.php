<?php

declare(strict_types=1);

namespace Studio\Gesso;

/**
 * Where the schema node behind a {@see ValidationIssue} was declared before
 * `$ref` inlining: the spec file and the RFC 6901 pointer inside it.
 *
 * `file` is relative to the spec base path (`/`-separated), a redacted URL
 * for HTTP(S) references, or null when the root document's location is
 * unknown. `pointer` has no leading `#`; `''` is a reference to a whole file.
 */
final readonly class SchemaOrigin
{
    public function __construct(
        public ?string $file,
        public string $pointer,
    ) {}
}
