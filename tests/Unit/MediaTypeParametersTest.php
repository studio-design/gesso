<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Fuzz\GeneratedResponseCase;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;
use Studio\Gesso\OpenApiFakeResponse;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;

use function array_column;
use function array_fill_keys;
use function array_keys;
use function is_int;

/** Issue #1208: a media type key such as `application/json; charset=utf-8` was never matched. */
final class MediaTypeParametersTest extends TestCase
{
    private const SPEC = 'media-type-parameters';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::resetCurrent();
    }

    protected function tearDown(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string, bool}> path, Content-Type, the selected key, whether its `id` is an integer */
    public static function provideThe_body_is_validated_against_the_matching_keyCases(): iterable
    {
        yield 'message without parameters' => ['/charset', 'application/json', 'application/json; charset=utf-8', true];
        yield 'message with the same parameters' => ['/charset', 'application/json;charset="UTF-8"', 'application/json; charset=utf-8', true];
        yield 'message with other parameters' => ['/charset', 'application/json; charset=latin1', 'application/json; charset=utf-8', true];
        yield 'first of two versions' => ['/versions', 'application/json; version=1', 'application/json; version=1', true];
        yield 'second of two versions' => ['/versions', 'application/json; version=2', 'application/json; version=2', false];
        yield 'neither version' => ['/versions', 'application/json', 'application/json; version=1', true];
        yield 'bare key declared second' => ['/bare-second', 'application/json', 'application/json', false];
        yield 'another JSON type with parameters first' => ['/other-type-first', 'application/json', 'application/json', true];
        yield 'another JSON type first' => ['/other-type-first-bare', 'application/json', 'application/json; charset=utf-8', true];
        yield 'the other JSON type itself' => ['/other-type-first', 'application/vnd.api+json', 'application/vnd.api+json; charset=utf-8', false];
        yield 'full wildcard' => ['/any', 'application/json', '*/*', true];
        yield 'full wildcard beside another JSON type' => ['/json-or-any', 'application/problem+json', '*/*', true];
        yield 'charset key declared first' => ['/bare-second', 'application/json; charset=utf-8', 'application/json; charset=utf-8', true];
    }

    /** @return iterable<string, array{list<string>, string, ?string}> */
    public static function provideNon_json_keys_match_the_same_wayCases(): iterable
    {
        yield 'parameters on the key' => [['text/plain; charset=utf-8'], 'text/plain', 'text/plain; charset=utf-8'];
        yield 'equal parameters in another order' => [['text/csv; header=absent', 'text/csv; header=present; charset=utf-8'], 'text/csv; charset=utf-8; header=present', 'text/csv; header=present; charset=utf-8'];
        yield 'an exact type before a range' => [['text/*; charset=utf-8', 'text/plain; charset=latin1'], 'text/plain; charset=utf-8', 'text/plain; charset=latin1'];
        yield 'a range with parameters' => [['text/*; charset=utf-8'], 'text/html', 'text/*; charset=utf-8'];
        yield 'another type' => [['text/plain; charset=utf-8'], 'text/html', null];
    }

    #[DataProvider('provideThe_body_is_validated_against_the_matching_keyCases')]
    #[Test]
    public function the_body_is_validated_against_the_matching_key(string $path, string $contentType, string $key, bool $integer): void
    {
        $valid = DecodedBody::present(['id' => $integer ? 1 : 'x']);
        $wrong = DecodedBody::present(['id' => $integer ? 'x' : 1]);

        $response = (new OpenApiResponseValidator())->validate(self::SPEC, 'POST', $path, 200, $valid, $contentType);
        $this->assertTrue($response->isValid());
        $this->assertFalse($response->isSkipped());
        $this->assertSame($key, $response->matchedContentType());
        $this->assertFalse((new OpenApiResponseValidator())->validate(self::SPEC, 'POST', $path, 200, $wrong, $contentType)->isValid());

        $request = new OpenApiRequestValidator();
        $this->assertTrue($request->validate(self::SPEC, 'POST', $path, [], [], $valid, $contentType)->isValid());
        $this->assertFalse($request->validate(self::SPEC, 'POST', $path, [], [], $wrong, $contentType)->isValid());
    }

    #[Test]
    public function a_validated_body_covers_the_key_as_the_document_spells_it(): void
    {
        (new OpenApiResponseValidator())->validate(self::SPEC, 'POST', '/charset', 200, DecodedBody::present(['id' => 1]), 'application/json');

        $states = [];
        foreach (OpenApiCoverageTracker::current()->computeCoverageOn(self::SPEC)['endpoints'] as $endpoint) {
            $states[$endpoint['path']] = array_column($endpoint['responses'], 'state', 'contentTypeKey');
        }
        $this->assertSame(['application/json; charset=utf-8' => ResponseCoverageState::Validated], $states['/charset']);
    }

    #[Test]
    public function the_first_json_key_answers_for_an_unknown_type(): void
    {
        $content = ['application/json; version=1' => [], 'application/json' => []];

        $this->assertSame('application/json; version=1', ContentTypeMatcher::findJsonContentType($content));
    }

    /** @param list<string> $keys */
    #[DataProvider('provideNon_json_keys_match_the_same_wayCases')]
    #[Test]
    public function non_json_keys_match_the_same_way(array $keys, string $contentType, ?string $expected): void
    {
        $this->assertSame($expected, ContentTypeMatcher::findContentTypeKey($contentType, array_fill_keys($keys, [])));
    }

    #[Test]
    public function a_fake_of_one_version_validates_as_that_version(): void
    {
        foreach (['application/json; version=1' => true, 'application/json; version=2' => false] as $contentType => $integer) {
            $fake = OpenApiFakeResponse::for(self::SPEC, 'POST', '/versions', 200, $contentType);

            $this->assertSame($contentType, $fake->contentType());
            $this->assertSame($integer, is_int($fake->body()['id']));
        }
    }

    #[Test]
    public function a_range_with_parameters_is_still_a_range(): void
    {
        $this->assertSame('text/plain', OpenApiFakeResponse::for(self::SPEC, 'GET', '/ranges', 201, 'text/plain; charset=utf-8')->contentType());
        $this->assertSame('application/problem+json', OpenApiFakeResponse::for(self::SPEC, 'GET', '/ranges', 200, 'application/problem+json')->contentType());

        $keys = [];
        OpenApiResponseExplorer::exploreSpec(self::SPEC)
            ->includeOperations(['getRange'])
            ->mapResponse(
                'getRange',
                200,
                static function (GeneratedResponseCase $case) use (&$keys): array {
                    $keys[$case->contentType] = $case->replaySnippet();

                    return $case->bodyAsArray() ?? [];
                },
                static fn(array $decoded): array => $decoded,
            )
            ->assertRoundTrips();
        $this->assertSame(['application/*; charset=utf-8'], array_keys($keys));
        $this->assertStringContainsString('200, NULL, seed:', $keys['application/*; charset=utf-8']);
    }

    #[Test]
    public function a_case_of_a_full_wildcard_replays_with_a_json_type(): void
    {
        $cases = OpenApiResponseExplorer::explore(self::SPEC, 'POST', '/any', 200, 'application/json')->cases;

        $this->assertSame('*/*', $cases[0]->contentType);
        $this->assertStringContainsString("200, 'application/json', seed:", $cases[0]->replaySnippet());
    }

    #[Test]
    public function a_generated_request_uses_the_key_the_validator_selects(): void
    {
        foreach (['/charset', '/versions', '/bare-second', '/other-type-first', '/other-type-first-bare'] as $path) {
            foreach (OpenApiEndpointExplorer::explore(self::SPEC, 'POST', $path, cases: 3, seed: 1) as $case) {
                $result = (new OpenApiRequestValidator())->validate(self::SPEC, 'POST', $path, [], [], DecodedBody::present($case->body), $case->contentType);
                $this->assertTrue($result->isValid(), $path . ': ' . $result->errorMessage());
            }
        }
    }
}
