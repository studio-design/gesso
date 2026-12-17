<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Symfony;

use const JSON_THROW_ON_ERROR;

use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Symfony\OpenApiHttpFake;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use Symfony\Component\HttpClient\MockHttpClient;

use function array_column;
use function explode;
use function json_decode;

final class OpenApiHttpFakeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function mock_client_answers_from_the_spec(): void
    {
        $response = (new MockHttpClient(OpenApiHttpFake::respond('consumer-fake')))
            ->request('GET', 'https://pets.example/v1/pets/7');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(7, $response->toArray()['id']);
        $this->assertSame(['req-1'], $response->getHeaders()['x-request-id']);
        $this->assertArrayHasKey('GET /v1/pets/{id}', OpenApiCoverageTracker::current()->getCoveredOn()['consumer-fake'] ?? []);
    }

    #[Test]
    public function json_option_body_is_validated(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('consumer-fake'));

        $response = $client->request('POST', 'https://pets.example/v1/pets?idempotency=k', ['json' => ['name' => 'Fido']]);
        $this->assertSame(201, $response->getStatusCode());
        $result = (new OpenApiResponseValidator(StrictRequiredTracker::current()))->validate(
            'consumer-fake',
            'POST',
            '/v1/pets',
            201,
            DecodedBody::fromLegacy($response->toArray()),
            $response->getHeaders()['content-type'][0],
        );
        $this->assertTrue($result->isValid(), $result->errorMessage());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI fake rejected outgoing request POST /v1/pets (spec: consumer-fake)');
        $client->request('POST', 'https://pets.example/v1/pets?idempotency=k', ['json' => ['nme' => 'x']]);
    }

    #[Test]
    public function cookie_header_is_validated(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('cookie-parameter-styles'));

        $response = $client->request('GET', 'https://pets.example/cookie/cookie/explode/object', ['headers' => ['Cookie' => 'R=100; G=200; B=150']]);
        $this->assertSame(200, $response->getStatusCode());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO108]');
        $client->request('GET', 'https://pets.example/cookie/cookie/explode/object', ['headers' => ['Cookie' => 'R=100; G=200; B=x']]);
    }

    #[Test]
    public function missing_required_query_fails(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('consumer-fake'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('idempotency');
        $client->request('POST', 'https://pets.example/v1/pets', ['json' => ['name' => 'Fido']]);
    }

    #[Test]
    public function status_override_applies(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('consumer-fake', ['POST /v1/pets' => 422]));

        $response = $client->request('POST', 'https://pets.example/v1/pets?idempotency=k', ['json' => ['name' => 'Fido']]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['application/problem+json'], $response->getHeaders(false)['content-type']);
    }

    #[Test]
    public function urlencoded_body_is_validated_as_fields(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('consumer-fake'));

        $this->assertSame(204, $client->request('POST', 'https://pets.example/v1/pets/7/notes', ['body' => ['text' => 'hi']])->getStatusCode());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('text');
        $client->request('POST', 'https://pets.example/v1/pets/7/notes', ['body' => ['other' => 'hi']]);
    }

    #[Test]
    public function repeated_query_keys_are_kept_as_a_list(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('consumer-fake'));

        $this->assertSame(200, $client->request('GET', 'https://pets.example/v1/search?tags=a&tags=b')->getStatusCode());

        $this->expectException(AssertionFailedError::class);
        $client->request('GET', 'https://pets.example/v1/search?tags=a');
    }

    #[Test]
    public function unparseable_json_body_uses_the_json_failure_output(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('consumer-fake'));
        ValidationOutput::use(ValidationOutputFormat::Json);

        try {
            $client->request('POST', 'https://pets.example/v1/pets?idempotency=k', [
                'body' => '{"name":',
                'headers' => ['Content-Type' => 'application/json'],
            ]);
            $this->fail('An unparseable JSON body should be rejected.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('OpenAPI fake rejected outgoing request POST /v1/pets', $e->getMessage());
            $this->assertStringContainsString('"reproduce_command"', $e->getMessage());
            [, $document] = explode("\n", $e->getMessage(), 2);
            $decoded = json_decode($document, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertSame('consumer-fake', $decoded['spec']);
            $this->assertSame('POST', $decoded['matched']['method']);
        } finally {
            ValidationOutput::reset();
        }
    }

    #[Test]
    public function unparseable_json_body_reports_the_body_parse_code(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('consumer-fake'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO116]');
        $client->request('POST', 'https://pets.example/v1/pets?idempotency=k', [
            'body' => '{"name":',
            'headers' => ['Content-Type' => 'application/json'],
        ]);
    }

    #[Test]
    public function no_content_response_has_empty_body(): void
    {
        $response = (new MockHttpClient(OpenApiHttpFake::respond('consumer-fake')))
            ->request('DELETE', 'https://pets.example/v1/pets/7');

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    #[Test]
    public function a_target_validates_outgoing_deliveries_and_answers_from_the_webhook(): void
    {
        $target = OpenApiPathItem::webhook('newPet');
        $client = new MockHttpClient(OpenApiHttpFake::respond('webhooks-callbacks-3.1', target: $target));
        $headers = ['X-Signature' => 'sha256=abc', 'X-Api-Key' => 'k'];

        $response = $client->request('POST', 'https://subscriber.example/hooks', ['json' => ['id' => 1, 'name' => 'Rex'], 'headers' => $headers]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['received' => true], $response->toArray());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI fake rejected outgoing request POST /hooks (spec: webhooks-callbacks-3.1)');
        $client->request('POST', 'https://subscriber.example/hooks', ['json' => ['id' => 'one'], 'headers' => $headers]);
    }

    #[Test]
    public function a_faked_callback_delivery_reaches_the_request_without_covering_a_response(): void
    {
        $target = OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');
        $client = new MockHttpClient(OpenApiHttpFake::respond('webhooks-callbacks-3.1', target: $target));

        $this->assertSame(200, $client->request('POST', 'https://subscriber.example/cb/data', ['json' => ['value' => 1.5]])->getStatusCode());

        $row = array_column(OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-callbacks-3.1')['endpoints'], null, 'endpoint')['POST #/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1data'];
        $this->assertTrue($row['requestReached']);
        $this->assertSame(0, $row['responses'][0]['hits']);
    }

    #[Test]
    public function a_target_status_override_is_keyed_by_the_address(): void
    {
        $target = OpenApiPathItem::webhook('newPet');
        $client = new MockHttpClient(OpenApiHttpFake::respond('webhooks-callbacks-3.1', ['POST #/webhooks/newPet' => 500], $target));

        $response = $client->request('POST', 'https://subscriber.example/hooks', ['json' => ['id' => 1, 'name' => 'Rex'], 'headers' => ['X-Signature' => 'sha256=abc', 'X-Api-Key' => 'k']]);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertArrayHasKey('error', $response->toArray(false));
    }

    #[Test]
    public function a_target_without_responses_cannot_be_faked(): void
    {
        $client = new MockHttpClient(OpenApiHttpFake::respond('webhooks-callbacks-3.1', target: OpenApiPathItem::webhook('petDeleted')));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No 2xx response is declared for POST #/webhooks/petDeleted');
        $client->request('POST', 'https://subscriber.example/hooks', ['json' => ['id' => 1]]);
    }
}
