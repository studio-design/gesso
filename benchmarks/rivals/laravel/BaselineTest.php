<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/ExchangeTestCase.php';

final class BaselineTest extends ExchangeTestCase
{
    protected function assertContract(TestResponse $response): void
    {
        $response->assertStatus($this->exchange['status']);
    }
}
