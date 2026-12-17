<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony\Fixture;

use Symfony\Contracts\Service\ResetInterface;

/** A service `services_resetter` clears, to see when it runs. */
final class ResettableProbe implements ResetInterface
{
    public int $value = 0;

    public function reset(): void
    {
        $this->value = 0;
    }
}
