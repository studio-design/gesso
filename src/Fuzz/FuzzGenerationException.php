<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use Closure;
use RuntimeException;

/** @internal */
final class FuzzGenerationException extends RuntimeException
{
    /** The input the value was for, e.g. `query parameter 'limit'`; null for a body. */
    public ?string $input = null;

    /**
     * @param null|Closure(): ?string $constraint names the failed keyword and its schema pointer
     */
    public function __construct(
        string $message,
        public readonly int $caseIndex,
        private readonly ?Closure $constraint = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Validates again, so call it only to report the failure: the generators
     * catch this exception over and over while they search.
     */
    public function failedConstraint(): ?string
    {
        $constraint = $this->constraint === null ? null : ($this->constraint)();

        return $constraint === null || $this->input === null ? $constraint : "{$constraint} of {$this->input}";
    }
}
