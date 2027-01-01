<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Internal\Symfony\ExchangeListener;
use Studio\Gesso\Symfony\ValidatesOpenApiExchanges;
use Studio\Gesso\Tests\Integration\Symfony\Fixture\ExchangeKernel;
use Studio\Gesso\Tests\Integration\Symfony\Fixture\ExchangeWebTestCase;
use Studio\Gesso\Tests\Integration\Symfony\Fixture\ResettableProbe;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelEvents;

use function fopen;
use function is_array;
use function rewind;
use function sprintf;
use function stream_get_contents;
use function substr_count;

#[OpenApiSpec('petstore-3.0')]
final class ValidatesOpenApiExchangesTest extends ExchangeWebTestCase
{
    use ValidatesOpenApiExchanges;

    #[Test]
    public function an_off_schema_response_fails_at_the_request_line_instead_of_becoming_a_500(): void
    {
        $client = $this->clientAnswering(self::invalidPets());
        $client->catchExceptions(true);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed for GET /v1/pets');

        $client->request('GET', '/v1/pets');
    }

    #[Test]
    #[OpenApiSpec('request-validation-skip')]
    public function an_invalid_request_answered_with_a_2xx_fails(): void
    {
        $client = $this->clientAnswering(static fn(): Response => new JsonResponse(new stdClass()));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed for POST /exact-422');

        $client->jsonRequest('POST', '/exact-422', ['tag' => 'no name']);
    }

    #[Test]
    #[OpenApiSpec('request-validation-skip')]
    public function an_invalid_request_answered_with_a_documented_422_passes(): void
    {
        $client = $this->clientAnswering(static fn(): Response => new JsonResponse(new stdClass(), 422));

        $client->jsonRequest('POST', '/exact-422', ['tag' => 'no name']);

        $this->assertResponseStatusCodeSame(422);
    }

    #[Test]
    public function a_skip_is_spent_by_a_request_that_threw_before_terminate(): void
    {
        $thrown = false;
        $client = $this->clientAnswering(static function () use (&$thrown): Response {
            if (!$thrown) {
                $thrown = true;

                throw new RuntimeException('controller failed');
            }

            return new JsonResponse(['wrong_key' => 'value']);
        });
        $client->catchExceptions(false);

        $this->withoutValidation();

        try {
            $client->request('GET', '/v1/pets');
        } catch (RuntimeException) {
        }

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed for GET /v1/pets');
        $client->request('GET', '/v1/pets');
    }

    #[Test]
    public function the_bundle_check_does_not_reset_services_before_tear_down(): void
    {
        $this->clientAnswering(self::validPets())->request('GET', '/v1/pets');
        $probe = static::getContainer()->get(ResettableProbe::class);
        $this->assertInstanceOf(ResettableProbe::class, $probe);
        $probe->value = 5;

        $this->assertOpenApiExchangesWereValidated();

        $this->assertSame(5, $probe->value);
    }

    #[Test]
    public function without_validation_skips_only_the_next_request(): void
    {
        $client = $this->clientAnswering(self::invalidPets());

        $this->withoutValidation();
        $client->request('GET', '/v1/pets');

        $this->expectException(AssertionFailedError::class);
        $client->request('GET', '/v1/pets');
    }

    #[Test]
    public function a_non_boolean_switch_fails_the_kernel_boot(): void
    {
        $this->expectException(InvalidGessoConfigurationException::class);
        $this->expectExceptionMessageMatches('/^\[GSO901\] .*symfony\.auto_assert/');

        static::createClient(['project' => 'invalid']);
    }

    #[Test]
    public function a_valid_exchange_records_one_coverage_observation(): void
    {
        $this->clientAnswering(self::validPets())->request('GET', '/v1/pets');

        $this->assertSame(['petstore-3.0' => ['GET /v1/pets' => true]], OpenApiCoverageTracker::current()->getCoveredOn());
        $this->assertSame(['GET /v1/pets 200 application/json x1'], self::observedResponses());
    }

