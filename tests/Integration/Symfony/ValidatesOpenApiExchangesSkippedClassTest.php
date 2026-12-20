<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Symfony\OpenApiAssertions;
use Studio\Gesso\Symfony\ValidatesOpenApiExchanges;
use Studio\Gesso\Tests\Integration\Symfony\Fixture\ExchangeKernel;
use Studio\Gesso\Tests\Integration\Symfony\Fixture\ExchangeWebTestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Also pins that a class may use both traits, as one migrating from
 * explicit assertions would.
 */
#[OpenApiSpec('petstore-3.0')]
#[SkipOpenApi(reason: 'exercises the class-level opt-out')]
final class ValidatesOpenApiExchangesSkippedClassTest extends ExchangeWebTestCase
{
    use OpenApiAssertions;
    use ValidatesOpenApiExchanges;

    #[Test]
    public function skip_open_api_on_the_class_opts_out_but_explicit_assertions_still_run(): void
    {
        ExchangeKernel::$respond = static fn(): Response => new JsonResponse(['wrong_key' => 'value']);
        $client = static::createClient();

        $client->request('GET', '/v1/pets');
        $this->assertResponseIsSuccessful();

        $this->expectException(AssertionFailedError::class);
        $this->assertOpenApiExchange($client);
    }
}
