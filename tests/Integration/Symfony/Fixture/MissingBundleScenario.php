<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony\Fixture;

use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Symfony\ValidatesOpenApiExchanges;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Run in a child PHPUnit by ValidatesOpenApiExchangesMissingBundleTest: the
 * first two tests must fail, and the third must still get a fresh kernel.
 */
#[OpenApiSpec('petstore-3.0')]
final class MissingBundleScenario extends ExchangeWebTestCase
{
    use ValidatesOpenApiExchanges;

    #[Test]
    public function a_kernel_without_the_bundle(): void
    {
        static::createClient(['bundle' => false])->request('GET', '/v1/pets');
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function a_kernel_without_the_bundle_shut_down_by_the_test(): void
    {
        static::createClient(['bundle' => false])->request('GET', '/v1/pets');
        static::ensureKernelShutdown();
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function the_next_test_boots_normally(): void
    {
        ExchangeKernel::$respond = static fn(): Response => new JsonResponse(['data' => []]);
        static::createClient()->request('GET', '/v1/pets');
        $this->assertResponseIsSuccessful();
    }
}