    #[Test]
    public function the_trait_alone_validates_the_response(): void
    {
        $client = $this->clientAnswering(self::invalidPets(), ['project' => 'defaults']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed for GET /v1/pets');
        $client->request('GET', '/v1/pets');
    }

    #[Test]
    public function the_trait_alone_validates_the_request(): void
    {
        $client = $this->clientAnswering(self::validPets(), ['project' => 'defaults']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed for GET /v1/pets/search');
        $client->request('GET', '/v1/pets/search');
    }

    /** `loginUser()` authenticates through the session, so no credential is on the wire. */
    #[Test]
    #[TestWith(['/v1/secure/bearer'])]
    #[TestWith(['/v1/secure/apikey-header'])]
    #[TestWith(['/v1/secure/apikey-query'])]
    #[TestWith(['/v1/secure/apikey-cookie'])]
    public function credentials_a_test_does_not_send_are_filled_in(string $path): void
    {
        $answer = static fn(): Response => new Response('', 204);
        $client = $this->clientAnswering($answer, ['project' => 'defaults']);
        $this->withoutResponseValidation();
        $client->request('GET', $path);
        $this->assertResponseStatusCodeSame(204);
        $this->assertFalse($client->getRequest()->headers->has('authorization'));

        $client = $this->clientAnswering($answer, ['project' => 'no-credentials']);
        $this->withoutResponseValidation();
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO107]');
        $client->request('GET', $path);
    }

    /** Symfony's HeaderBag cannot hold the name, so the values must not pass through one. */
    #[Test]
    #[OpenApiSpec('security-underscore-header')]
    public function an_api_key_header_with_an_underscore_is_filled_in(): void
    {
        $this->clientAnswering(static fn(): Response => new Response('', 204), ['project' => 'defaults'])->request('GET', '/keyed');

        $this->assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function an_explicit_assertion_gets_no_credentials(): void
    {
        $client = $this->clientAnswering(static fn(): Response => new Response('', 204), ['project' => 'defaults']);
        $this->withoutResponseValidation();
        $client->request('GET', '/v1/secure/bearer');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO107]');
        $this->assertOpenApiRequest($client->getRequest());
    }

    #[Test]
    public function auto_assert_alone_leaves_the_request_unchecked(): void
    {
        $client = $this->clientAnswering(static fn(): Response => new JsonResponse(['data' => []]), ['project' => 'response']);

        $client->request('GET', '/v1/pets/search');
        $this->assertResponseIsSuccessful();

        $client = $this->clientAnswering(self::invalidPets(), ['project' => 'response']);
        $this->expectException(AssertionFailedError::class);
        $client->request('GET', '/v1/pets');
    }

    #[Test]
    public function auto_validate_request_alone_leaves_the_response_unchecked(): void
    {
        $client = $this->clientAnswering(self::invalidPets(), ['project' => 'request']);

        $client->request('GET', '/v1/pets');
        $this->assertResponseIsSuccessful();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed for GET /v1/pets/search');
        $client->request('GET', '/v1/pets/search');
    }

    #[Test]
    public function both_switches_off_registers_no_listener_and_notes_it_once(): void
    {
        $stderr = fopen('php://memory', 'w+');
        Diagnostics::overrideStderrForTesting($stderr);
        $client = $this->clientAnswering(self::invalidPets(), ['project' => 'off']);

        $client->request('GET', '/v1/pets');

        $this->assertResponseIsSuccessful();
        $this->assertFalse(self::listensOnTerminate(self::dispatcher()));
        $this->assertOpenApiExchangesWereValidated();
        $this->assertOpenApiExchangesWereValidated();
        rewind($stderr);
        $this->assertSame(1, substr_count((string) stream_get_contents($stderr), '[Gesso] NOTE: ValidatesOpenApiExchanges is in use but'));
    }

    #[Test]
    public function a_sub_request_is_not_validated(): void
    {
        $client = $this->clientAnswering(static function (Request $request, Kernel $kernel): Response {
            if ($request->getPathInfo() === '/v1/pets/search') {
                return new JsonResponse(['wrong' => 1]);
            }
            $kernel->handle(Request::create('/v1/pets/search'), HttpKernelInterface::SUB_REQUEST);

            return new JsonResponse(['data' => []]);
        });

        $client->request('GET', '/v1/pets');

        $this->assertResponseIsSuccessful();
    }

    #[Test]
    #[SkipOpenApi(reason: 'exercises the method-level opt-out')]
    public function skip_open_api_on_the_method_opts_out(): void
    {
        $this->clientAnswering(self::invalidPets())->request('GET', '/v1/pets/search');

        $this->assertResponseIsSuccessful();
    }

    #[Test]
    #[OpenApiSpec('request-validation-skip')]
    public function without_request_validation_drops_only_the_request_side(): void
    {
        $client = $this->clientAnswering(static fn(): Response => new JsonResponse(new stdClass()));

        $this->withoutRequestValidation();
        $client->jsonRequest('POST', '/exact-422', ['tag' => 'no name']);
        $this->assertResponseIsSuccessful();

        $client = $this->clientAnswering(static fn(): Response => new JsonResponse('not an object'));
        $this->withoutRequestValidation();
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed for POST /exact-422');
        $client->jsonRequest('POST', '/exact-422', ['tag' => 'no name']);
    }

    #[Test]
    public function without_response_validation_drops_only_the_response_side(): void
    {
        $client = $this->clientAnswering(self::invalidPets());

        $this->withoutResponseValidation();
        $client->request('GET', '/v1/pets');
        $this->assertResponseIsSuccessful();

        $this->withoutResponseValidation();
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed for GET /v1/pets/search');
        $client->request('GET', '/v1/pets/search');
    }

    #[Test]
    public function a_test_that_boots_no_kernel_passes(): void
    {
        $this->stopValidatingOpenApiExchanges();
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function nothing_is_validated_after_the_stop_hook(): void
    {
        $client = $this->clientAnswering(self::invalidPets());

        $this->stopValidatingOpenApiExchanges();
        $client->request('GET', '/v1/pets');

        $this->assertResponseIsSuccessful();
    }

    #[Test]
    public function a_streamed_response_fails_with_the_buffered_response_message(): void
    {
        $client = $this->clientAnswering(static fn(): Response => new StreamedResponse(static function (): void {}, 200, ['Content-Type' => 'application/json']));

        $this->withoutResponseValidation();
        $client->request('GET', '/v1/pets');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('requires buffered responses');
        $client->request('GET', '/v1/pets');
    }

    #[Test]
    public function the_listener_runs_after_the_profiler(): void
    {
        $this->clientAnswering(self::validPets());
        $dispatcher = self::dispatcher();

        foreach ($dispatcher->getListeners(KernelEvents::TERMINATE) as $listener) {
            if (is_array($listener) && $listener[0] instanceof ExchangeListener) {
                $this->assertSame(-2048, $dispatcher->getListenerPriority(KernelEvents::TERMINATE, $listener));

                return;
            }
        }
        $this->fail('ExchangeListener is not listening on kernel.terminate.');
    }

    /** @return callable(): Response */
    private static function validPets(): callable
    {
        return static fn(): Response => new JsonResponse(['data' => [['id' => 1, 'name' => 'Fido']]]);
    }

    /** @return callable(): Response */
    private static function invalidPets(): callable
    {
        return static fn(): Response => new JsonResponse(['wrong_key' => 'value']);
    }

    private static function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    private static function listensOnTerminate(EventDispatcherInterface $dispatcher): bool
    {
        foreach ($dispatcher->getListeners(KernelEvents::TERMINATE) as $listener) {
            if (is_array($listener) && $listener[0] instanceof ExchangeListener) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function observedResponses(): array
    {
        $observed = [];
        foreach (OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0')['endpoints'] as $row) {
            foreach ($row['responses'] as $response) {
                if ($response['hits'] > 0) {
                    $observed[] = sprintf('%s %s %s x%d', $row['endpoint'], $response['statusKey'], $response['contentTypeKey'], $response['hits']);
                }
            }
        }

        return $observed;
    }

    /**
     * @param callable(Request, Kernel): Response $respond
     * @param array<string, mixed> $options
     */
    private function clientAnswering(callable $respond, array $options = []): KernelBrowser
    {
        ExchangeKernel::$respond = $respond(...);
        static::ensureKernelShutdown();

        return static::createClient($options);
    }
}
