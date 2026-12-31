<?php

declare(strict_types=1);

namespace Studio\Gesso\Symfony;

use LogicException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PostCondition;
use Studio\Gesso\Internal\DummyCredentials;
use Studio\Gesso\Internal\RejectionProbe;
use Studio\Gesso\Internal\Symfony\ExchangeListener;
use Studio\Gesso\PHPUnit\CleanTraceAssert;
use Studio\Gesso\SkipOpenApiResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates every request a Symfony test makes through the kernel — a
 * `KernelBrowser`, API Platform's test client, or `$kernel->handle()` with
 * a `terminate()` — without a per-test assertion.
 *
 * Needs {@see GessoBundle} in the test kernel. `symfony.auto_assert` and
 * `symfony.auto_validate_request` in `gesso.php` switch a side off, and
 * `symfony.auto_inject_dummy_credentials` stands in for the credentials that a
 * `loginUser()` test does not send. A violation fails
 * the test at the `$client->request(...)` line. `#[SkipOpenApi]` on the method
 * or class, or `withoutValidation()` before a request, opts out; the explicit
 * {@see OpenApiAssertions} methods always run.
 *
 * ```php
 * #[OpenApiSpec('api')]
 * final class PetsTest extends WebTestCase
 * {
 *     use ValidatesOpenApiExchanges;
 *
 *     public function test_list_pets(): void
 *     {
 *         static::createClient()->request('GET', '/api/v1/pets');
 *     }
 * }
 * ```
 *
 * @phpstan-require-extends KernelTestCase
 */
trait ValidatesOpenApiExchanges
{
    use OpenApiAssertions;
    use SkipOpenApiResolver;
    private bool $skipNextRequestValidation = false;
    private bool $skipNextResponseValidation = false;
    private bool $skipThisRequestValidation = false;
    private bool $skipThisResponseValidation = false;

    /** Skips request and response validation for the next request only. */
    public function withoutValidation(): static
    {
        $this->skipNextRequestValidation = true;
        $this->skipNextResponseValidation = true;

        return $this;
    }

    /** Skips request validation for the next request only. */
    public function withoutRequestValidation(): static
    {
        $this->skipNextRequestValidation = true;

        return $this;
    }

    /** Skips response validation for the next request only. */
    public function withoutResponseValidation(): static
    {
        $this->skipNextResponseValidation = true;

        return $this;
    }

    #[Before]
    protected function startValidatingOpenApiExchanges(): void
    {
        ExchangeListener::listen($this->beginOpenApiExchange(...), $this->validateOpenApiExchange(...));
    }

    /**
     * A post-condition, not an after hook: PHPUnit skips the remaining after
     * hooks (KernelTestCase::tearDown() among them) once one throws.
     */
    #[PostCondition]
    protected function assertOpenApiExchangesWereValidated(): void
    {
        // static::$kernel, not static::$booted: ensureKernelShutdown() in the
        // test clears only the latter, and the kernel still ran requests.
        $kernel = static::$kernel;
        if ($kernel === null) {
            return;
        }

        foreach ($kernel->getBundles() as $bundle) {
            if ($bundle instanceof GessoBundle) {
                // No boot(): on a kernel that handled a request it runs
                // services_resetter ahead of the user's tearDown(). A stopped
                // kernel has no container, and the NOTE waits for a test
                // that leaves it running.
                try {
                    $dispatcher = $kernel->getContainer()->get('event_dispatcher');
                } catch (LogicException) {
                    return;
                }
                if ($dispatcher instanceof EventDispatcherInterface) {
                    ExchangeListener::noteWhenNotListening($dispatcher);
                }

                return;
            }
        }

        CleanTraceAssert::fail(
            'GessoBundle is not registered in the test kernel, so ValidatesOpenApiExchanges validates no request. '
            . 'Add Studio\Gesso\Symfony\GessoBundle::class => [\'test\' => true] to config/bundles.php.',
        );
    }

    /**
     * Ahead of tearDown(): once an after hook throws, PHPUnit runs no more of
     * them, and the closure would validate the next test's requests.
     */
    #[After(1000)]
    protected function stopValidatingOpenApiExchanges(): void
    {
        ExchangeListener::listen(null, null);
    }

    /**
     * Hands the pending opt-outs to the main request that just started, so
     * one that never reaches terminate() still spends them.
     */
    private function beginOpenApiExchange(): void
    {
        $this->skipThisRequestValidation = $this->skipNextRequestValidation;
        $this->skipThisResponseValidation = $this->skipNextResponseValidation;
        $this->skipNextRequestValidation = false;
        $this->skipNextResponseValidation = false;
    }

    private function validateOpenApiExchange(Request $request, Response $response, bool $validateRequest, bool $assertResponse, bool|string $dummyCredentials): void
    {
        $skipRequest = $this->skipThisRequestValidation;
        $skipResponse = $this->skipThisResponseValidation;
        $this->skipThisRequestValidation = false;
        $this->skipThisResponseValidation = false;

        if ($this->findSkipOpenApiAttribute() !== null) {
            return;
        }
        // Request first with the response status, so a documented 4xx
        // downgrades the request failure as in assertOpenApiExchange().
        // A contract check's probe violates the request side on purpose.
        if ($validateRequest && !$skipRequest && !RejectionProbe::inFlight()) {
            $this->assertOpenApiRequest($this->withOpenApiDummyCredentials($request, $dummyCredentials), $response->getStatusCode());
        }
        if ($assertResponse && !$skipResponse && !(RejectionProbe::inFlight() && RejectionProbe::isUndocumented(
            $this->resolveOpenApiSpec(),
            $request->getMethod(),
            $request->getPathInfo(),
            $response->getStatusCode(),
        ))) {
            $this->assertOpenApiResponse($response, $request);
        }
    }

    /** The request itself stays as the application saw it. */
    private function withOpenApiDummyCredentials(Request $request, bool|string $mode): Request
    {
        $headers = $request->headers->all();
        $cookies = $request->cookies->all();
        $query = $request->query->all();
        $missing = DummyCredentials::missing($mode, $this->resolveOpenApiSpec(), $request->getMethod(), $request->getPathInfo(), $headers, $cookies, $query);
        if ($missing === []) {
            return $request;
        }

        DummyCredentials::fill($missing, $headers, $cookies, $query);
        $view = clone $request;
        $view->headers->replace($headers);
        $view->cookies->replace($cookies);
        $view->query->replace($query);

        return $view;
    }
}
