<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Psr7;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Psr7\OpenApiPsr7Validator;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_column;
use function array_map;
use function sort;

final class OpenApiAssertionsTargetTest extends TestCase
{
    use OpenApiAssertions;

    private const HEADERS = ['Content-Type' => 'application/json', 'X-Signature' => 'sha256=abc', 'X-Api-Key' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        ViolationBaselineCollector::resetCurrent();
        ViolationBaselineEnforcer::resetCurrent();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function a_webhook_request_is_validated_against_the_target_not_the_receiver_url(): void
    {
        $this->assertOpenApiRequest(new Request('POST', 'https://receiver.test/hooks', self::HEADERS, '{"id":1,"name":"Rex"}'), target: OpenApiPathItem::webhook('newPet'));

        try {
            $this->assertOpenApiRequest(new Request('POST', 'https://receiver.test/hooks', self::HEADERS, '{"id":"one"}'), target: OpenApiPathItem::webhook('newPet'));
            $this->fail('Expected the webhook request to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('POST #/webhooks/newPet', $e->getMessage());
            // The reproduce command keeps the real URL.
            $this->assertStringContainsString('https://receiver.test/hooks', $e->getMessage());
        }
    }

    #[Test]
    public function a_response_against_a_target_needs_only_the_method(): void
    {
        $target = OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');

        $this->assertOpenApiResponse(new Response(200, ['Content-Type' => 'application/json'], '{"ack":true}'), method: 'POST', target: $target);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI PSR-7 response validation failed for POST ' . $target->address());

        $this->assertOpenApiResponse(new Response(200, ['Content-Type' => 'application/json'], '{"ack":"yes"}'), method: 'POST', target: $target);
    }

    #[Test]
    public function a_response_against_a_target_without_request_or_method_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('assertOpenApiResponse() needs the request, or method:, to validate against a target.');

        $this->assertOpenApiResponse(new Response(200), target: OpenApiPathItem::webhook('newPet'));
    }

    #[Test]
    public function a_response_with_a_request_and_a_target_uses_the_target(): void
    {
        $request = new Request('POST', 'https://receiver.test/anything');
        $response = new Response(200, ['Content-Type' => 'application/json', 'X-Ack' => '1'], '{"received":true}');

        $this->assertOpenApiResponse($response, $request, target: OpenApiPathItem::webhook('newPet'));
    }

    #[Test]
    public function path_is_still_ignored_when_a_request_is_given(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No matching path found');

        $this->assertOpenApiResponse(new Response(200), new Request('POST', 'https://receiver.test/unknown'), path: '/subscribe');
    }

    #[Test]
    public function an_exchange_validates_both_sides_against_the_target(): void
    {
        $request = new Request('POST', 'https://receiver.test/hooks', self::HEADERS, '{"id":1,"name":"Rex"}');

        $this->assertOpenApiExchange($request, new Response(200, ['Content-Type' => 'application/json', 'X-Ack' => '1'], '{"received":true}'), OpenApiPathItem::webhook('newPet'));
        $this->assertSame(EndpointCoverageState::AllCovered, array_column(OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-callbacks-3.1')['endpoints'], null, 'endpoint')['POST #/webhooks/newPet']['state']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('POST #/webhooks/newPet');

        $this->assertOpenApiExchange($request, new Response(200, ['Content-Type' => 'application/json'], '{"received":true}'), OpenApiPathItem::webhook('newPet'));
    }

    #[Test]
    public function the_validator_exposes_the_target_on_every_method(): void
    {
        $validator = new OpenApiPsr7Validator('webhooks-callbacks-3.1');
        $target = OpenApiPathItem::webhook('newPet');
        $request = new Request('POST', 'https://receiver.test/hooks', self::HEADERS, '{"id":1,"name":"Rex"}');
        $response = new Response(200, ['Content-Type' => 'application/json', 'X-Ack' => '1'], '{"received":true}');

        $this->assertSame('#/webhooks/newPet', $validator->validateRequest($request, target: $target)->matchedPath());
        $this->assertSame('#/webhooks/newPet', $validator->validateResponse($request, $response, $target)->matchedPath());
        $this->assertSame('#/webhooks/newPet', $validator->validateResponseForOperation('POST', '/', $response, $target)->matchedPath());
        $this->assertTrue($validator->validateExchange($request, $response, $target)->isValid());
    }

    #[Test]
    public function two_webhooks_delivered_to_one_url_get_distinct_decode_failure_fingerprints(): void
    {
        $collector = new ViolationBaselineCollector();
        ViolationBaselineCollector::setCurrent($collector);
        $request = new Request('POST', 'https://receiver.test/hooks', self::HEADERS, '{not json');

        $this->assertOpenApiRequest($request, target: OpenApiPathItem::webhook('newPet'));
        $this->assertOpenApiRequest($request, target: OpenApiPathItem::webhook('default'));
        ViolationBaselineCollector::resetCurrent();

        $paths = array_map(static fn($entry): string => $entry->path, $collector->baseline()->sorted());
        sort($paths);
        $this->assertContains('#/webhooks/default', $paths);
        $this->assertContains('#/webhooks/newPet', $paths);

        // Enforcing: a baseline holding only newPet's failure does not hide default's.
        $only = new ViolationBaselineCollector();
        ViolationBaselineCollector::setCurrent($only);
        $this->assertOpenApiRequest($request, target: OpenApiPathItem::webhook('newPet'));
        ViolationBaselineCollector::resetCurrent();
        ViolationBaselineEnforcer::setCurrent(new ViolationBaselineEnforcer($only->baseline()));

        $this->assertOpenApiRequest($request, target: OpenApiPathItem::webhook('newPet'));
        $this->expectException(AssertionFailedError::class);
        $this->assertOpenApiRequest($request, target: OpenApiPathItem::webhook('default'));
    }

    protected function openApiSpec(): string
    {
        return 'webhooks-callbacks-3.1';
    }
}
