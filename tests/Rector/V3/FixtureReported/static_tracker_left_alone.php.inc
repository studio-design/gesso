<?php

use Studio\Gesso\Coverage\OpenApiCoverageTracker;

const GLOBAL_HOOK = [OpenApiCoverageTracker::class, 'recordRequest'];

final class StaticTrackerHook
{
    public function __construct(public readonly mixed $callback = [OpenApiCoverageTracker::class, 'recordRequest']) {}

    public static function wrap(callable $callback): void {}
}

final class StaticTrackerWrapper
{
    public function __construct(callable $callback) {}
}

#[StaticTrackerHook([OpenApiCoverageTracker::class, 'recordResponse'])]
final class StaticTrackerConstants
{
    public const CLASS_HOOK = 'Studio\Gesso\Coverage\OpenApiCoverageTracker::getCovered';

    public array $property = [OpenApiCoverageTracker::class, 'computeCoverage'];

    public function __construct(
        StaticTrackerWrapper $wrapper = new StaticTrackerWrapper([OpenApiCoverageTracker::class, 'hasAnyCoverage']),
    ) {
        // Data, not a callable.
        $this->property = [OpenApiCoverageTracker::class, 'recordRequest'];
        strlen('Studio\Gesso\Coverage\OpenApiCoverageTracker::recordRequest');
        $isRecorder = $name === 'Studio\Gesso\Coverage\OpenApiCoverageTracker::recordRequest';
        // Could be either.
        $hooks = ['before' => [OpenApiCoverageTracker::class, 'recordRequest']];
    }
}

final class StaticTrackerProperty
{
    // PHP 8.5 accepts a first-class callable here, but still no arrow function.
    public mixed $firstClass = OpenApiCoverageTracker::recordRequest(...);

    /**
     * @param callable-string $callback
     *
     * @return callable-string
     */
    public function takesString(string $callback): string
    {
        $this->takesString('Studio\Gesso\Coverage\OpenApiCoverageTracker::getCovered');

        return 'Studio\Gesso\Coverage\OpenApiCoverageTracker::computeCoverage';
    }
}

// Not reported: neither names a removed method.
$fine = [OpenApiCoverageTracker::class, 'current'];
$alsoFine = 'OpenApiCoverageTracker::recordRequest() moved';
