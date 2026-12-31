<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;

/** One invalid path template must not stop the validation of the other paths (issue #1211). */
final class RefusedPathTemplateTest extends TestCase
{
    private const SPEC = 'duplicate-placeholder';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{Closure(string): OpenApiValidationResult}> */
    public static function provideA_request_to_the_invalid_template_fails_with_the_reasonCases(): iterable
    {
        yield 'request' => [static fn(string $path): OpenApiValidationResult => (new OpenApiRequestValidator())->validate(self::SPEC, 'GET', $path, [], [], DecodedBody::absent())];
        yield 'response' => [static fn(string $path): OpenApiValidationResult => (new OpenApiResponseValidator())->validate(self::SPEC, 'GET', $path, 200, DecodedBody::present(['id' => 1]), 'application/json')];
    }

    /** @param Closure(string): OpenApiValidationResult $validate */
    #[DataProvider('provideA_request_to_the_invalid_template_fails_with_the_reasonCases')]
    #[Test]
    public function a_request_to_the_invalid_template_fails_with_the_reason(Closure $validate): void
    {
        $this->assertTrue($validate('/a')->isValid());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Duplicate path placeholder name 'x' in spec path '/b/{x}/{x}'");

        $validate('/b/1/2');
    }
}
