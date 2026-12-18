<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Studio\Gesso\OpenApiVersion;

use function array_is_list;
use function array_key_exists;
use function is_array;

/**
 * The example values a spec node declares, in the order a consumer should try
 * them. Shared by the response fake and `gesso stubs` so both pick the same
 * value; `gesso doctor` (GSO314) checks every value listed here against its
 * schema.
 *
 * `externalValue` entries are skipped: Gesso never fetches them.
 *
 * @internal Selection rule shared between fakes and stubs, not a public API.
 */
final class SpecExamples
{
    /**
     * A Media Type, Parameter or Header Object: the singular `example`, then
     * every `examples` entry's `value` (OpenAPI forbids declaring both).
     *
     * @param array<array-key, mixed> $node
     *
     * @return list<mixed>
     */
    public static function ofNode(array $node): array
    {
        $values = array_key_exists('example', $node) ? [$node['example']] : [];
        foreach (is_array($node['examples'] ?? null) ? $node['examples'] : [] as $example) {
            if (is_array($example) && array_key_exists('value', $example)) {
                $values[] = $example['value'];
            }
        }

        return $values;
    }

    /**
     * A Schema Object: `example`, then — from OpenAPI 3.1, where it is the JSON
     * Schema 2020-12 keyword — every entry of the `examples` array.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return list<mixed>
     */
    public static function ofSchema(array $schema, OpenApiVersion $version): array
    {
        $values = array_key_exists('example', $schema) ? [$schema['example']] : [];
        $examples = $schema['examples'] ?? null;
        if ($version !== OpenApiVersion::V3_0 && is_array($examples) && array_is_list($examples)) {
            foreach ($examples as $example) {
                $values[] = $example;
            }
        }

        return $values;
    }
}
