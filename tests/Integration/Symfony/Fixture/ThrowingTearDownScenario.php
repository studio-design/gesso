<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony\Fixture;

use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Symfony\ValidatesOpenApiExchanges;

/**
 * Run in a child PHPUnit before UnvalidatedScenario: its tearDown() throws,
 * and the next class must not inherit this test's validation.
 */
#[OpenApiSpec('petstore-3.0')]
final class ThrowingTearDownScenario extends ExchangeWebTestCase
{
    use ValidatesOpenApiExchanges;

    protected function tearDown(): void
    {
        static::ensureKernelShutdown();

        throw new RuntimeException('user tearDown failed');
    }

    #[Test]
    public function a_test_whose_tear_down_throws(): void
    {
        $this->addToAssertionCount(1);
    }
}
