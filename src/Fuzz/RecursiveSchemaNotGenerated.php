<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use InvalidArgumentException;
use Throwable;

/**
 * A generator has no case for a recursive schema.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class RecursiveSchemaNotGenerated extends InvalidArgumentException
{
    public function __construct(string $reason, ?Throwable $previous = null)
    {
        parent::__construct('RecursiveSchema: ' . $reason, 0, $previous);
    }

    /** @param null|Throwable $failure what the generators say of the finite form; null when the schema refuses their value */
    public static function noCase(?Throwable $failure = null): self
    {
        return new self(
            'no case could be generated. ' . ($failure?->getMessage() ?? 'The value found does not satisfy the schema.')
            . ' Where the schema leads back to itself, only required members are generated.',
            $failure,
        );
    }
}
