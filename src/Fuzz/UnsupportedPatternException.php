<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use InvalidArgumentException;
use Studio\Gesso\Spec\OpenApiRefResolver;

use function count;
use function is_array;
use function sprintf;

/** @internal Lets `gesso fuzz:export` say where the pattern sits. */
final class UnsupportedPatternException extends InvalidArgumentException
{
    /** @var array<array-key, mixed> the schema generation ran on, when the catcher knows it */
    public array $schema = [];

    public function __construct(private readonly string $pattern)
    {
        parent::__construct(sprintf(
            "String pattern '%s' is outside the fuzz generator's supported synthesis subset.",
            $pattern,
        ));
    }

    /**
     * Searched for rather than recorded: the generator throws from a node it
     * has merged from `allOf` and branches, whose own pointer need not exist
     * in the schema. Null when the pattern sits in more than one place, since
     * nothing tells which one stopped generation.
     */
    public function failedConstraint(): ?string
    {
        $pointers = $this->pointersIn($this->schema);

        return count($pointers) === 1 ? "keyword 'pattern' at schema pointer '{$pointers[0]}'" : null;
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return list<string>
     */
    private function pointersIn(array $node, string $at = ''): array
    {
        $pointers = ($node['pattern'] ?? null) === $this->pattern ? [$at . '/pattern'] : [];
        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $pointers = [...$pointers, ...$this->pointersIn($child, $at . '/' . OpenApiRefResolver::escapePointerSegment((string) $key))];
            }
        }

        return $pointers;
    }
}
