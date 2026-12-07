<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use stdClass;

use function is_array;

/**
 * Reads a spec-keyed map back from sidecar state.
 *
 * PHP stores the spec name "0" as the integer key 0, so a map holding only
 * "0" (or "0", "1", …) is a list: `json_encode()` writes it as a JSON array
 * unless the writer casts it to `(object)`, and `json_decode(..., true)`
 * hands integer keys back either way. Writers cast; this reader accepts the
 * object, the integer keys, and the list that writers 2.7 through 3.0.0-beta.3
 * produced (issue #916).
 *
 * @internal Sidecar state plumbing shared by the trackers; not public API.
 */
final class SpecKeyedMap
{
    private function __construct() {}

    /**
     * @return null|list<array{string, mixed}> spec name and value pairs, or null when `$raw` is not a map
     */
    public static function entries(mixed $raw): ?array
    {
        if ($raw instanceof stdClass) {
            $raw = (array) $raw;
        }
        if (!is_array($raw)) {
            return null;
        }
        $entries = [];
        foreach ($raw as $specName => $value) {
            $entries[] = [(string) $specName, $value];
        }

        return $entries;
    }
}
