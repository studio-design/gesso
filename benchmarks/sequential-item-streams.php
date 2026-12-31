<?php

declare(strict_types=1);

use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\Spec\OpenApiSpecLoader;

require \dirname(__DIR__) . '/vendor/autoload.php';

// The extra peak memory and the time of validating one OpenAPI 3.2 sequential
// body against its `itemSchema` (issue #1008). Each row runs in a process of
// its own. It only uses the public validators, so the same script measures any
// revision. See docs/benchmarks/sequential-item-streams.md.
$asJson = \in_array('--json', $argv, true);
$argv = \array_values(\array_diff($argv, ['--json']));
$asJson && \ob_start();
$metrics = [];
$maxRecords = isset($argv[1]) ? \max(1, (int) $argv[1]) : 100_000;
$rounds = 5;

// Media type, small record, 1 MiB record template, required member.
$formats = [
    'ndjson' => ['application/x-ndjson', "{\"id\":1}\n", "{\"id\":1,\"pad\":\"%s\"}\n", 'id'],
    'json-seq' => ['application/json-seq', "\x1E{\"id\":1}\n", "\x1E{\"id\":1,\"pad\":\"%s\"}\n", 'id'],
    'sse' => ['text/event-stream', "data: hello\n\n", "data: %s\n\n", 'data'],
];

if (($argv[2] ?? null) === null) {
    \printf("Median of %d rounds, PHP %s\n\n", $rounds, \PHP_VERSION);
    echo "| Kind | Format | Body | Records | µs per call | Extra peak (MiB) |\n|---|---|---|---:|---:|---:|\n";
    foreach (['request', 'response'] as $kind) {
        foreach (\array_keys($formats) as $format) {
            foreach ([['items', 1], ['items', 10], ['items', 1_000], ['items', 10_000], ['items', 100_000], ['1 MiB record first', 1_000], ['sibling schema', 10_000]] as [$body, $records]) {
                if ($records > $maxRecords) {
                    continue;
                }
                $row = "{$kind}|{$format}|{$body}|{$records}";
                $out = \shell_exec(\escapeshellarg(\PHP_BINARY) . ' -d memory_limit=1G ' . \escapeshellarg(__FILE__) . " {$maxRecords} " . \escapeshellarg($row));
                [$us, $peak] = \explode(' ', \trim((string) $out)) + [1 => ''];
                if (!\is_numeric($us) || !\is_numeric($peak)) {
                    \fwrite(\STDERR, "{$row}: {$out}\n");

                    exit(1);
                }
                \printf("| %s | %s | %s | %d | %.1f | %.3f |\n", $kind, $format, $body, $records, $us, $peak / 1_048_576);
                $metrics["{$kind}, {$format}, {$body}, {$records} (µs)"] = (float) $us;
                $metrics["{$kind}, {$format}, {$body}, {$records} extra peak (bytes)"] = (int) $peak;
            }
        }
    }

    if ($asJson) {
        \ob_end_clean();
        echo \json_encode($metrics, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), "\n";
    }

    exit(0);
}

[$kind, $format, $body, $records] = \explode('|', $argv[2]);
$records = (int) $records;
[$type, $small, $large, $required] = $formats[$format];
$content = [$type => ($body === 'sibling schema' ? ['schema' => ['type' => 'array']] : [])
    + ['itemSchema' => ['type' => 'object', 'required' => [$required]]]];

$dir = \sys_get_temp_dir() . '/gesso-bench-' . \bin2hex(\random_bytes(6));
\mkdir($dir);
\file_put_contents("{$dir}/bench.json", \json_encode([
    'openapi' => '3.2.0',
    'info' => ['title' => 'bench', 'version' => '1'],
    'paths' => ['/log' => [
        'get' => ['responses' => ['200' => ['description' => 'OK', 'content' => $content]]],
        'post' => ['requestBody' => ['required' => true, 'content' => $content], 'responses' => ['204' => ['description' => 'OK']]],
    ]],
], \JSON_THROW_ON_ERROR));
OpenApiSpecLoader::configure($dir);
OpenApiSpecLoader::load('bench');
\unlink("{$dir}/bench.json");
\rmdir($dir);

$request = new OpenApiRequestValidator();
$response = new OpenApiResponseValidator();
$validate = $kind === 'request'
    ? static fn(string $raw) => $request->validateWithoutRecording('bench', 'POST', '/log', [], [], DecodedBody::fromLegacy($raw), $type)
    : static fn(string $raw) => $response->validateWithoutRecording('bench', 'GET', '/log', 200, DecodedBody::fromLegacy($raw), $type);
$mustPass = static function (string $raw) use ($validate): void {
    $result = $validate($raw);
    if ($result->outcome() !== OpenApiValidationOutcome::Success) {
        \fwrite(\STDERR, $result->outcome()->name . ': ' . ($result->skipReason() ?? $result->errorMessage()) . "\n");

        exit(1);
    }
};

// Parses and caches the schema, so the peak below is the body's own.
$mustPass($small);
$raw = ($body === '1 MiB record first' ? \sprintf($large, \str_repeat('x', 1 << 20)) : '') . \str_repeat($small, $records);
\gc_collect_cycles();
$before = \memory_get_usage();
\memory_reset_peak_usage();
$mustPass($raw);
$peak = \memory_get_peak_usage() - $before;

// A round validates 20,000 records, or 2,000 with the argument CI gives (1,000).
$calls = \max(1, \intdiv(\min(20_000, 2 * $maxRecords), $records));
$samples = [];
for ($round = 0; $round < $rounds; $round++) {
    $start = \hrtime(true);
    for ($k = 0; $k < $calls; $k++) {
        $validate($raw);
    }
    $samples[] = (\hrtime(true) - $start) / $calls / 1_000;
}
\sort($samples);
\printf("%.3f %d\n", $samples[\intdiv($rounds, 2)], $peak);
