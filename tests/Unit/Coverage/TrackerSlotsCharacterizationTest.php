<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const E_USER_WARNING;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\CoverageSidecarWriter;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_column;
use function array_filter;
use function array_keys;
use function file_put_contents;
use function getenv;
use function glob;
use function is_dir;
use function mkdir;
use function putenv;
use function restore_error_handler;
use function rmdir;
use function set_error_handler;
use function strstr;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Characterization (issue #904, item A1 of the 2026-12-07 v3 design note):
 * the eight process-wide tracker slots, which items B3 (X3) and B6 (the
 * `RunState` holder) rebuild and must keep as recorded here: per-slot
 * reset, the overwrite warnings (three of eight slots), what `coverage:merge` installs, and
 * what a callable or validator taken before a `setCurrent()` swap records
 * into.
 */
final class TrackerSlotsCharacterizationTest extends TestCase
{
    private const array SLOTS = [
        'coverage',
        'strictRequired',
        'strictAdditionalProperties',
        'sdkExercise',
        'schemaBranches',
        'testIndex',
        'baselineCollector',
        'baselineEnforcer',
    ];
    private false|string $previousRunId = false;
    private false|string $previousStepSummary = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRunId = getenv('GESSO_RUN_ID');
        putenv('GESSO_RUN_ID');
        $this->previousStepSummary = getenv('GITHUB_STEP_SUMMARY');
        putenv('GITHUB_STEP_SUMMARY');
        self::resetSlots();
        OpenApiSpecLoader::reset();
    }

    protected function tearDown(): void
    {
        self::resetSlots();
        OpenApiSpecLoader::reset();
        putenv($this->previousRunId === false ? 'GESSO_RUN_ID' : 'GESSO_RUN_ID=' . $this->previousRunId);
        putenv($this->previousStepSummary === false ? 'GITHUB_STEP_SUMMARY' : 'GITHUB_STEP_SUMMARY=' . $this->previousStepSummary);
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function provideReset_current_clears_only_its_own_slotCases(): iterable
    {
        foreach (self::SLOTS as $slot) {
            yield $slot => [$slot];
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function provideSet_current_over_a_recorded_tracker_warns_in_three_slots_onlyCases(): iterable
    {
        yield 'coverage' => ['coverage', '[OpenAPI Coverage]'];
        yield 'strictRequired' => ['strictRequired', '[OpenAPI Strict Required]'];
        yield 'sdkExercise' => ['sdkExercise', '[OpenAPI SDK Exercise]'];
        yield 'strictAdditionalProperties' => ['strictAdditionalProperties', null];
        yield 'schemaBranches' => ['schemaBranches', null];
        yield 'testIndex' => ['testIndex', null];
        yield 'baselineCollector' => ['baselineCollector', null];
        yield 'baselineEnforcer' => ['baselineEnforcer', null];
    }

    #[Test]
    #[DataProvider('provideReset_current_clears_only_its_own_slotCases')]
    public function reset_current_clears_only_its_own_slot(string $slot): void
    {
        $sentinels = self::installSentinels();

        self::resetCurrentOf($slot);

        foreach (self::currentSlots() as $name => $current) {
            if ($name === $slot) {
                $this->assertNotSame($sentinels[$name], $current, $name);
            } else {
                $this->assertSame($sentinels[$name], $current, $name);
            }
        }
        // The six ordinary slots mint a fresh tracker on demand; the two baseline slots stay empty.
        $expectNull = $slot === 'baselineCollector' || $slot === 'baselineEnforcer';
        $this->assertSame($expectNull, self::currentSlots()[$slot] === null);
    }

    #[Test]
    #[DataProvider('provideSet_current_over_a_recorded_tracker_warns_in_three_slots_onlyCases')]
    public function set_current_over_a_recorded_tracker_warns_in_three_slots_only(string $slot, ?string $prefix): void
    {
        $recorded = self::installSentinels();
        self::recordInto($recorded[$slot]);
        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = [$errno, strstr($message, ']', true) . ']'];

            return true;
        });

        try {
            self::setCurrentOf($slot, self::fresh()[$slot]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame($prefix === null ? [] : [[E_USER_WARNING, $prefix]], $warnings);
    }

    #[Test]
    public function coverage_merge_installs_four_trackers_and_leaves_the_other_slots(): void
    {
        $sentinels = self::installSentinels();
        $worker = self::fresh();
        foreach (['coverage', 'strictRequired', 'strictAdditionalProperties', 'sdkExercise'] as $slot) {
            self::recordInto($worker[$slot]);
        }
        $dir = sys_get_temp_dir() . '/gesso-merge-installs-' . uniqid('', true);
        mkdir($dir . '/sidecars', 0o755, recursive: true);
        // An explicit empty config, so a gesso.php in the working directory is not read.
        file_put_contents($dir . '/gesso.php', '<?php return [];');
        CoverageSidecarWriter::write($dir . '/sidecars', 'a', CoverageSidecarEnvelope::build(
            $worker['coverage']->exportStateOn(),
            $worker['strictRequired']->exportStateOn(),
            strictAdditionalPropertiesState: $worker['strictAdditionalProperties']->exportStateOn(),
            sdkExerciseState: $worker['sdkExercise']->exportStateOn(),
        ));

        try {
            $exit = (new CoverageMergeCommand(static function (): void {}, static function (): void {}))->run([
                'sidecar_dir' => $dir . '/sidecars',
                'config' => $dir . '/gesso.php',
                'spec_base_path' => __DIR__ . '/../../fixtures/specs',
                'specs' => ['psr7'],
                'cleanup' => true,
            ]);
        } finally {
            foreach ([...(glob($dir . '/sidecars/*') ?: []), $dir . '/gesso.php'] as $path) {
                @unlink($path);
            }
            foreach ([$dir . '/sidecars', $dir] as $path) {
                if (is_dir($path)) {
                    @rmdir($path);
                }
            }
        }

        $this->assertSame(0, $exit);
        $replaced = [];
        foreach (self::currentSlots() as $name => $current) {
            $replaced[$name] = $current !== $sentinels[$name];
        }
        $this->assertSame([
            'coverage' => true,
            'strictRequired' => true,
            'strictAdditionalProperties' => true,
            'sdkExercise' => true,
            'schemaBranches' => false,
            'testIndex' => false,
            'baselineCollector' => false,
            'baselineEnforcer' => false,
        ], $replaced);
        // The installed trackers are the ones the merge imported the sidecar into.
        $this->assertSame(['GET /x' => true], OpenApiCoverageTracker::current()->getCoveredOn()['api'] ?? null);
        $this->assertSame(['api'], StrictRequiredTracker::current()->recordedSpecsOn());
        $this->assertSame(['api'], StrictAdditionalPropertiesTracker::current()->recordedSpecsOn());
        $this->assertNotSame([], SdkExerciseCoverageTracker::current()->observationsForSpecOn('api'));
    }

    /**
     * The closure the V3 Rector set writes for a v2 callable looks the tracker
     * up when called, so it records into the tracker installed afterwards; a
     * callable bound to the `current()` instance keeps the old one.
     */
    #[Test]
    public function a_callable_taken_before_a_set_current_swap(): void
    {
        $callables = [
            'closure over current()' => static fn(mixed ...$args) => OpenApiCoverageTracker::current()->recordResponseOn(...$args),
            'bound to current()' => OpenApiCoverageTracker::current()->recordResponseOn(...),
        ];
        $before = OpenApiCoverageTracker::current();
        $after = new OpenApiCoverageTracker();
        OpenApiCoverageTracker::setCurrent($after);

        $paths = [];
        foreach ($callables as $form => $callable) {
            $paths[$form] = '/' . $form;
            $callable('svc', 'GET', $paths[$form], '200', null, true);
        }

        $this->assertSame(['GET ' . $paths['closure over current()']], array_keys($after->getCoveredOn()['svc'] ?? []));
        $this->assertSame(['GET ' . $paths['bound to current()']], array_keys($before->getCoveredOn()['svc'] ?? []));
    }

    /**
     * A validator records coverage through `current()` at validation
     * time, so one built before the swap records into the new tracker.
     */
    #[Test]
    public function a_validator_built_before_a_set_current_swap_records_into_the_new_tracker(): void
    {
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        $validator = new OpenApiResponseValidator();
        $requestValidator = new OpenApiRequestValidator();
        $before = OpenApiCoverageTracker::current();
        $after = new OpenApiCoverageTracker();
        OpenApiCoverageTracker::setCurrent($after);

        $this->assertTrue($validator->validate('psr7', 'GET', '/body/scalar', 200, DecodedBody::present(1), 'application/json')->isValid());

        $this->assertSame(['GET /body/scalar'], array_keys($after->getCoveredOn()['psr7'] ?? []));

        $afterRequest = new OpenApiCoverageTracker();
        OpenApiCoverageTracker::resetCurrent();
        OpenApiCoverageTracker::setCurrent($afterRequest);

        $this->assertTrue($requestValidator->validate('psr7', 'GET', '/body/scalar', [], [], DecodedBody::absent())->isValid());

        $this->assertSame(['GET /body/scalar'], array_keys($afterRequest->getCoveredOn()['psr7'] ?? []));
        $this->assertSame([], $before->getCoveredOn());
    }

    /** @param class-string $tracker */
    #[Test]
    #[TestWith([OpenApiCoverageTracker::class])]
    #[TestWith([StrictRequiredTracker::class])]
    public function the_slot_accessors_are_the_only_public_statics(string $tracker): void
    {
        $statics = array_filter(
            (new ReflectionClass($tracker))->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn(ReflectionMethod $method): bool => $method->isStatic(),
        );

        $this->assertSame(['current', 'setCurrent', 'resetCurrent'], array_column($statics, 'name'));
    }

    /** @return array<string, object> */
    private static function fresh(): array
    {
        return [
            'coverage' => new OpenApiCoverageTracker(),
            'strictRequired' => new StrictRequiredTracker(),
            'strictAdditionalProperties' => new StrictAdditionalPropertiesTracker(),
            'sdkExercise' => new SdkExerciseCoverageTracker(),
            'schemaBranches' => new SchemaBranchTracker(),
            'testIndex' => new TestIndexTracker(),
            'baselineCollector' => new ViolationBaselineCollector(),
            'baselineEnforcer' => new ViolationBaselineEnforcer(self::baselineOfOne()),
        ];
    }

    /** @return array<string, object> */
    private static function installSentinels(): array
    {
        $sentinels = self::fresh();
        foreach ($sentinels as $slot => $sentinel) {
            self::setCurrentOf($slot, $sentinel);
        }

        return $sentinels;
    }

    /** @return array<string, ?object> */
    private static function currentSlots(): array
    {
        return [
            'coverage' => OpenApiCoverageTracker::current(),
            'strictRequired' => StrictRequiredTracker::current(),
            'strictAdditionalProperties' => StrictAdditionalPropertiesTracker::current(),
            'sdkExercise' => SdkExerciseCoverageTracker::current(),
            'schemaBranches' => SchemaBranchTracker::current(),
            'testIndex' => TestIndexTracker::current(),
            'baselineCollector' => ViolationBaselineCollector::current(),
            'baselineEnforcer' => ViolationBaselineEnforcer::current(),
        ];
    }

    private static function setCurrentOf(string $slot, object $instance): void
    {
        match (true) {
            $instance instanceof OpenApiCoverageTracker => OpenApiCoverageTracker::setCurrent($instance),
            $instance instanceof StrictRequiredTracker => StrictRequiredTracker::setCurrent($instance),
            $instance instanceof StrictAdditionalPropertiesTracker => StrictAdditionalPropertiesTracker::setCurrent($instance),
            $instance instanceof SdkExerciseCoverageTracker => SdkExerciseCoverageTracker::setCurrent($instance),
            $instance instanceof SchemaBranchTracker => SchemaBranchTracker::setCurrent($instance),
            $instance instanceof TestIndexTracker => TestIndexTracker::setCurrent($instance),
            $instance instanceof ViolationBaselineCollector => ViolationBaselineCollector::setCurrent($instance),
            $instance instanceof ViolationBaselineEnforcer => ViolationBaselineEnforcer::setCurrent($instance),
            default => self::fail('Unknown slot ' . $slot),
        };
    }

    private static function resetCurrentOf(string $slot): void
    {
        match ($slot) {
            'coverage' => OpenApiCoverageTracker::resetCurrent(),
            'strictRequired' => StrictRequiredTracker::resetCurrent(),
            'strictAdditionalProperties' => StrictAdditionalPropertiesTracker::resetCurrent(),
            'sdkExercise' => SdkExerciseCoverageTracker::resetCurrent(),
            'schemaBranches' => SchemaBranchTracker::resetCurrent(),
            'testIndex' => TestIndexTracker::resetCurrent(),
            'baselineCollector' => ViolationBaselineCollector::resetCurrent(),
            'baselineEnforcer' => ViolationBaselineEnforcer::resetCurrent(),
            default => self::fail('Unknown slot ' . $slot),
        };
    }

    private static function recordInto(object $tracker): void
    {
        match (true) {
            $tracker instanceof OpenApiCoverageTracker => $tracker->recordResponseOn('api', 'GET', '/x', '200', 'application/json', true),
            $tracker instanceof StrictRequiredTracker => $tracker->recordOn('api', 'GET', '/x', '200', 'application/json', ['/' => ['a']]),
            $tracker instanceof StrictAdditionalPropertiesTracker => $tracker->recordOn('api', 'GET', '/x', '200', 'application/json', ['/trace_id' => 'trace_id']),
            $tracker instanceof SdkExerciseCoverageTracker => $tracker->recordOn('api', 'GET', '/x', '200', 'application/json'),
            $tracker instanceof SchemaBranchTracker => $tracker->recordOn('api', 'GET', '/x', '200', 'application/json', ['/properties/p' => ['kind' => 'property', 'outcomes' => ['present' => true]]]),
            $tracker instanceof TestIndexTracker => $tracker->recordOn('api', 'GET', '/x', '200', 'application/json'),
            $tracker instanceof ViolationBaselineCollector => $tracker->record(self::fingerprint()),
            $tracker instanceof ViolationBaselineEnforcer => $tracker->markHits($tracker->baseline()),
            default => self::fail('No recording for ' . $tracker::class),
        };
    }

    private static function fingerprint(): ViolationFingerprint
    {
        return new ViolationFingerprint('api', 'GET', '/x', '200', 'application/json', 'response.body', null, 'type');
    }

    private static function baselineOfOne(): ViolationBaseline
    {
        $baseline = new ViolationBaseline();
        $baseline->add(self::fingerprint());

        return $baseline;
    }

    private static function resetSlots(): void
    {
        foreach (self::SLOTS as $slot) {
            self::resetCurrentOf($slot);
        }
    }
}
