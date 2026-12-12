<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use function array_change_key_case;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class HeaderNormalizer
{
    /**
     * Lower-case the keys of the caller-supplied headers map. An all-digit
     * header name (`123`) is an int key in PHP and is kept as one, so it
     * matches the same spec name. Values are returned as-is; array/scalar
     * discrimination happens at the validation site so the "how many values"
     * decision is visible there.
     *
     * When two keys collapse to the same lower-case form (e.g. both
     * `X-Foo` and `x-foo` are present), later entries overwrite earlier ones
     * — HTTP treats these as the same header so the behaviour matches what
     * most frameworks surface to application code.
     *
     * @param array<array-key, mixed> $headers
     *
     * @return array<array-key, mixed>
     */
    public static function normalize(array $headers): array
    {
        return array_change_key_case($headers);
    }
}
