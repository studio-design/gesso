<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Spectator\Spectator;
use Spectator\SpectatorServiceProvider;

require_once __DIR__ . '/ExchangeTestCase.php';

final class SpectatorTest extends ExchangeTestCase
{
    public function test_broken_exchanges_fail(): void
    {
        $this->assertBrokenExchangesFail();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Spectator::using(getenv('RIVALS_DOCUMENT') . '.json');
    }

    protected function assertContract(TestResponse $response): void
    {
        $response->assertValidRequest()->assertValidResponse($this->exchange['status']);
    }

    protected function getPackageProviders($app): array
    {
        return [SpectatorServiceProvider::class];
    }
}
