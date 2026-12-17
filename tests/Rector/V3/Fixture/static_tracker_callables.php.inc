<?php

use Studio\Gesso\Coverage\OpenApiCoverageTracker;

$firstClass = OpenApiCoverageTracker::recordRequest(...);
$array = [OpenApiCoverageTracker::class, 'recordResponse'];
$stringInArray = ['Studio\Gesso\Coverage\OpenApiCoverageTracker', 'hasAnyCoverage'];
$string = 'Studio\Gesso\Coverage\OpenApiCoverageTracker::getCovered';
$concatenated = OpenApiCoverageTracker::class . '::computeCoverage';

array_map([OpenApiCoverageTracker::class, 'computeCoverage'], ['front']);
array_map(array: ['front'], callback: [OpenApiCoverageTracker::class, 'computeCoverage']);
usort(callback: OpenApiCoverageTracker::hasAnyCoverage(...), array: $specs);
[OpenApiCoverageTracker::class, 'recordRequest']('front', 'GET', '/v1/pets');

final class StaticTrackerHooks
{
    public $untyped;

    public function recorder(): callable
    {
        $this->untyped = [OpenApiCoverageTracker::class, 'recordRequest'];

        return [OpenApiCoverageTracker::class, 'recordRequest'];
    }
}

?>
-----
<?php

use Studio\Gesso\Coverage\OpenApiCoverageTracker;

$firstClass = (static fn(mixed ...$args) => OpenApiCoverageTracker::current()->recordRequestOn(...$args));
$array = (static fn(mixed ...$args) => OpenApiCoverageTracker::current()->recordResponseOn(...$args));
$stringInArray = (static fn(mixed ...$args) => \Studio\Gesso\Coverage\OpenApiCoverageTracker::current()->hasAnyCoverageOn(...$args));
$string = (static fn(mixed ...$args) => \Studio\Gesso\Coverage\OpenApiCoverageTracker::current()->getCoveredOn(...$args));
$concatenated = (static fn(mixed ...$args) => OpenApiCoverageTracker::current()->computeCoverageOn(...$args));

array_map(static fn(mixed ...$args) => OpenApiCoverageTracker::current()->computeCoverageOn(...$args), ['front']);
array_map(array: ['front'], callback: static fn(mixed ...$args) => OpenApiCoverageTracker::current()->computeCoverageOn(...$args));
usort(callback: static fn(mixed ...$args) => OpenApiCoverageTracker::current()->hasAnyCoverageOn(...$args), array: $specs);
(static fn(mixed ...$args) => OpenApiCoverageTracker::current()->recordRequestOn(...$args))('front', 'GET', '/v1/pets');

final class StaticTrackerHooks
{
    public $untyped;

    public function recorder(): callable
    {
        $this->untyped = (static fn(mixed ...$args) => OpenApiCoverageTracker::current()->recordRequestOn(...$args));

        return static fn(mixed ...$args) => OpenApiCoverageTracker::current()->recordRequestOn(...$args);
    }
}

?>
