<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use LogicException;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

/**
 * The static slots a run records into: the trackers' `current()` instances
 * and the deprecation counts (issue #864).
 *
 * PHPUnit's `backupStaticProperties` snapshots static properties with
 * serialize() and writes the copy back after each test, so a test's
 * observations would land in a copy the report never reads.
 * sebastian/global-state leaves a value that cannot be serialized out of the
 * snapshot, so this holder, and everything in it, survives every test once it
 * exists. Per-test policy switches stay outside it, restorable as before.
 *
 * Members match the sidecar envelope's halves. Each facade keeps its own
 * `current()`, `setCurrent()` and `resetCurrent()`; nothing receives this
 * object.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class RunState
{
    /**
     * Left uninitialised: sebastian/global-state skips an uninitialised
     * property, so even a holder class loaded before the first snapshot is
     * never reset to an empty default.
     */
    private static self $instance;
    public ?OpenApiCoverageTracker $coverage = null;
    public ?StrictRequiredTracker $strictRequired = null;
    public ?StrictAdditionalPropertiesTracker $strictAdditionalProperties = null;
    public ?SchemaBranchTracker $schemaBranches = null;
    public ?SdkExerciseCoverageTracker $sdkExercise = null;
    public ?TestIndexTracker $testIndex = null;
    public ?ViolationBaselineCollector $baselineCollector = null;
    public ?ViolationBaselineEnforcer $baselineEnforcer = null;
    public ?TrafficRecorder $traffic = null;

    /** @var array<string, int<1, max>> */
    public array $deprecationCounts = [];

    /** @var array<string, string> */
    public array $deprecationRemovedIn = [];

    /**
     * Issue #865: what {@see Diagnostics::stderr()} wrote inside a
     * process-isolated test's child process, where any stderr output errors
     * the test; the parent prints it. Null outside such a child.
     *
     * @var null|list<array{string, null|string}> message, StrictRequiredPerCallChecker note key
     */
    public ?array $childDiagnostics = null;

    private function __construct() {}

    public function __serialize(): never
    {
        throw new LogicException('Run-level state is not serializable (issue #864).');
    }

    public static function slots(): self
    {
        return self::$instance ??= new self();
    }
}
