<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Schema\Fixture\AutoDiscovery\ByNameClean;

// No attribute: binds to components.schemas.Shade by name, with no drift.
enum Shade: string
{
    case Light = 'light';
    case Dark = 'dark';
}
