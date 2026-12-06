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

        yield 'unknown version' => [['version' => 2, 'observations' => []]];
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

        $this->assertSame([
            'version' => 1,
            'observations' => ['api' => ['GET /pets' => ['200:application/json' => [
                '/a' => ['kind' => 'nullable', 'outcomes' => [['token' => 'non_null', 'seen' => false], ['token' => 'null', 'seen' => true]]],
                '/b' => ['kind' => 'nullable', 'outcomes' => [['token' => 'non_null', 'seen' => true], ['token' => 'null', 'seen' => false]]],
            ]]]],
        ], $state);

        $wire = json_decode((string) json_encode(CoverageSidecarEnvelope::build(['version' => 1, 'specs' => []], null, schemaBranchesState: $state)), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($wire);
        /** @var array<string, mixed> $wire */
        $parsed = CoverageSidecarEnvelope::parse($wire)['schemaBranches'];
        $this->assertSame($state, $parsed);

        $imported = new SchemaBranchTracker();
        $imported->importStateOn($parsed);
        $this->assertSame($state, $imported->exportStateOn());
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

        $this->assertSame($forward->exportStateOn(), $backward->exportStateOn());
        $this->assertSame(['locationsObserved' => 1, 'locationsOneSided' => 0, 'workersMissing' => 0, 'oneSided' => []], $forward->reportOn('api'));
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

        $this->assertSame($before, $tracker->exportStateOn());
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
