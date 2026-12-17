<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\TestIndex;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Tests\Integration\TestIndexIntegrationTest;

/**
 * The suite of issue #1015, run by {@see TestIndexIntegrationTest}: three
 * methods each validate one response, and one data provider whose data set
 * names and arguments must never reach the index.
 */
final class TraceTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function provideProvidedCases(): iterable
    {
        yield 'secret-data-set-name' => ['secret-argument-value'];
        yield 'another-data-set' => ['another-argument'];
    }

    #[Test]
    public function test_pet_allowed(): void
    {
        $this->validate('/pets', 200, ['id' => 1]);
    }

    #[Test]
    public function test_pet_denied(): void
    {
        $this->validate('/pets', 403, ['message' => 'no']);
    }

    #[Test]
    public function test_cats(): void
    {
        $this->validate('/cats', 200, ['id' => 2]);
    }

    #[Test]
    #[DataProvider('provideProvidedCases')]
    public function test_provided(string $token): void
    {
        $this->validate('/ranged', 201, ['id' => 3]);
        $this->assertNotSame('', $token);
    }

    private function validate(string $path, int $status, mixed $body): void
    {
        $result = (new OpenApiResponseValidator())->validate('test-index', 'GET', $path, $status, DecodedBody::present($body), 'application/json');
        $this->assertTrue($result->isValid(), $result->errorMessage());
    }
}
