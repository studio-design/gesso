<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\TestIndex;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Tests\Integration\TestIndexIntegrationTest;

use function class_exists;

/**
 * Issue #1107, run by {@see TestIndexIntegrationTest}: the same response
 * validated in this process and in child processes of their own.
 */
final class IsolatedTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function provideIsolated_with_dataCases(): iterable
    {
        yield 'secret-data-set-name' => ['secret-argument-value'];
        yield 'another-data-set' => ['another-argument'];
    }

    #[Test]
    public function test_ordinary(): void
    {
        $this->validate('/pets', ['id' => 1]);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function test_isolated(): void
    {
        $this->validate('/pets', ['id' => 1]);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideIsolated_with_dataCases')]
    public function test_isolated_with_data(string $token): void
    {
        $this->validate('/cats', ['id' => 2]);
        $this->assertNotSame('', $token);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function test_isolated_without_gesso(): void
    {
        $this->assertFalse(class_exists(RunState::class, false), 'The run settings must wait until a test uses Gesso.');
    }

    private function validate(string $path, mixed $body): void
    {
        $result = (new OpenApiResponseValidator())->validate('test-index', 'GET', $path, 200, DecodedBody::present($body), 'application/json');
        $this->assertTrue($result->isValid(), $result->errorMessage());
    }
}
