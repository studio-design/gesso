<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\Golden\Enums;

use Studio\Gesso\Tests\Integration\Golden\StrictBaselineCliGoldenTest;

/**
 * Bound by name to `#/components/schemas/Species` in
 * `tests/fixtures/golden/golden.json`; the enum binding baseline cases of
 * {@see StrictBaselineCliGoldenTest} record it.
 */
enum Species: string
{
    case Dog = 'dog';
    case Cat = 'cat';
}
