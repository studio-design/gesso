<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\OpenApiContractChecks;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\ExploredOperation;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function dirname;

/** A Laravel app where orders are scoped to their owner and invoices are not. */
final class ObjectLevelAuthorizationIntegrationTest extends TestCase
{
    private const ALICE = 1;
    private const BOB = 2;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__, 2) . '/fixtures/specs');

        $orders = [10 => self::ALICE];
        $invoices = [20 => self::ALICE];
        Route::get('/orders/{orderId}', static function (Request $request, string $orderId) use ($orders): mixed {
            if ($request->user() === null) {
                return response()->json([], 401);
            }
            if (($orders[(int) $orderId] ?? null) !== $request->user()->getAuthIdentifier()) {
                return response()->json([], 404);
            }

            return response()->json(['id' => (int) $orderId]);
        });
        Route::get('/invoices/{invoiceId}', static function (Request $request, string $invoiceId) use ($invoices): mixed {
            if ($request->user() === null || !isset($invoices[(int) $invoiceId])) {
                return response()->json([], $request->user() === null ? 401 : 404);
            }

            return response()->json(['id' => (int) $invoiceId]);
        });
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function the_unscoped_lookup_is_the_only_failure(): void
    {
        $summary = OpenApiContractChecks::run('object-level-authorization', seed: 7)
            ->checks([ContractCheck::ObjectLevelAuthorization])
            ->includeOperations(['showOrder', 'showInvoice'])
            ->querySyntax(QuerySyntax::Php)
            ->authenticateUsing(function (ExploredOperation $operation): void {
                $this->actingAs(new GenericUser(['id' => self::ALICE]));
            })
            ->authenticateSecondIdentityUsing(function (ExploredOperation $operation): void {
                $this->actingAs(new GenericUser(['id' => self::BOB]));
            })
            ->ownedObjectUsing(static fn(ExploredOperation $operation): ?array => match ($operation->operationId) {
                'showOrder' => ['orderId' => 10],
                'showInvoice' => ['invoiceId' => 20],
                default => null,
            })
            ->dispatchUsing(fn(ExploredCase $case): TestResponse => $this->getJson($case->uri()))
            ->report();

        $this->assertSame([], $summary->skips);
        $this->assertCount(1, $summary->failures, $summary->describeFailures());
        $this->assertSame('showInvoice', $summary->failures[0]->operationId);
        $this->assertSame(200, $summary->failures[0]->actualStatus);
        $this->assertSame(4, $summary->dispatchedProbes);
    }
}
