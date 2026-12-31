<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony;

use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Symfony\ValidatesOpenApiExchanges;
use Studio\Gesso\Tests\Helpers\AnswersContractProbes;
use Studio\Gesso\Tests\Integration\Symfony\Fixture\ExchangeKernel;
use Studio\Gesso\Tests\Integration\Symfony\Fixture\ExchangeWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OpenApiSpec('contract-probes')]
final class ContractProbesAutoValidationTest extends ExchangeWebTestCase
{
    use AnswersContractProbes;
    use ValidatesOpenApiExchanges;
    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetAnswers();
        ExchangeKernel::$respond = static fn(Request $request): Response => self::answer($request);
    }

    /** @param array<string, string> $server */
    protected function sendProbe(string $method, string $uri, array $server): int
    {
        $this->client ??= static::createClient();
        $this->client->request($method, $uri, server: $server);

        return $this->client->getResponse()->getStatusCode();
    }
}
