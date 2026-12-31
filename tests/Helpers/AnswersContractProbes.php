<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Helpers;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\ContractCheckPlan;
use Studio\Gesso\Contract\OpenApiContractChecks;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\QuerySyntax;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function in_array;
use function is_numeric;
use function strtoupper;
use function strtr;

/**
 * The contract checks against `contract-probes`, sent through an adapter that
 * validates every exchange. The using class serves {@see self::answer()}.
 */
trait AnswersContractProbes
{
    private const TOKEN = 'Bearer valid';

    /** @var array<string, mixed> */
    private static array $unauthenticated = ['message' => 'Unauthenticated.'];

    /** @var array<string, mixed> */
    private static array $widgets = ['data' => []];

    #[Test]
    public function probes_pass_with_automatic_validation_on(): void
    {
        $summary = $this->contractProbes([
            ContractCheck::IgnoredAuth,
            ContractCheck::MissingRequiredHeader,
            ContractCheck::UnsupportedMethod,
            ContractCheck::NegativeDataRejection,
            ContractCheck::PositiveDataAcceptance,
        ])->report();

        $this->assertSame([], $summary->failures, $summary->describeFailures());
    }

    #[Test]
    public function a_documented_refusal_of_a_probe_is_validated_and_covered(): void
    {
        $plan = $this->contractProbes([ContractCheck::IgnoredAuth])->includeOperations(['showMe']);
        $plan->report();
        $this->assertSame(['GET /me' => true], OpenApiCoverageTracker::current()->getCoveredOn()['contract-probes'] ?? []);

        self::$unauthenticated = ['error' => 'no'];
        $this->assertResponseViolationAborts($plan);
    }

    #[Test]
    public function a_request_the_api_must_accept_is_still_validated(): void
    {
        self::$widgets = ['wrong' => 1];

        $this->assertResponseViolationAborts($this->contractProbes([ContractCheck::PositiveDataAcceptance])->includeOperations(['listWidgets']));
    }

    protected static function answer(Request $request): Response
    {
        if ($request->getMethod() !== 'GET') {
            return new JsonResponse([], 405, ['Allow' => 'GET']);
        }
        if ($request->headers->get('Authorization') !== self::TOKEN) {
            return new JsonResponse(self::$unauthenticated, 401);
        }
        if ($request->getPathInfo() === '/me') {
            return new JsonResponse(['id' => 1]);
        }
        $limit = $request->query->all()['limit'] ?? null;
        $valid = is_numeric($limit) && in_array((string) $limit, ['1', '2', '3', '4', '5', '6', '7', '8', '9'], true) &&
            $request->headers->get('X-Tenant') === 'acme';

        return $valid ? new JsonResponse(self::$widgets) : new JsonResponse([], 422);
    }

    protected static function resetAnswers(): void
    {
        self::$unauthenticated = ['message' => 'Unauthenticated.'];
        self::$widgets = ['data' => []];
    }

    /** @param array<string, string> $server */
    abstract protected function sendProbe(string $method, string $uri, array $server): int;

    private function assertResponseViolationAborts(ContractCheckPlan $plan): void
    {
        try {
            $plan->report();
        } catch (RuntimeException $e) {
            // The plan wraps whatever the dispatcher threw, a broken test setup included.
            $this->assertInstanceOf(AssertionFailedError::class, $e->getPrevious());
            $this->assertStringContainsString('[GSO211]', $e->getPrevious()->getMessage());

            return;
        }
        $this->fail('The response violation went unnoticed.');
    }

    /** @param list<ContractCheck> $checks */
    private function contractProbes(array $checks): ContractCheckPlan
    {
        $token = null;

        return OpenApiContractChecks::run('contract-probes', seed: 7)
            ->checks($checks)
            ->querySyntax(QuerySyntax::Php)
            ->authenticateUsing(static function () use (&$token): void {
                $token = self::TOKEN;
            })
            ->tearDownUsing(static function () use (&$token): void {
                $token = null;
            })
            ->dispatchUsing(function (ExploredCase $case) use (&$token): int {
                $server = ['HTTP_ACCEPT' => 'application/json'];
                foreach ($case->wireHeaders() as $name => $value) {
                    $server['HTTP_' . strtoupper(strtr((string) $name, '-', '_'))] = $value;
                }
                if ($token !== null) {
                    $server['HTTP_AUTHORIZATION'] = $token;
                }

                return $this->sendProbe($case->method->value, $case->uri(), $server);
            });
    }
}
