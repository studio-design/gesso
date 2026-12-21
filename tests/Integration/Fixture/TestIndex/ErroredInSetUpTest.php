<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\TestIndex;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Tests\Integration\TestIndexIntegrationTest;

/**
 * Run by {@see TestIndexIntegrationTest}: the last test's setUp() throws, so
 * PHPUnit never emits its Finished event, and tearDownAfterClass() then
 * validates a response that must not be attributed to that test.
 */
final class ErroredInSetUpTest extends TestCase
{
    public static function tearDownAfterClass(): void
    {
        (new OpenApiResponseValidator())->validate('test-index', 'GET', '/cats', 200, DecodedBody::present(['id' => 1]), 'application/json');
    }

    protected function setUp(): void
    {
        if ($this->name() === 'test_aborted') {
            throw new RuntimeException('setUp failed before the test was prepared');
        }
    }

    #[Test]
    public function test_validates(): void
    {
        $this->assertTrue((new OpenApiResponseValidator())->validate('test-index', 'GET', '/pets', 200, DecodedBody::present(['id' => 1]), 'application/json')->isValid());
    }

    #[Test]
    public function test_aborted(): void
    {
        $this->fail('setUp() aborts this test.');
    }
}
