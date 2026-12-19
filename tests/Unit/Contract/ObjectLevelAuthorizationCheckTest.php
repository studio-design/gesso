<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Contract;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\ContractCheckPlan;
use Studio\Gesso\Contract\ContractCheckSkip;
use Studio\Gesso\Contract\ContractCheckSummary;
use Studio\Gesso\Contract\OpenApiContractChecks;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\ExploredOperation;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_map;
use function implode;

final class ObjectLevelAuthorizationCheckTest extends TestCase
{
    private const SPEC = 'object-level-authorization';
    private const ALICE_ORDER = 4242;
    private const ALICE_INVOICE = 4343;

    /** Identity the hooks last authenticated as; null when none ran. */
    private ?string $identity = null;

    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        $this->identity = null;
        $this->events = [];
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{mixed}> */
    public static function provideAn_owned_object_value_that_cannot_address_the_object_is_rejectedCases(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'array' => [[1]];
        yield 'object' => [new stdClass()];
    }

    #[Test]
    public function the_second_identity_reading_the_first_identitys_object_is_a_failure(): void
    {
        $summary = $this->plan()
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case))
            ->report();

        $this->assertCount(1, $summary->failures, $summary->describeFailures());
        $failure = $summary->failures[0];
        $this->assertSame(ContractCheck::ObjectLevelAuthorization, $failure->check);
        $this->assertSame('showInvoice', $failure->operationId);
        $this->assertSame([403, 404], $failure->expectedStatuses);
        $this->assertSame([], $failure->expectedStatusClasses);
        $this->assertStringContainsString('object_level_authorization: GET /invoices/{invoiceId} (showInvoice) [second identity, object owned by the first] — expected 403 or 404, got 200', $failure->describe());
        $this->assertStringContainsString('/invoices/' . self::ALICE_INVOICE, $failure->describe());
        // showOrder and showInvoice: one control and one probe each.
        $this->assertSame(4, $summary->dispatchedProbes);
    }

    #[Test]
    public function only_403_and_404_pass_by_default(): void
    {
        $run = fn(int $status): ContractCheckSummary => $this->plan()
            ->includeOperations(['showOrder'])
            ->dispatchUsing(fn(ExploredCase $case): int => $this->identity === 'alice' ? 200 : $status)
            ->report();

        foreach ([403, 404] as $accepted) {
            $this->assertSame([], $run($accepted)->failures, (string) $accepted);
        }
        foreach ([200, 204, 302, 400, 401, 500] as $rejected) {
            $failures = $run($rejected)->failures;
            $this->assertCount(1, $failures, (string) $rejected);
            $this->assertSame($rejected, $failures[0]->actualStatus);
        }
    }

    #[Test]
    public function the_control_runs_as_the_first_identity_and_the_probe_as_the_second(): void
    {
        $this->plan()
            ->includeOperations(['showOrder'])
            ->setUpUsing(function (ExploredOperation $operation): void {
                $this->events[] = 'setUp';
            })
            ->tearDownUsing(function (ExploredOperation $operation): void {
                $this->events[] = 'tearDown';
                $this->identity = null;
            })
            ->dispatchUsing(function (ExploredCase $case): int {
                $this->events[] = 'dispatch as ' . ($this->identity ?? 'nobody') . ' ' . $case->uri();

                return $this->app($case);
            })
            ->report();

        $this->assertSame([
            'owned',
            'setUp',
            'authenticate alice',
            'dispatch as alice /orders/' . self::ALICE_ORDER,
            'tearDown',
            'setUp',
            'authenticate bob',
            'dispatch as bob /orders/' . self::ALICE_ORDER,
            'tearDown',
        ], $this->events);
    }

    #[Test]
    public function a_control_the_first_identity_cannot_read_skips_the_operation(): void
    {
        $summary = $this->plan()
            ->includeOperations(['showOrder'])
            ->dispatchUsing(static fn(ExploredCase $case): int => 404)
            ->report();

        $this->assertSame([], $summary->failures);
        $this->assertSame(1, $summary->dispatchedProbes);
        $this->assertStringContainsString('answered 404 rather than a 2xx', $this->skipReasons($summary));
    }

    #[Test]
    public function an_operation_without_an_owned_object_is_skipped_before_dispatch(): void
    {
        $summary = $this->plan()
            ->includeOperations(['showOrder'])
            ->ownedObjectUsing(static fn(ExploredOperation $operation): ?array => null)
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case))
            ->report();

        $this->assertSame([], $summary->failures);
        $this->assertSame(0, $summary->dispatchedProbes);
        $this->assertStringContainsString('GET /orders/{orderId}: ownedObjectUsing() returned null', $this->skipReasons($summary));
    }

    #[Test]
    public function an_owned_object_naming_an_unknown_placeholder_is_rejected(): void
    {
        $plan = $this->plan()
            ->includeOperations(['showOrder'])
            ->ownedObjectUsing(static fn(ExploredOperation $operation): array => ['id' => 1])
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'id'");
        $this->expectExceptionMessage("GET '/orders/{orderId}'");
        $plan->report();
    }

    #[Test]
    public function an_empty_owned_object_is_rejected(): void
    {
        $plan = $this->plan()
            ->includeOperations(['showOrder'])
            ->ownedObjectUsing(static fn(ExploredOperation $operation): array => [])
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("GET '/orders/{orderId}'");
        $plan->report();
    }

    #[Test]
    public function an_owned_object_missing_a_placeholder_is_rejected(): void
    {
        $plan = $this->plan()
            ->includeOperations(['showTenantOrder'])
            ->ownedObjectUsing(static fn(ExploredOperation $operation): array => ['tenantId' => 10])
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'orderId'");
        $this->expectExceptionMessage("GET '/tenants/{tenantId}/orders/{orderId}'");
        $plan->report();
    }

    #[Test]
    #[DataProvider('provideAn_owned_object_value_that_cannot_address_the_object_is_rejectedCases')]
    public function an_owned_object_value_that_cannot_address_the_object_is_rejected(mixed $value): void
    {
        $dispatched = 0;
        $plan = $this->plan()
            ->includeOperations(['showOrder'])
            ->ownedObjectUsing(static fn(ExploredOperation $operation): array => ['orderId' => $value])
            ->dispatchUsing(static function (ExploredCase $case) use (&$dispatched): int {
                $dispatched++;

                return 200;
            });

        try {
            $plan->report();
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("'orderId'", $e->getMessage());
            $this->assertStringContainsString("GET '/orders/{orderId}'", $e->getMessage());
        }
        $this->assertSame(0, $dispatched);
    }

    #[Test]
    public function a_missing_hook_skips_the_check_with_the_hook_name(): void
    {
        $dispatched = 0;
        $dispatch = static function (ExploredCase $case) use (&$dispatched): int {
            $dispatched++;

            return 200;
        };
        $owned = static fn(ExploredOperation $operation): array => ['orderId' => self::ALICE_ORDER];
        $noop = static function (ExploredOperation $operation): void {};
        $base = static fn(): ContractCheckPlan => OpenApiContractChecks::run(self::SPEC, seed: 7)
            ->checks([ContractCheck::ObjectLevelAuthorization])
            ->includeOperations(['showOrder'])
            ->dispatchUsing($dispatch);

        $plans = [
            'authenticateUsing()' => $base()->authenticateSecondIdentityUsing($noop)->ownedObjectUsing($owned),
            'authenticateSecondIdentityUsing()' => $base()->authenticateUsing($noop)->ownedObjectUsing($owned),
            'ownedObjectUsing()' => $base()->authenticateUsing($noop)->authenticateSecondIdentityUsing($noop),
        ];
        foreach ($plans as $missing => $plan) {
            $summary = $plan->report();
            $this->assertSame([], $summary->failures, $missing);
            $this->assertStringContainsString($missing, $this->skipReasons($summary), $missing);
        }
        $this->assertSame(0, $dispatched);
    }

    #[Test]
    public function only_operations_that_demand_credentials_are_probed(): void
    {
        $summary = $this->plan()
            ->includeOperations(['showPage'])
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case))
            ->report();
        $this->assertSame(0, $summary->dispatchedProbes);
        $this->assertStringContainsString('GET /pages/{slug}: Operation has no effective security requirement', $this->skipReasons($summary));

        $unsecured = OpenApiContractChecks::run('contract-checks', seed: 7)
            ->checks([ContractCheck::ObjectLevelAuthorization])
            ->includePaths(['/pets/{petId}'])
            ->authenticateUsing(static function (ExploredOperation $operation): void {})
            ->authenticateSecondIdentityUsing(static function (ExploredOperation $operation): void {})
            ->ownedObjectUsing(static fn(ExploredOperation $operation): array => ['petId' => 1])
            ->dispatchUsing(static fn(ExploredCase $case): int => 200)
            ->report();
        $this->assertSame(0, $unsecured->dispatchedProbes);
        $this->assertStringContainsString('no effective security requirement', $this->skipReasons($unsecured));
    }

    #[Test]
    public function a_malformed_security_declaration_is_a_hard_error(): void
    {
        $plan = OpenApiContractChecks::run('contract-checks-malformed-security', seed: 7)
            ->checks([ContractCheck::ObjectLevelAuthorization])
            ->includePaths(['/broken'])
            ->dispatchUsing(static fn(ExploredCase $case): int => 200);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('object_level_authorization cannot decide');
        $plan->report();
    }

    #[Test]
    public function an_operation_without_a_path_parameter_is_skipped(): void
    {
        $summary = $this->plan()
            ->includeOperations(['listOrders'])
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case))
            ->report();

        $this->assertSame(0, $summary->dispatchedProbes);
        $this->assertStringContainsString('GET /orders: The operation has no path parameter', $this->skipReasons($summary));
    }

    #[Test]
    public function a_state_changing_operation_needs_an_isolated_dispatcher(): void
    {
        $leaky = $this->plan()
            ->includeOperations(['deleteOrder'])
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case))
            ->report();
        $this->assertSame(0, $leaky->dispatchedProbes);
        $this->assertStringContainsString('DELETE /orders/{orderId}: DELETE changes state', $this->skipReasons($leaky));

        $isolated = $this->plan()
            ->includeOperations(['deleteOrder'])
            ->dispatchIsolatedUsing(fn(ExploredCase $case): int => $this->app($case))
            ->report();
        $this->assertSame([], $isolated->failures, $isolated->describeFailures());
        $this->assertSame(2, $isolated->dispatchedProbes);
    }

    #[Test]
    public function expected_statuses_can_be_narrowed(): void
    {
        $summary = $this->plan()
            ->includeOperations(['showOrder'])
            ->expectedStatuses(ContractCheck::ObjectLevelAuthorization, [403])
            ->dispatchUsing(fn(ExploredCase $case): int => $this->app($case))
            ->report();

        $this->assertCount(1, $summary->failures);
        $this->assertSame(404, $summary->failures[0]->actualStatus);
    }

    #[Test]
    public function defaults_are_pinned(): void
    {
        $this->assertSame('object_level_authorization', ContractCheck::ObjectLevelAuthorization->value);
        $this->assertSame([403, 404], ContractCheck::ObjectLevelAuthorization->defaultExpectedStatuses());
        $this->assertSame([], ContractCheck::ObjectLevelAuthorization->defaultExpectedStatusClasses());
    }

    #[Test]
    public function other_checks_never_call_the_new_hooks(): void
    {
        $called = false;
        $hook = static function () use (&$called): void {
            $called = true;
        };

        OpenApiContractChecks::run(self::SPEC, seed: 7)
            ->checks([ContractCheck::IgnoredAuth, ContractCheck::PositiveDataAcceptance, ContractCheck::UnsupportedMethod])
            ->authenticateSecondIdentityUsing(static fn(ExploredOperation $operation) => $hook())
            ->ownedObjectUsing(static function (ExploredOperation $operation) use ($hook): ?array {
                $hook();

                return null;
            })
            ->dispatchUsing(static fn(ExploredCase $case): int => 401)
            ->report();

        $this->assertFalse($called);
    }

    private function plan(): ContractCheckPlan
    {
        return OpenApiContractChecks::run(self::SPEC, seed: 7)
            ->checks([ContractCheck::ObjectLevelAuthorization])
            ->authenticateUsing(function (ExploredOperation $operation): void {
                $this->events[] = 'authenticate alice';
                $this->identity = 'alice';
            })
            ->authenticateSecondIdentityUsing(function (ExploredOperation $operation): void {
                $this->events[] = 'authenticate bob';
                $this->identity = 'bob';
            })
            ->ownedObjectUsing(function (ExploredOperation $operation): ?array {
                $this->events[] = 'owned';

                return match ($operation->operationId) {
                    'showOrder', 'deleteOrder' => ['orderId' => self::ALICE_ORDER],
                    'showInvoice' => ['invoiceId' => self::ALICE_INVOICE],
                    'showPage' => ['slug' => 'about'],
                    default => null,
                };
            });
    }

    /** Orders belong to alice and are hidden from anyone else; invoices are readable by anyone signed in. */
    private function app(ExploredCase $case): int
    {
        if ($this->identity === null) {
            return 401;
        }
        if ($case->matchedPath === '/invoices/{invoiceId}') {
            return 200;
        }
        if ($case->matchedPath === '/orders/{orderId}' && $this->identity !== 'alice') {
            return 404;
        }

        return $case->method->value === 'DELETE' ? 204 : 200;
    }

    private function skipReasons(ContractCheckSummary $summary): string
    {
        return implode("\n", array_map(
            static fn(ContractCheckSkip $skip): string => $skip->method . ' ' . $skip->path . ': ' . $skip->reason,
            $summary->skips,
        ));
    }
}
