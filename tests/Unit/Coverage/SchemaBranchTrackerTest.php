<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageReportBuilder;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function is_array;
use function json_decode;
use function json_encode;

final class SchemaBranchTrackerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SchemaBranchTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        SchemaBranchTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideA_malformed_state_is_rejected_without_a_partial_importCases(): iterable
    {
        $row = static fn(mixed $value): array => ['version' => 1, 'observations' => ['api' => ['GET /pets' => ['200:application/json' => ['/z' => $value]]]]];

        yield 'unknown version' => [['version' => 3, 'kinds' => ['nullable'], 'observations' => []]];
        yield 'version 2 without kinds' => [['version' => 2, 'observations' => []]];
        yield 'kinds as a map' => [['version' => 2, 'kinds' => ['a' => 'nullable'], 'observations' => []]];
        yield 'kinds with an empty name' => [['version' => 2, 'kinds' => ['', 'nullable'], 'observations' => []]];
        yield 'non-boolean incomplete' => [$row(['kind' => 'nullable', 'outcomes' => [['token' => 'null', 'seen' => true]], 'incomplete' => 1])];
        yield 'empty outcomes on a complete row' => [$row(['kind' => 'nullable', 'outcomes' => [], 'incomplete' => false])];
        yield 'observations as a list' => [['version' => 1, 'observations' => [1]]];
        yield 'endpoint without a method' => [['version' => 1, 'observations' => ['api' => ['/pets' => []]]]];
        yield 'outcomes as a map' => [$row(['kind' => 'nullable', 'outcomes' => ['null' => true]])];
        yield 'duplicate token' => [$row(['kind' => 'nullable', 'outcomes' => [['token' => 'null', 'seen' => true], ['token' => 'null', 'seen' => false]]])];
        yield 'non-boolean seen' => [$row(['kind' => 'nullable', 'outcomes' => [['token' => 'null', 'seen' => 1]]])];
        yield 'kind conflict' => [$row(['kind' => 'enum', 'outcomes' => [['token' => 'null', 'seen' => true]]])];
    }

    #[Test]
    public function recording_is_off_until_switched_on(): void
    {
        $this->assertFalse(SchemaBranchTracker::current()->isRecording());
    }

    #[Test]
    public function the_wire_shape_survives_json_and_the_envelope_unchanged(): void
    {
        $tracker = self::tracker('/b', nonNull: true);
        $tracker->recordOn('api', 'get', '/pets', '200', 'application/json', ['/a' => self::row(null: true)]);
        $state = $tracker->exportStateOn();

        $this->assertSame(self::wire([
            'version' => 2,
            'kinds' => ['anyOf', 'array', 'enum', 'nullable', 'oneOf', 'property'],
            'observations' => ['api' => ['GET /pets' => ['200:application/json' => [
                '/a' => ['kind' => 'nullable', 'outcomes' => [['token' => 'non_null', 'seen' => false], ['token' => 'null', 'seen' => true]]],
                '/b' => ['kind' => 'nullable', 'outcomes' => [['token' => 'non_null', 'seen' => true], ['token' => 'null', 'seen' => false]]],
            ]]]],
        ]), self::wire($state));

        $wire = json_decode((string) json_encode(CoverageSidecarEnvelope::build(['version' => 1, 'specs' => []], null, schemaBranchesState: $state)), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($wire);
        /** @var array<string, mixed> $wire */
        $parsed = CoverageSidecarEnvelope::parse($wire)['schemaBranches'];
        $this->assertSame(self::wire($state), self::wire($parsed));

        $imported = new SchemaBranchTracker();
        $imported->importStateOn($parsed);
        $this->assertSame(self::wire($state), self::wire($imported->exportStateOn()));
    }

    #[Test]
    public function import_unions_outcomes_in_any_order(): void
    {
        $nullSide = self::tracker('/a', null: true)->exportStateOn();
        $stringSide = self::tracker('/a', nonNull: true)->exportStateOn();

        $forward = new SchemaBranchTracker();
        $forward->importStateOn($nullSide);
        $forward->importStateOn($stringSide);
        $backward = new SchemaBranchTracker();
        $backward->importStateOn($stringSide);
        $backward->importStateOn($nullSide);

        $this->assertSame(self::wire($forward->exportStateOn()), self::wire($backward->exportStateOn()));
        $this->assertSame(['locationsObserved' => 1, 'locationsOneSided' => 0, 'locationsUnproven' => 0, 'locationsIncomplete' => 0, 'workersMissing' => 0, 'oneSided' => [], 'incomplete' => []], $forward->reportOn('api'));
    }

    #[Test]
    public function a_one_outcome_row_survives_the_wire_and_is_counted_unproven_until_a_worker_proves_the_other(): void
    {
        $reached = new SchemaBranchTracker();
        $reached->recordOn('api', 'GET', '/pets', '200', 'application/json', ['/properties/p' => ['kind' => 'property', 'outcomes' => ['present' => true]]]);
        $proven = new SchemaBranchTracker();
        $proven->recordOn('api', 'GET', '/pets', '200', 'application/json', ['/properties/p' => ['kind' => 'property', 'outcomes' => ['present' => true, 'absent' => false]]]);

        $alone = new SchemaBranchTracker();
        $alone->importStateOn(json_decode(self::wire($reached->exportStateOn()), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(['present' => true], $alone->rowsOn('api', 'get', '/pets', '200', 'application/json')['/properties/p']['outcomes']);
        $this->assertSame(['locationsObserved' => 0, 'locationsOneSided' => 0, 'locationsUnproven' => 1, 'locationsIncomplete' => 0, 'workersMissing' => 0, 'oneSided' => [], 'incomplete' => []], $alone->reportOn('api'));

        foreach ([[$reached, $proven], [$proven, $reached]] as [$first, $second]) {
            $merged = new SchemaBranchTracker();
            $merged->importStateOn($first->exportStateOn());
            $merged->importStateOn($second->exportStateOn());
            $report = $merged->reportOn('api');
            $this->assertSame([1, 1, 0], [$report['locationsObserved'], $report['locationsOneSided'], $report['locationsUnproven']]);
            $this->assertSame(['present'], $report['oneSided'][0]['seen']);
            $this->assertSame(['absent'], $report['oneSided'][0]['unseen']);
        }
    }

    #[Test]
    public function an_incomplete_row_survives_the_wire_and_stays_incomplete_after_any_merge(): void
    {
        $cut = new SchemaBranchTracker();
        $cut->recordOn('api', 'GET', '/pets', '200', 'application/json', ['/e/enum' => ['kind' => 'enum', 'outcomes' => ['"a"' => true], 'incomplete' => true]]);
        $full = new SchemaBranchTracker();
        $full->recordOn('api', 'GET', '/pets', '200', 'application/json', ['/e/enum' => ['kind' => 'enum', 'outcomes' => ['"a"' => false, '"b"' => true]]]);
        $empty = new SchemaBranchTracker();
        $empty->recordOn('api', 'GET', '/pets', '200', 'application/json', ['/e/enum' => ['kind' => 'enum', 'outcomes' => [], 'incomplete' => true]]);

        $this->assertSame(
            '{"version":2,"kinds":["anyOf","array","enum","nullable","oneOf","property"],"observations":{"api":{"GET \/pets":{"200:application\/json":{"\/e\/enum":{"kind":"enum","outcomes":[{"token":"\"a\"","seen":true}],"incomplete":true}}}}}}',
            self::wire($cut->exportStateOn()),
        );
        $alone = new SchemaBranchTracker();
        $alone->importStateOn(json_decode(self::wire($empty->exportStateOn()), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(self::wire($empty->exportStateOn()), self::wire($alone->exportStateOn()));

        foreach ([[$cut, $full], [$full, $cut]] as [$first, $second]) {
            $merged = new SchemaBranchTracker();
            $merged->importStateOn($first->exportStateOn());
            $merged->importStateOn($second->exportStateOn());
            $this->assertSame([
                'locationsObserved' => 0, 'locationsOneSided' => 0, 'locationsUnproven' => 0, 'locationsIncomplete' => 1, 'workersMissing' => 0, 'oneSided' => [],
                'incomplete' => [['endpoint' => 'GET /pets', 'statusKey' => '200', 'contentTypeKey' => 'application/json', 'schemaPointer' => '/e/enum', 'kind' => 'enum', 'seen' => ['"a"', '"b"']]],
            ], $merged->reportOn('api'));
            $this->assertSame([], $merged->unrecordedKinds());
        }
    }

    #[Test]
    public function a_version_1_state_counts_as_not_recording_the_newer_kinds(): void
    {
        $old = ['version' => 1, 'observations' => ['api' => ['GET /pets' => ['200:application/json' => [
            '/n' => ['kind' => 'nullable', 'outcomes' => [['token' => 'non_null', 'seen' => true], ['token' => 'null', 'seen' => false]]],
        ]]]]];
        $new = new SchemaBranchTracker();
        $new->recordOn('api', 'GET', '/pets', '200', 'application/json', ['/e/enum' => ['kind' => 'enum', 'outcomes' => ['"a"' => true, '"b"' => false]]]);

        $alone = new SchemaBranchTracker();
        $alone->importStateOn($old);
        $this->assertSame([], $alone->unrecordedKinds());
        $this->assertSame(1, $alone->reportOn('api')['locationsOneSided']);

        foreach ([[$old, $new->exportStateOn()], [$new->exportStateOn(), $old]] as [$first, $second]) {
            $merged = new SchemaBranchTracker();
            $merged->importStateOn($first);
            $merged->importStateOn($second);
            $this->assertSame(['anyOf' => 1, 'enum' => 1, 'oneOf' => 1], $merged->unrecordedKinds());
            $report = $merged->reportOn('api');
            $this->assertSame([1, 1, 1], [$report['locationsObserved'], $report['locationsOneSided'], $report['locationsIncomplete']]);
            $this->assertSame('/n', $report['oneSided'][0]['schemaPointer']);
            $this->assertSame(['/e/enum', ['"a"']], [$report['incomplete'][0]['schemaPointer'], $report['incomplete'][0]['seen']]);
        }
    }

    /** @param array<string, mixed> $state */
    #[Test]
    #[DataProvider('provideA_malformed_state_is_rejected_without_a_partial_importCases')]
    public function a_malformed_state_is_rejected_without_a_partial_import(array $state): void
    {
        $tracker = self::tracker('/z', nonNull: true);
        $before = $tracker->exportStateOn();
        // a valid row earlier in the payload must not land either
        if (isset($state['observations']) && is_array($state['observations']) && isset($state['observations']['api'])) {
            $state['observations'] = ['aaa' => ['GET /x' => ['200:*' => ['/a' => ['kind' => 'nullable', 'outcomes' => [['token' => 'null', 'seen' => true]]]]]]] + $state['observations'];
        }

        try {
            $tracker->importStateOn($state);
            $this->fail('Expected the state to be rejected.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(self::wire($before), self::wire($tracker->exportStateOn()));
    }

    #[Test]
    public function a_numeric_spec_name_survives_the_wire_and_the_report(): void
    {
        $worker = new SchemaBranchTracker();
        $worker->recordOn('2026', 'GET', '/pets', '200', 'application/json', ['/a' => self::row(nonNull: true)]);
        $wire = json_decode((string) json_encode($worker->exportStateOn()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($wire);
        /** @var array<string, mixed> $wire */
        $merged = new SchemaBranchTracker();
        $merged->importStateOn($wire);

        $result = (new OpenApiCoverageTracker())->computeCoverageOn('schema-branches-3.2');
        $attached = $merged->attachTo(['2026' => $result], 0);

        $this->assertSame(1, $attached['2026']['schemaBranches']['locationsOneSided'] ?? null);
    }

    #[Test]
    public function spec_names_that_look_like_list_indexes_stay_an_object_on_the_wire(): void
    {
        foreach ([['0'], ['0', '1']] as $specs) {
            $worker = new SchemaBranchTracker();
            foreach ($specs as $spec) {
                $worker->recordOn($spec, 'GET', '/pets', '200', 'application/json', ['/a' => self::row(nonNull: true)]);
            }
            $json = (string) json_encode(CoverageSidecarEnvelope::build(['version' => 1, 'specs' => []], null, schemaBranchesState: $worker->exportStateOn()));
            $this->assertStringContainsString('"observations":{"0":', $json);

            $wire = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($wire);
            /** @var array<string, mixed> $wire */
            $parsed = CoverageSidecarEnvelope::parse($wire)['schemaBranches'];
            $this->assertNotNull($parsed);
            $merged = new SchemaBranchTracker();
            $merged->importStateOn($parsed);
            foreach ($specs as $spec) {
                $this->assertSame(1, $merged->reportOn($spec)['locationsOneSided'], "spec {$spec}");
            }
        }
    }

    #[Test]
    public function only_specs_without_an_http_result_get_the_block_on_their_sdk_result(): void
    {
        $sdk = SdkExerciseCoverageReportBuilder::build('schema-branches-3.2', new SdkExerciseCoverageTracker());
        $http = (new OpenApiCoverageTracker())->computeCoverageOn('schema-branches-3.2');

        $attached = (new SchemaBranchTracker())->attachToSdk(['with-http' => $sdk, 'sdk-only' => $sdk], ['with-http' => $http], 0);

        $this->assertArrayNotHasKey('schemaBranches', $attached['with-http']);
        $this->assertArrayHasKey('schemaBranches', $attached['sdk-only']);
    }

    /** @param array<string, mixed> $state the exported state as it goes on the wire */
    private static function wire(array $state): string
    {
        return json_encode($state, JSON_THROW_ON_ERROR);
    }

    private static function tracker(string $pointer, bool $null = false, bool $nonNull = false): SchemaBranchTracker
    {
        $tracker = new SchemaBranchTracker();
        $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json', [$pointer => self::row($null, $nonNull)]);

        return $tracker;
    }

    /** @return array{kind: string, outcomes: array<string, bool>} */
    private static function row(bool $null = false, bool $nonNull = false): array
    {
        return ['kind' => 'nullable', 'outcomes' => ['non_null' => $nonNull, 'null' => $null]];
    }
}
