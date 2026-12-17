<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Laravel\OpenApiHttpFake;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_column;
use function array_fill;
use function dirname;
use function substr_count;

/**
 * Consumer-side contract testing under a real Laravel HTTP client: the
 * fake answers `Http::get()` from the external spec, and a request the spec
 * rejects fails the test from inside the client call.
 */
#[OpenApiSpec('consumer-fake')]
class OpenApiHttpFakeIntegrationTest extends TestCase
{
    use OpenApiAssertions;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__, 2) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    /** @return iterable<string, array{Closure}> */
    public static function provideA_fake_built_before_the_application_reads_max_errors_on_its_first_requestCases(): iterable
    {
        yield 'respond() in a data provider' => [OpenApiHttpFake::respond('max-errors')];
    }

    #[Test]
    public function one_call_fakes_the_external_api(): void
    {
        Http::fake(OpenApiHttpFake::respond('consumer-fake'));

        $response = Http::get('https://pets.example/v1/pets/7');

        $this->assertSame(200, $response->status());
        $this->assertSame(7, $response->json('id'));
        $this->assertSame('req-1', $response->header('X-Request-Id'));
    }

    #[Test]
    public function status_override_selects_the_declared_error_response(): void
    {
        Http::fake(OpenApiHttpFake::respond('consumer-fake', ['GET /v1/pets/{id}' => 404]));

        $response = Http::get('https://pets.example/v1/pets/7');

        $this->assertSame(404, $response->status());
        $this->assertSame('application/problem+json', $response->header('Content-Type'));
        $this->assertSame('Pet not found', $response->json('title'));
    }

    #[Test]
    public function a_target_fakes_a_webhook_subscriber(): void
    {
        $target = OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');
        Http::fake(OpenApiHttpFake::respond('webhooks-callbacks-3.1', target: $target));

        $response = Http::post('https://subscriber.example/cb/data', ['value' => 1.5]);
        $this->assertSame(200, $response->status());
        $this->assertIsBool($response->json('ack'));
        // The sending side reaches the request only; the faked answer
        // covers no response row.
        $row = array_column(OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-callbacks-3.1')['endpoints'], null, 'endpoint')['POST #/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1data'];
        $this->assertTrue($row['requestReached']);
        $this->assertSame(0, $row['responses'][0]['hits']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI fake rejected outgoing request POST /cb/data (spec: webhooks-callbacks-3.1)');
        Http::post('https://subscriber.example/cb/data', ['value' => 'x']);
    }

    #[Test]
    public function invalid_outgoing_request_fails_the_test(): void
    {
        Http::fake(OpenApiHttpFake::respond('consumer-fake'));

        try {
            Http::post('https://pets.example/v1/pets', ['nme' => 'x']);
            $this->fail('The fake should reject a request the spec does not accept.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('POST /v1/pets', $e->getMessage());
            $this->assertStringContainsString('Reproduce: curl', $e->getMessage());
        }
    }

    #[Test]
    public function the_fake_lists_as_many_issues_as_validation_max_errors_allows(): void
    {
        // Issue #883: the fake built its validator without the setting, so a
        // `config()->set()` (or the cached config) never capped its issues.
        $this->assertSame(20, $this->rejectedIssueCount('default.example'));

        config()->set('gesso.validation.max_errors', 5);
        $this->assertSame(5, $this->rejectedIssueCount('capped.example'));
    }

    #[Test]
    #[DataProvider('provideA_fake_built_before_the_application_reads_max_errors_on_its_first_requestCases')]
    public function a_fake_built_before_the_application_reads_max_errors_on_its_first_request(Closure $fake): void
    {
        config()->set('gesso.validation.max_errors', 5);
        Http::fake($fake);

        try {
            Http::post('https://numbers.example/numbers', array_fill(0, 30, 'x'));
            $this->fail('The fake should reject a body of 30 strings.');
        } catch (AssertionFailedError $e) {
            $this->assertSame(5, substr_count($e->getMessage(), '[GSO112]'));
        }
    }

    #[Test]
    public function url_scoped_fake_composes_with_other_fakes(): void
    {
        Http::fake([
            'pets.example/*' => OpenApiHttpFake::respond('consumer-fake'),
            'other.example/*' => Http::response('x'),
        ]);

        $this->assertSame(7, Http::get('https://pets.example/v1/pets/7')->json('id'));
        $this->assertSame('x', Http::get('https://other.example/anything')->body());
    }

    #[Test]
    public function recorded_pairs_can_be_asserted_with_the_psr7_trait(): void
    {
        Http::fake(OpenApiHttpFake::respond('consumer-fake'));
        Http::get('https://pets.example/v1/pets/7');

        $this->assertRecordedExchangesMatchSpec();
    }

    #[Test]
    public function stale_hand_written_fake_fails_the_psr7_assertion(): void
    {
        Http::fake(['pets.example/*' => Http::response(['id' => 'seven'], 200)]);
        Http::get('https://pets.example/v1/pets/7');

        $this->expectException(AssertionFailedError::class);
        $this->assertRecordedExchangesMatchSpec();
    }

    #[Test]
    public function request_coverage_is_recorded_for_the_external_spec(): void
    {
        Http::fake(OpenApiHttpFake::respond('consumer-fake'));
        Http::get('https://pets.example/v1/pets/7');

        $this->assertArrayHasKey('GET /v1/pets/{id}', OpenApiCoverageTracker::current()->getCoveredOn()['consumer-fake'] ?? []);
    }

    private function assertRecordedExchangesMatchSpec(): void
    {
        $recorded = Http::recorded();
        $this->assertNotEmpty($recorded);

        /** @var array{Request, Response} $pair */
        foreach ($recorded as $pair) {
            [$request, $response] = $pair;
            $this->assertOpenApiExchange($request->toPsrRequest(), $response->toPsrResponse());
        }
    }

    /** Fakes are scoped per host: the first matching `Http::fake()` stub answers. */
    private function rejectedIssueCount(string $host): int
    {
        Http::fake([$host . '/*' => OpenApiHttpFake::respond('max-errors')]);

        try {
            Http::post('https://' . $host . '/numbers', array_fill(0, 30, 'x'));
        } catch (AssertionFailedError $e) {
            return substr_count($e->getMessage(), '[GSO112]');
        }
        $this->fail('The fake should reject a body of 30 strings.');
    }
}
