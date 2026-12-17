<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Helpers;

use Studio\Gesso\Spec\OpenApiRefResolver;

use function is_array;

/**
 * For tests that pin the shape `$ref` resolution produces: the resolver's
 * origin markers are pinned on their own in `OpenApiRefResolverOriginTest`.
 */
trait StripsSchemaOrigins
{
    private static function withoutOrigins(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }

        unset($node[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION]);
        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $node[$key] = self::withoutOrigins($child);
            }
        }

        return $node;
    }
}
