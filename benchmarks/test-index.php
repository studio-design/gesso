<?php

declare(strict_types=1);

use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

require \dirname(__DIR__) . '/vendor/autoload.php';

// What recording the test index (issue #1015, `coverage.test_index`) adds to
// one validated response, recorded as `validate()` records it. "off" is the
// default; "on, same test" validates from one test over and over, the steady
// state of a suite; "on, new test" names a different test on every call
// after the response already holds the 20 kept tests, so every call adds one
// and drops one (the worst case). See docs/benchmarks/test-index.md.
$asJson = \in_array('--json', $argv, true);
$argv = \array_values(\array_diff($argv, ['--json']));
$asJson && \ob_start();
$metrics = [];
$calls = isset($argv[1]) ? \max(1, (int) $argv[1]) : 10_000;
$rounds = 5;

OpenApiSpecLoader::configure(\dirname(__DIR__) . '/tests/fixtures/specs');
OpenApiSpecLoader::load('test-index');
$strictRequired = new StrictRequiredTracker();
$strictRequired->setRecording(false);
$hasFeature = \class_exists(TestIndexTracker::class);

// The adapters build their validators per test case, so every call does too.
$run = static function () use ($strictRequired): void {
    if (!(new OpenApiResponseValidator($strictRequired))->validate('test-index', 'GET', '/pets', 200, DecodedBody::present(['id' => 1]), 'application/json')->isValid()) {
        throw new RuntimeException('The benchmark body did not validate.');
    }
};
$median = static function (callable $call) use ($calls, $rounds): float {
    $call();
    $samples = [];
    for ($round = 0; $round < $rounds; $round++) {
        $start = \hrtime(true);
        for ($i = 0; $i < $calls; $i++) {
            $call();
        }
        $samples[] = (\hrtime(true) - $start) / 1e3 / $calls;
    }
    \sort($samples);

    return $samples[\intdiv($rounds, 2)];
};

\printf("PHP %s, %d calls x %d rounds, median microseconds per call\n", \PHP_VERSION, $calls, $rounds);
$modes = $hasFeature ? ['off', 'on, same test', 'on, new test'] : ['off'];
foreach ($modes as $mode) {
    OpenApiCoverageTracker::resetCurrent();
    $call = $run;
    if ($hasFeature) {
        TestIndexTracker::resetCurrent();
        $tracker = TestIndexTracker::current();
        $tracker->setRecording($mode !== 'off');
        $tracker->enterTest('App\Tests\PetTest', 'test_pets', false);
        if ($mode === 'on, new test') {
            for ($i = 0; $i < TestIndexTracker::MAX_TESTS_PER_RESPONSE; $i++) {
                $tracker->enterTest("App\\Tests\\Pet{$i}Test", 'test_pets', false);
                $run();
            }
            $next = 0;
            $call = static function () use ($tracker, $run, &$next): void {
                $tracker->enterTest('App\Tests\New' . $next++ . 'Test', 'test_pets', false);
                $run();
            };
        }
    }
    $us = $median($call);
    $metrics["{$mode} (µs)"] = $us;
    \printf("%-15s %8.2f\n", $mode, $us);
}
if ($asJson) {
    \ob_end_clean();
    echo \json_encode($metrics + ['process peak (bytes)' => \memory_get_peak_usage()], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), "\n";
}
