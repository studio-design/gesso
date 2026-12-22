<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\RuleParity;

/**
 * What a field's validation rules say, reduced to the keywords the rule
 * parity check compares with a schema.
 *
 * @internal Built by the Laravel rule normalizer and read by
 *           {@see ConstraintComparator}; not a public contract.
 */
final readonly class FieldConstraints
{
    /**
     * @param string $path Laravel dot path (`a.*.b`; `\.` is a literal dot).
     * @param 'optional'|'required'|'unknown' $presence
     * @param ?bool $nullable true = accepts null, false = rejects null, null = cannot tell.
     * @param null|'array'|'boolean'|'integer'|'list'|'number'|'scalar'|'string' $type The type rule, if any. `scalar` is integer / numeric /
     *                                                                                 boolean, which also accept strings, so it is never compared.
     * @param null|'array'|'file'|'numeric'|'string' $sizeOf What min/max/size measure, decided
     *                                                       in Laravel `getSize()` order: numeric, array, file, string.
     * @param ?list<string> $enum Stringified `in` / `Rule::in` / `Rule::enum` values.
     * @param bool $complete Every rule on the field was understood, so a type, enum or bound
     *                       only the schema has is a real difference. Presence and nullability
     *                       carry their own "cannot tell".
     * @param bool $rejectsEmpty Whether the rules reject '' and [], as `required` does.
     */
    public function __construct(
        public string $path,
        public string $presence = 'unknown',
        public ?bool $nullable = null,
        public ?string $type = null,
        public ?string $sizeOf = null,
        public ?array $enum = null,
        public null|float|int $min = null,
        public null|float|int $max = null,
        public bool $complete = false,
        public bool $rejectsEmpty = false,
    ) {}
}
