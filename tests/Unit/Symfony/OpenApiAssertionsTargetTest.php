<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Symfony;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Symfony\OpenApiAssertions;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelBrowser;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function array_column;
use function array_map;

#[OpenApiSpec('webhooks-callbacks-3.1')]
final class OpenApiAssertionsTargetTest extends TestCase
{
    use OpenApiAssertions;

    private const SERVER = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => 'sha256=abc', 'HTTP_X_API_KEY' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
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
    public function a_webhook_request_is_validated_against_the_target(): void
    {
        $this->assertOpenApiRequest($this->delivery('{"id":1,"name":"Rex"}'), target: OpenApiPathItem::webhook('newPet'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed for POST #/webhooks/newPet');

        $this->assertOpenApiRequest($this->delivery('{"id":"one"}'), target: OpenApiPathItem::webhook('newPet'));
    }

    #[Test]
    public function a_request_only_webhook_validates_its_request(): void
    {
        $this->assertOpenApiRequest($this->delivery('{"id":3}'), target: OpenApiPathItem::webhook('petDeleted'));
    }

    #[Test]
    public function a_response_against_a_target_needs_only_the_method(): void
    {
        $target = OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');

        $this->assertOpenApiResponse(new JsonResponse(['ack' => true]), method: 'POST', target: $target);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed for POST ' . $target->address());

        $this->assertOpenApiResponse(new JsonResponse(['ack' => 'yes']), method: 'POST', target: $target);
    }

    #[Test]
    public function path_is_still_ignored_when_a_request_is_given(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No matching path found');

        $this->assertOpenApiResponse(new Response('', 201), Request::create('/unknown', 'POST'), path: '/subscribe');
    }

    #[Test]
    public function an_exchange_validates_both_sides_against_the_target(): void
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new JsonResponse(['received' => true], 200, ['X-Ack' => '1']);
            }
        };
        $client = new HttpKernelBrowser($kernel);
        $client->request('POST', '/hooks', server: self::SERVER, content: '{"id":1,"name":"Rex"}');

        $this->assertOpenApiExchange($client, target: OpenApiPathItem::webhook('newPet'));
        $this->assertSame(EndpointCoverageState::AllCovered, array_column(OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-callbacks-3.1')['endpoints'], null, 'endpoint')['POST #/webhooks/newPet']['state']);

        $client->request('POST', '/hooks', server: self::SERVER, content: '{"id":1}');
        $this->expectException(AssertionFailedError::class);
        $this->assertOpenApiExchange($client, target: OpenApiPathItem::webhook('newPet'));
    }

    #[Test]
    public function two_webhooks_delivered_to_one_url_get_distinct_decode_failure_fingerprints(): void
    {
        $collector = new ViolationBaselineCollector();
        ViolationBaselineCollector::setCurrent($collector);

        $this->assertOpenApiRequest($this->delivery('{not json'), target: OpenApiPathItem::webhook('newPet'));
        $this->assertOpenApiRequest($this->delivery('{not json'), target: OpenApiPathItem::webhook('default'));
        ViolationBaselineCollector::resetCurrent();

        $paths = array_map(static fn($entry): string => $entry->path, $collector->baseline()->sorted());
        $this->assertContains('#/webhooks/newPet', $paths);
        $this->assertContains('#/webhooks/default', $paths);

        $only = new ViolationBaselineCollector();
        ViolationBaselineCollector::setCurrent($only);
        $this->assertOpenApiRequest($this->delivery('{not json'), target: OpenApiPathItem::webhook('newPet'));
        ViolationBaselineCollector::resetCurrent();
        ViolationBaselineEnforcer::setCurrent(new ViolationBaselineEnforcer($only->baseline()));

        $this->assertOpenApiRequest($this->delivery('{not json'), target: OpenApiPathItem::webhook('newPet'));
        $this->expectException(AssertionFailedError::class);
        $this->assertOpenApiRequest($this->delivery('{not json'), target: OpenApiPathItem::webhook('default'));
    }

    private function delivery(string $body): Request
    {
        return Request::create('/hooks', 'POST', server: self::SERVER, content: $body);
    }
}
