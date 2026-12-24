<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use InvalidArgumentException;

use function sprintf;

/**
 * No cases are generated for a schema that reaches a recursive one.
 * {@see OpenApiSchemaConverter::convert()} throws it at the first such
 * reference, and catches it itself unless the schema is for a generator.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class RecursiveSchemaNotGenerated extends InvalidArgumentException
{
    public function __construct(string $ref)
    {
        parent::__construct(sprintf('RecursiveSchema: cases for %s are not generated.', $ref));
    }
}
