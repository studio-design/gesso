<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\ValidationIssue;

use function array_map;

/**
 * Response headers declared with `content` instead of `schema` (#991): a JSON
 * media type's value is decoded and validated against its schema, as a
 * `content` header parameter is; any other media type, or one without a
 * schema, is checked for presence only.
 */
final class ResponseHeaderContentTest extends TestCase
{
    private const VALID = '{"lat":10,"long":60,"nickname":null}';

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

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSpecCases(): iterable
    {
        yield 'OpenAPI 3.0' => ['response-header-content-3.0'];
        yield 'OpenAPI 3.1' => ['response-header-content-3.1'];
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_json_value_its_schema_accepts_passes(string $spec): void
    {
        $result = self::validate($spec, '/json/required', ['X-Point' => self::VALID]);

        $this->assertTrue($result->isValid(), $result->errorMessage());
        $this->assertFalse($result->isSkipped());
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_missing_required_json_header_fails(string $spec): void
    {
        $result = self::validate($spec, '/json/required', []);

        $this->assertSame([['required', 'X-Point']], self::keywords($result));
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_json_value_its_schema_rejects_fails(string $spec): void
    {
        $result = self::validate($spec, '/json/required', ['X-Point' => '{"lat":"x","long":60}']);

        $this->assertSame([['type', 'X-Point']], self::keywords($result));
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_value_that_is_not_json_fails(string $spec): void
    {
        $result = self::validate($spec, '/json/required', ['X-Point' => '{lat:10}']);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('[response-header.X-Point] value is not valid application/json', $result->errorMessage());
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function an_optional_json_header_is_validated_only_when_sent(string $spec): void
    {
        $this->assertTrue(self::validate($spec, '/json/optional', [])->isValid());
        $this->assertFalse(self::validate($spec, '/json/optional', ['X-Point' => '{"lat":10}'])->isValid());
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_json_suffix_media_type_is_decoded(string $spec): void
    {
        $this->assertTrue(self::validate($spec, '/json/suffix', ['X-Point' => self::VALID])->isValid());

        $result = self::validate($spec, '/json/suffix', ['X-Point' => 'nope']);
        $this->assertStringContainsString('[response-header.X-Point] value is not valid application/vnd.point+json', $result->errorMessage());
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_non_json_media_type_is_checked_for_presence_only(string $spec): void
    {
        $result = self::validate($spec, '/text/required', ['X-Point' => 'not an integer']);

        $this->assertTrue($result->isValid(), $result->errorMessage());
        $this->assertFalse($result->isSkipped());
        $this->assertSame([['required', 'X-Point']], self::keywords(self::validate($spec, '/text/required', [])));
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_json_media_type_without_a_schema_is_checked_for_presence_only(string $spec): void
    {
        $this->assertTrue(self::validate($spec, '/json/no-schema', ['X-Point' => '{not json'])->isValid());
        $this->assertSame([['required', 'X-Point']], self::keywords(self::validate($spec, '/json/no-schema', [])));
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_presence_only_header_sent_twice_is_present(string $spec): void
    {
        // Two Set-Cookie-style lines are one present header, not a value to pick.
        $this->assertTrue(self::validate($spec, '/text/required', ['X-Point' => ['a', 'b']])->isValid());
        $this->assertTrue(self::validate($spec, '/json/no-schema', ['X-Point' => ['a', 'b']])->isValid());
        $this->assertSame([['required', 'X-Point']], self::keywords(self::validate($spec, '/text/required', ['X-Point' => [null]])));
    }

    #[Test]
    #[DataProvider('provideSpecCases')]
    public function a_header_bag_shaped_value_is_unwrapped(string $spec): void
    {
        $this->assertTrue(self::validate($spec, '/json/required', ['x-point' => [self::VALID]])->isValid());
    }

    /**
     * @param array<string, mixed> $headers
     */
    private static function validate(string $spec, string $path, array $headers): OpenApiValidationResult
    {
        return (new OpenApiResponseValidator(new StrictRequiredTracker()))
            ->validateWithoutRecording($spec, 'GET', $path, 200, DecodedBody::present(['id' => 1]), 'application/json', $headers);
    }

    /**
     * @return list<array{null|string, null|string}>
     */
    private static function keywords(OpenApiValidationResult $result): array
    {
        return array_map(static fn(ValidationIssue $issue): array => [$issue->keyword, $issue->parameter], $result->issues());
    }
}
