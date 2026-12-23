<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use InvalidArgumentException;
use Studio\Gesso\Spec\OpenApiRefResolver;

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
     * in the schema.
     */
    public function failedConstraint(): ?string
    {
        $pointer = $this->pointerIn($this->schema);

        return $pointer === null ? null : "keyword 'pattern' at schema pointer '{$pointer}'";
    }

    /** @param array<array-key, mixed> $node */
    private function pointerIn(array $node): ?string
    {
        if (($node['pattern'] ?? null) === $this->pattern) {
            return '/pattern';
        }
        foreach ($node as $key => $child) {
            $pointer = is_array($child) ? $this->pointerIn($child) : null;
            if ($pointer !== null) {
                return '/' . OpenApiRefResolver::escapePointerSegment((string) $key) . $pointer;
            }
        }

        return null;
    }
}
