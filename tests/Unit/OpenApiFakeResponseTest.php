<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const ARRAY_FILTER_USE_KEY;
use const JSON_THROW_ON_ERROR;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiFakeResponse;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_filter;
use function array_keys;
use function array_map;
use function json_decode;
use function strtolower;

final class OpenApiFakeResponseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        SdkExerciseCoverageTracker::resetCurrent();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFakes_a_discriminated_one_of_whose_branches_do_not_pin_the_propertyCases(): iterable
    {
        foreach (['unpinned-discriminator-3.1', 'unpinned-discriminator-3.0'] as $spec) {
            foreach (['/root', '/property', '/items', '/map-min', '/reversed', '/partial'] as $path) {
                yield $spec . ' ' . $path => [$spec, $path];
            }
        }
        yield 'openapi-3.2 default mapping' => ['openapi-3.2', '/v1/pets/{petId}'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFakes_a_discriminated_one_of_below_the_root_schemaCases(): iterable
    {
        foreach (['nested-discriminator-3.1', 'nested-discriminator-3.0'] as $spec) {
            foreach (['/root', '/property', '/items', '/map-min', '/map'] as $path) {
                yield $spec . ' ' . $path => [$spec, $path];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFakes_a_discriminated_one_of_under_unique_items_prefix_items_or_all_ofCases(): iterable
    {
        yield 'discriminator-placements-3.1 /prefix' => ['discriminator-placements-3.1', '/prefix'];
        foreach (['discriminator-placements-3.1', 'discriminator-placements-3.0'] as $spec) {
            foreach (['/unique', '/all-of', '/all-of-property'] as $path) {
                yield $spec . ' ' . $path => [$spec, $path];
            }
        }
    }

    #[Test]
    public function a_target_fakes_the_callback_operation_and_generates_its_body(): void
    {
        $target = OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');

        $fake = OpenApiFakeResponse::for('webhooks-callbacks-3.1', 'POST', '/ignored', target: $target);

        $this->assertSame(200, $fake->status());
        $this->assertSame('application/json', $fake->contentType());
        $result = (new OpenApiResponseValidator(StrictRequiredTracker::current()))->validate(
            'webhooks-callbacks-3.1',
            'POST',
            '/ignored',
            $fake->status(),
            DecodedBody::decodeJson($fake->content()),
            $fake->contentType(),
            target: $target,
        );
        $this->assertTrue($result->isValid(), $result->errorMessage());
        $this->assertSame([], SdkExerciseCoverageTracker::current()->observationsForSpecOn('webhooks-callbacks-3.1'));
    }

    #[Test]
    public function a_target_without_responses_keeps_the_no_2xx_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("No 2xx response is declared for POST #/webhooks/petDeleted in 'webhooks-callbacks-3.1' spec");

        OpenApiFakeResponse::for('webhooks-callbacks-3.1', 'POST', '/', target: OpenApiPathItem::webhook('petDeleted'));
    }

    #[Test]
    public function example_wins_over_schema(): void
    {
        $fake = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/pets/7');

        $this->assertSame(200, $fake->status());
        $body = $fake->body();
        $this->assertIsArray($body);
        $this->assertSame(7, $body['id']);
        $this->assertStringContainsString('"meta":{}', $fake->content());
        $this->assertStringContainsString('"tags":[]', $fake->content());
        $this->assertSame('application/json', $fake->headers()['Content-Type']);
        $this->assertSame('application/json', $fake->contentType());
    }

    #[Test]
    public function template_path_resolves_like_a_concrete_path(): void
    {
        $concrete = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/pets/7');
        $template = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/pets/{id}');

        $this->assertSame($concrete->status(), $template->status());
        $this->assertSame($concrete->headers(), $template->headers());
        $this->assertSame($concrete->content(), $template->content());
    }

    #[Test]
    public function first_examples_entry_is_used(): void
    {
        $fake = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/pets/7', 404);

        $this->assertSame(404, $fake->status());
        $this->assertSame('{"title":"Pet not found","status":404}', $fake->content());
        $this->assertSame('application/problem+json', $fake->headers()['Content-Type']);
    }

    #[Test]
    public function default_status_is_lowest_declared_2xx(): void
    {
        $this->assertSame(201, OpenApiFakeResponse::for('consumer-fake', 'POST', '/v1/pets')->status());
    }

    #[Test]
    public function default_only_response_fakes_as_200(): void
    {
        $fake = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/legacy');

        $this->assertSame(200, $fake->status());
        $this->assertResponseIsValid('GET', '/v1/legacy', $fake);
    }

    #[Test]
    public function generated_body_validates_against_the_spec(): void
    {
        $created = OpenApiFakeResponse::for('consumer-fake', 'POST', '/v1/pets');
        $this->assertIsArray($created->body());
        $this->assertResponseIsValid('POST', '/v1/pets', $created);

        $this->assertResponseIsValid('GET', '/v1/pets/7', OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/pets/7'));
        $this->assertResponseIsValid('POST', '/v1/pets', OpenApiFakeResponse::for('consumer-fake', 'POST', '/v1/pets', 422));
    }

    #[Test]
    public function generation_is_deterministic(): void
    {
        $this->assertSame(
            OpenApiFakeResponse::for('consumer-fake', 'POST', '/v1/pets')->content(),
            OpenApiFakeResponse::for('consumer-fake', 'POST', '/v1/pets')->content(),
        );
    }

    #[Test]
    public function declared_headers_are_emitted_as_strings(): void
    {
        $headers = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/pets/7')->headers();

        $this->assertSame('req-1', $headers['X-Request-Id']);
        $this->assertMatchesRegularExpression('/^\d+$/', $headers['X-RateLimit-Remaining']);
        // The spec's `Content-Type` header entry is ignored; only the media type is sent.
        $this->assertSame(['Content-Type'], array_keys(array_filter(
            $headers,
            static fn(string $name): bool => strtolower($name) === 'content-type',
            ARRAY_FILTER_USE_KEY,
        )));
        $this->assertSame('application/json', $headers['Content-Type']);
    }

    #[Test]
    public function no_content_response_has_no_body_or_content_type(): void
    {
        $fake = OpenApiFakeResponse::for('consumer-fake', 'DELETE', '/v1/pets/7');

        $this->assertSame(204, $fake->status());
        $this->assertNull($fake->body());
        $this->assertSame('', $fake->content());
        $this->assertNull($fake->contentType());
        $this->assertArrayNotHasKey('Content-Type', $fake->headers());
        $this->assertArrayHasKey('X-Deleted-At', $fake->headers());
    }

    #[Test]
    public function non_json_example_is_sent_verbatim(): void
    {
        $fake = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/export');

        $this->assertSame("id,name\n7,Fido\n", $fake->content());
        $this->assertSame('text/csv', $fake->headers()['Content-Type']);
    }

    #[Test]
    public function application_range_falls_back_to_json(): void
    {
        $fake = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/anything');

        $this->assertSame('application/json', $fake->headers()['Content-Type']);
        $decoded = json_decode($fake->content(), true);
        $this->assertIsArray($decoded);
        $this->assertIsBool($decoded['ok']);
    }

    #[Test]
    public function non_json_range_requires_explicit_content_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('image/*');

        OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/image');
    }

    #[Test]
    public function undeclared_status_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('418');

        // `default` is declared for this operation, so 418 would resolve to
        // it; ask PUT instead, which declares only 400.
        OpenApiFakeResponse::for('consumer-fake', 'PUT', '/v1/pets/7', 418);
    }

    #[Test]
    public function unknown_operation_is_rejected(): void
    {
        foreach ([['PATCH', '/v1/pets/7'], ['GET', '/nope']] as [$method, $path]) {
            try {
                OpenApiFakeResponse::for('consumer-fake', $method, $path);
                $this->fail("{$method} {$path} should be rejected");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    #[Test]
    public function no_2xx_requires_explicit_status(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No 2xx response');

        OpenApiFakeResponse::for('consumer-fake', 'PUT', '/v1/pets/7');
    }

    #[Test]
    public function nothing_to_fake_is_loud(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No example and no JSON schema');

        OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/html');
    }

    #[Test]
    public function malformed_response_node_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Malformed 'responses[200]'");

        OpenApiFakeResponse::for('malformed-response', 'GET', '/things');
    }

    #[Test]
    public function explicit_undeclared_media_type_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Media type 'application/json' is not declared");

        // The validator's JSON fallback would otherwise answer with text/csv.
        OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/export', 200, 'application/json');
    }

    #[Test]
    public function explicit_declared_media_type_is_selected(): void
    {
        $fake = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/pets/7', 404, 'application/problem+json');

        $this->assertSame('application/problem+json', $fake->contentType());
    }

    #[Test]
    public function malformed_header_entry_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('[response-header.X-Rate] header definition must be an object');

        OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/broken-headers');
    }

    #[Test]
    public function declared_content_length_is_left_to_the_client(): void
    {
        $this->assertArrayNotHasKey('Content-Length', OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/legacy')->headers());
    }

    #[Test]
    public function explicit_media_type_selects_its_own_entry(): void
    {
        // The validator would fall back to the application/json entry; the
        // fake answers from the application/* entry the type matches.
        $fake = OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/search', 200, 'application/vnd.pets+json');

        $this->assertSame('application/vnd.pets+json', $fake->headers()['Content-Type']);
        $this->assertSame('{"vendor":true}', $fake->content());
    }

    #[Test]
    public function an_empty_object_header_example_is_an_empty_simple_value(): void
    {
        // `simple` joins an object's name/value pairs with commas: none for `{}`.
        $optional = OpenApiFakeResponse::for('declared-empty-objects', 'GET', '/optional-headers')->headers();
        $this->assertSame('', $optional['X-Optional'] ?? null);

        $required = OpenApiFakeResponse::for('declared-empty-objects', 'GET', '/headers')->headers();
        $this->assertSame('', $required['X-Required'] ?? null);
    }

    #[Test]
    public function required_header_without_schema_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('[response-header.X-Need] required header has no schema');

        OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/headless');
    }

    #[Test]
    public function a_required_json_content_header_is_generated_as_json(): void
    {
        foreach (['response-header-content-3.0', 'response-header-content-3.1'] as $spec) {
            $fake = OpenApiFakeResponse::for($spec, 'GET', '/json/required');
            $value = json_decode($fake->headers()['X-Point'] ?? '', true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($value, $spec);
            $this->assertArrayHasKey('lat', $value, $spec);
            $this->assertArrayHasKey('long', $value, $spec);

            $result = (new OpenApiResponseValidator(new StrictRequiredTracker()))->validateWithoutRecording(
                $spec,
                'GET',
                '/json/required',
                $fake->status(),
                DecodedBody::decodeJson($fake->content()),
                $fake->contentType(),
                $fake->headers(),
            );
            $this->assertTrue($result->isValid(), "{$spec}: {$result->errorMessage()}");
        }
    }

    #[Test]
    public function a_content_header_uses_its_media_type_example(): void
    {
        $this->assertSame('{"lat":1,"long":2}', OpenApiFakeResponse::for('response-header-content-3.1', 'GET', '/example')->headers()['X-Point'] ?? null);
    }

    #[Test]
    public function a_required_non_json_content_header_without_example_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[response-header.X-Point] required header cannot be generated from its schema; add an `example`');

        OpenApiFakeResponse::for('response-header-content-3.1', 'GET', '/text/required');
    }

    #[Test]
    public function a_malformed_content_header_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("[response-header.X-V] Malformed header definition: 'content' must contain exactly one media type.");

        OpenApiFakeResponse::for('response-header-definitions', 'GET', '/content/empty');
    }

    #[Test]
    public function required_header_that_cannot_be_generated_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[response-header.X-Token] required header cannot be generated from its schema; add an `example`');

        OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/patterned-header');
    }

    #[Test]
    public function empty_content_map_fakes_a_response_without_a_body(): void
    {
        $fake = OpenApiFakeResponse::for('consumer-fake', 'DELETE', '/v1/empty-content');

        $this->assertSame(204, $fake->status());
        $this->assertNull($fake->body());
        $this->assertSame('', $fake->content());
        $this->assertNull($fake->contentType());
        $this->assertResponseIsValid('DELETE', '/v1/empty-content', $fake);
    }

    #[Test]
    public function faking_records_no_coverage(): void
    {
        OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/pets/7');
        OpenApiFakeResponse::for('consumer-fake', 'POST', '/v1/pets');
        OpenApiFakeResponse::for('consumer-fake', 'GET', '/v1/anything');

        $this->assertArrayNotHasKey('consumer-fake', OpenApiCoverageTracker::current()->getCoveredOn());
        $this->assertSame([], SdkExerciseCoverageTracker::current()->observationsForSpecOn('consumer-fake'));
    }

    #[Test]
    public function fakes_map_values_that_satisfy_an_openapi_30_exclusive_bound(): void
    {
        foreach (['/additional-properties', '/pattern-properties'] as $path) {
            $body = OpenApiFakeResponse::for('fuzz-map-values', 'GET', $path)->body();
            if ($path === '/additional-properties') {
                $this->assertNotSame([], (array) $body, $path);
            }

            foreach ((array) $body as $value) {
                $this->assertIsInt($value, $path);
                $this->assertGreaterThan(5, $value, $path);
            }
        }
    }

    #[Test]
    public function fakes_objects_filled_with_names_their_name_keywords_accept(): void
    {
        $expected = [
            '/property-names-pattern' => ['x'],
            '/pattern-properties-closed' => ['x'],
            '/property-names-max-length' => ['p0', 'p1'],
            '/property-names-enum' => ['a'],
        ];
        foreach (['fuzz-fill-names-3.0', 'fuzz-fill-names-3.1'] as $spec) {
            foreach ($expected as $path => $names) {
                $body = OpenApiFakeResponse::for($spec, 'GET', $path)->body();
                $this->assertIsArray($body, "{$spec} {$path}");
                $this->assertSame($names, array_keys($body), "{$spec} {$path}");
            }
        }
    }

    #[Test]
    public function refuses_to_fake_an_object_no_fill_name_can_satisfy(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Object schema at '#' cannot be generated: minProperties is 1");

        OpenApiFakeResponse::for('fuzz-fill-names-3.1', 'GET', '/unevaluated-properties');
    }

    #[Test]
    #[DataProvider('provideFakes_a_discriminated_one_of_whose_branches_do_not_pin_the_propertyCases')]
    public function fakes_a_discriminated_one_of_whose_branches_do_not_pin_the_property(string $spec, string $path): void
    {
        $fake = OpenApiFakeResponse::for($spec, 'GET', $path, 200);

        $result = (new OpenApiResponseValidator(StrictRequiredTracker::current()))->validate(
            $spec,
            'GET',
            $path,
            $fake->status(),
            DecodedBody::decodeJson($fake->content()),
            $fake->contentType(),
        );

        $this->assertTrue($result->isValid(), $result->errorMessage());
    }

    #[Test]
    #[DataProvider('provideFakes_a_discriminated_one_of_below_the_root_schemaCases')]
    public function fakes_a_discriminated_one_of_below_the_root_schema(string $spec, string $path): void
    {
        $fake = OpenApiFakeResponse::for($spec, 'GET', $path, 200);

        $result = (new OpenApiResponseValidator(StrictRequiredTracker::current()))->validate(
            $spec,
            'GET',
            $path,
            $fake->status(),
            DecodedBody::decodeJson($fake->content()),
            $fake->contentType(),
        );

        $this->assertTrue($result->isValid(), $result->errorMessage());
    }

    #[Test]
    #[DataProvider('provideFakes_a_discriminated_one_of_under_unique_items_prefix_items_or_all_ofCases')]
    public function fakes_a_discriminated_one_of_under_unique_items_prefix_items_or_all_of(string $spec, string $path): void
    {
        $fake = OpenApiFakeResponse::for($spec, 'GET', $path, 200);

        $result = (new OpenApiResponseValidator(StrictRequiredTracker::current()))->validate(
            $spec,
            'GET',
            $path,
            $fake->status(),
            DecodedBody::decodeJson($fake->content()),
            $fake->contentType(),
        );

        $this->assertTrue($result->isValid(), $result->errorMessage());
    }

    private function assertResponseIsValid(string $method, string $path, OpenApiFakeResponse $fake): void
    {
        $result = (new OpenApiResponseValidator(StrictRequiredTracker::current()))->validate(
            'consumer-fake',
            $method,
            $path,
            $fake->status(),
            DecodedBody::decodeJson($fake->content()),
            $fake->contentType(),
            array_map(static fn(string $value): array => [$value], $fake->headers()),
        );

        $this->assertTrue($result->isValid(), $result->errorMessage());
        $this->assertFalse($result->isSkipped(), (string) $result->skipReason());
    }
}
