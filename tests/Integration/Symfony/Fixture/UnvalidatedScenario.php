<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony\Fixture;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** A test without the trait: an off-schema exchange must pass. */
final class UnvalidatedScenario extends ExchangeWebTestCase
{
    #[Test]
    public function an_off_schema_exchange_without_the_trait(): void
    {
        ExchangeKernel::$respond = static fn(): Response => new JsonResponse(['wrong_key' => 'value']);
        static::createClient()->request('GET', '/v1/pets');
        $this->assertResponseIsSuccessful();
    }
}
