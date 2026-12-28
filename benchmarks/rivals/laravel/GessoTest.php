<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

require_once __DIR__ . '/ExchangeTestCase.php';

final class GessoTest extends ExchangeTestCase
{
    use ValidatesOpenApiSchema;

    public function test_broken_exchanges_fail(): void
    {
        $this->assertBrokenExchangesFail();
    }

    // The trait has validated the request and the response by now: see gesso.php.
    protected function assertContract(TestResponse $response): void
    {
        $response->assertStatus($this->exchange['status']);
    }

    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // The provider reads gesso.php from the application's root, which is in Testbench here.
        $app['config']->set('gesso', require __DIR__ . '/gesso.php');
    }
}
