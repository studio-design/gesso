<?php

declare(strict_types=1);

use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Symfony\HttpFoundationBody;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

require dirname(__DIR__) . '/vendor/autoload.php';

// The time and the extra memory of validating a JSON body that json_decode()
// already left in the shape opis reads, next to a legacy associative body that
// must be converted first (issue #1009). Large bodies report the validation
// alone; small bodies are timed with their decode, as an adapter runs them. The
// memory is always that of the validation, on top of the decoded body. Each row
// runs in a process of its own. See docs/benchmarks/body-borrow.md.
$asJson = in_array('--json', $argv, true);
$argv = array_values(array_diff($argv, ['--json']));
$asJson && ob_start();
$items = isset($argv[1]) ? max(1, (int) $argv[1]) : 50_000;
$iterations = isset($argv[2]) ? max(1, (int) $argv[2]) : 3_000;
$rounds = 5;

$json = static fn(int $count): string => '{"nickname":"x","items":[' . implode(',', array_fill(0, $count, '{"role":"member"}')) . ']}';
$decoders = [
    'fromJsonValue()' => static fn(string $raw): DecodedBody => DecodedBody::fromJsonValue(json_decode($raw, false, flags: JSON_THROW_ON_ERROR)),
    'adapter' => static fn(string $raw): DecodedBody => HttpFoundationBody::json($raw, 'application/json'),
    'associative' => static fn(string $raw): DecodedBody => DecodedBody::present(json_decode($raw, true, flags: JSON_THROW_ON_ERROR)),
];

if (($argv[3] ?? null) === null) {
    $metrics = [];
    printf("median of %d rounds, %d calls per small round, PHP %s\n\n", $rounds, $iterations, PHP_VERSION);
    echo "| Items | Body | Kind | Time | Additional peak (KiB) |\n|---:|---|---|---:|---:|\n";
    foreach ([[$items, 'large'], [max(1, intdiv($items * 2, 5)), 'large'], [10, 'small'], [1, 'small']] as [$count, $size]) {
        foreach (array_keys($decoders) as $decoder) {
            foreach (['request', 'response'] as $kind) {
                $command = [PHP_BINARY, '-d', 'memory_limit=' . ini_get('memory_limit'), __FILE__, $items, $iterations, "{$count}|{$size}|{$decoder}|{$kind}"];
                $out = trim((string) shell_exec(implode(' ', array_map(static fn(int|string $part): string => escapeshellarg((string) $part), $command))));
                [$time, $peak] = explode(' ', $out) + [1 => ''];
                if (!is_numeric($time) || !is_numeric($peak)) {
                    fwrite(STDERR, "{$count} {$decoder} {$kind}: {$out}\n");

                    exit(1);
                }
                $unit = $size === 'large' ? 'ms' : 'µs';
                printf("| %d | %s | %s | %.2f %s | %.1f |\n", $count, $decoder, $kind, $time, $unit, $peak / 1_024);
                $metrics["{$count} items, {$decoder}, {$kind} ({$unit})"] = (float) $time;
                $metrics["{$count} items, {$decoder}, {$kind} additional peak (bytes)"] = (int) $peak;
            }
        }
    }

    if ($asJson) {
        ob_end_clean();
        echo json_encode($metrics, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
    }

    exit(0);
}

[$count, $size, $decoder, $kind] = explode('|', $argv[3]);
$decode = $decoders[$decoder];
OpenApiSpecLoader::configure(dirname(__DIR__) . '/tests/fixtures/specs');
// The strict trackers walk the body on their own; only the validation is measured.
$strictRequired = new StrictRequiredTracker();
$strictRequired->setRecording(false);
StrictAdditionalPropertiesTracker::current()->setRecording(false);
$requests = new OpenApiRequestValidator();
$responses = new OpenApiResponseValidator($strictRequired);
$validate = $kind === 'request'
    ? static fn(DecodedBody $body) => $requests->validate('body-defaults', 'POST', '/profiles', [], [], $body, 'application/json')
    : static fn(DecodedBody $body) => $responses->validate('body-defaults', 'POST', '/profiles', 200, $body, 'application/json');
$check = static function (DecodedBody $body) use ($validate): void {
    $result = $validate($body);
    if ($result->outcome() !== OpenApiValidationOutcome::Success) {
        fwrite(STDERR, $result->outcome()->name . ': ' . ($result->skipReason() ?? $result->errorMessage()) . "\n");

        exit(1);
    }
};

// Parse the schema before anything is measured.
$check($decode($json(1)));
$raw = $json((int) $count);
$body = $decode($raw);
$samples = [];
$peak = 0;
for ($round = 0; $round < $rounds; $round++) {
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $start = hrtime(true);
    $check($body);
    $samples[] = (hrtime(true) - $start) / 1_000_000;
    $peak = max($peak, memory_get_peak_usage() - $before);
}
if (json_encode($body->value, JSON_THROW_ON_ERROR) !== $raw) {
    fwrite(STDERR, "validation changed the body\n");

    exit(1);
}
if ($size === 'small') {
    // One call is too short to time.
    $samples = [];
    for ($round = 0; $round < $rounds; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            $validate($decode($raw));
        }
        $samples[] = (hrtime(true) - $start) / $iterations / 1_000;
    }
}
sort($samples);
printf("%.4f %d\n", $samples[intdiv($rounds, 2)], $peak);
