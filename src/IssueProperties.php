<?php

declare(strict_types=1);

namespace Studio\Gesso;

/**
 * The object members a {@see ValidationIssue} is about: those a `required`
 * list misses, or those `additionalProperties: false` /
 * `unevaluatedProperties: false` rejects.
 *
 * `kind` is `missing` or `unexpected`; a minor release may add kinds. `names`
 * holds exact property names of the object at the issue's `instancePath`,
 * unescaped and in the validator's order. `truncated` is true when there may
 * be more: over 20 names, a name longer than 80 characters or not valid
 * UTF-8 (left out, never shortened), a `required` list cut at
 * `validation.max_errors`, or names withheld under a credential-like name.
 */
final readonly class IssueProperties
{
    public const MISSING = 'missing';
    public const UNEXPECTED = 'unexpected';

    /** @param list<string> $names */
    public function __construct(
        public string $kind,
        public array $names,
        public bool $truncated = false,
    ) {}
}
