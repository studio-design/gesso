#!/usr/bin/env php
<?php

declare(strict_types=1);

// Runs every benchmarks/*.php of the head tree on the base tree and on the
// head tree, interleaved, and prints a Markdown table of the medians (issue
// #945). Each script is run with `--json`, which prints one flat object of
// metric => number, lower is better; a key ending in `(bytes)` is memory, in
// `(count)` a count, anything else is time. The workflow copies the head's scripts into the base
// tree, so a script that relies on code the base lacks fails there and shows
// as n/a; a failure on the head fails the job.

// Smaller than each script's defaults, so one pass of all of them takes about
// 30 seconds on ubuntu-latest. Scripts not listed run with their defaults.
const CI_ARGS = [
    'body-borrow' => ['10000', '300'],
    'fuzz-value-checks' => ['10', '10'],
    'path-matcher-reuse' => ['276', '200'],
    'schema-branches' => ['20', '2'],
    'schema-dialect-pipeline' => ['2000'],
    'schema-location-cache' => ['100', '200'],
    'sequential-item-streams' => ['1000'],
    'shared-schema-cache' => ['100', '200'],
    'spec-load-shared-schema' => ['400', '128'],
    'spec-load-yaml' => ['1000', '3'],
    'test-index' => ['2000'],
];

// The one metric that fails the job: the peak memory of each validate-response
// row, held to the ±1% of design note §7.7. Time is reported, never gated.
// null turns the gate off.
// Null spread (unchanged code against itself, 10 runs of 3 pairs on
// ubuntu-latest, https://github.com/studio-design/gesso/actions/runs/52907183922):
// every memory row 0.00%, time up to 22.27%.
const GATE_SCRIPT = 'validate-response';
const GATE_SUFFIX = 'peak (bytes)';
const GATE_PERCENT = 1.0;

$arguments = array_slice($argv, 1);
$pairs = 5;
$dirs = [];
foreach ($arguments as $argument) {
    if (preg_match('/^--pairs=(\d+)$/', $argument, $match) === 1) {
        $pairs = max(1, (int) $match[1]);
    } else {
        $dirs[] = $argument;
    }
}
$dirs = array_map(realpath(...), $dirs);
if (count($dirs) !== 2 || !is_string($dirs[0]) || !is_string($dirs[1])) {
    fwrite(STDERR, "Usage: php scripts/compare-benchmarks.php <baseDir> <headDir> [--pairs=5]\n");
    exit(2);
}
[$baseDir, $headDir] = $dirs;

/**
 * @return array{0: ?array<string, float>, 1: string}
 */
$run = static function (string $dir, string $script): array {
    $process = proc_open(
        [PHP_BINARY, "{$dir}/benchmarks/{$script}.php", ...(CI_ARGS[$script] ?? []), '--json'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $dir,
    );
    if (!is_resource($process)) {
        return [null, 'could not start'];
    }
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $metrics = json_decode(trim($stdout), true);
    if ($status !== 0 || !is_array($metrics) || $metrics === [] || array_filter($metrics, static fn($v) => !is_int($v) && !is_float($v)) !== []) {
        return [null, "exit {$status}\n{$stdout}{$stderr}"];
    }

    return [array_map(floatval(...), $metrics), ''];
};

$scripts = array_map(static fn(string $path): string => basename($path, '.php'), glob("{$headDir}/benchmarks/*.php") ?: []);
$samples = [];
$baseFailed = [];
$start = hrtime(true);
for ($pair = 1; $pair <= $pairs; $pair++) {
    foreach ($scripts as $script) {
        foreach ($pair % 2 === 1 ? ['base', 'head'] : ['head', 'base'] as $side) {
            if ($side === 'base' && isset($baseFailed[$script])) {
                continue;
            }
            $t = hrtime(true);
            [$metrics, $error] = $run($side === 'base' ? $baseDir : $headDir, $script);
            fprintf(STDERR, "pair %d %s %s: %.1f s\n", $pair, $side, $script, (hrtime(true) - $t) / 1e9);
            if ($metrics === null && $side === 'head') {
                fwrite(STDERR, "::error::benchmarks/{$script}.php failed on the head: {$error}\n");
                exit(1);
            }
            if ($metrics === null) {
                // The gate cannot judge this PR: say so where it is seen.
                $level = $script === GATE_SCRIPT ? '::warning::' : '';
                fwrite(STDERR, "{$level}benchmarks/{$script}.php failed on the base, so it is not compared: {$error}\n");
                $baseFailed[$script] = true;
                unset($samples[$script]['base']);

                continue;
            }
            foreach ($metrics as $name => $value) {
                $samples[$script][$side][$name][] = $value;
            }
        }
    }
}
fprintf(STDERR, "%d pairs in %.1f s\n", $pairs, (hrtime(true) - $start) / 1e9);

$median = static function (array $values): float {
    sort($values);
    $middle = intdiv(count($values), 2);

    return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
};
$format = static function (float $value, string $name): string {
    if (str_ends_with($name, '(bytes)')) {
        return sprintf('%.2f MiB', $value / 1_048_576);
    }
    $decimals = $value === 0.0 ? 0 : max(0, 2 - (int) floor(log10(abs($value))));

    return number_format($value, $decimals, '.', '');
};
$sha = static fn(string $dir): string => trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' rev-parse --short HEAD 2>/dev/null')) ?: 'unknown';

printf(
    "## Benchmarks: base `%s` vs head `%s`\n\nPHP %s, median of %d interleaved runs per side, `pcre.jit=%s`, `opcache.enable_cli=%s`.\n",
    $sha($baseDir),
    $sha($headDir),
    PHP_VERSION,
    $pairs,
    ini_get('pcre.jit'),
    ini_get('opcache.enable_cli'),
);

$deltas = [];
$gateFailures = [];
foreach ($scripts as $script) {
    printf("\n### %s\n\n", $script);
    if (isset($baseFailed[$script])) {
        echo $script === GATE_SCRIPT
            ? "n/a (failed on base): the peak-memory gate did not run for this pull request.\n\n"
            : "n/a (failed on base)\n\n";
    }
    echo "| Metric | Base | Head | Δ |\n|---|---:|---:|---:|\n";
    $base = $samples[$script]['base'] ?? [];
    $head = $samples[$script]['head'] ?? [];
    foreach (array_keys($head + $base) as $name) {
        $baseValue = isset($base[$name]) ? $median($base[$name]) : null;
        $headValue = isset($head[$name]) ? $median($head[$name]) : null;
        if ($baseValue === null || $headValue === null) {
            $delta = isset($baseFailed[$script]) ? 'n/a' : ($baseValue === null ? 'new' : 'removed');
        } elseif ($baseValue == 0) {
            $delta = $headValue == 0 ? '+0.00%' : 'n/a';
        } else {
            $percent = ($headValue - $baseValue) / $baseValue * 100;
            $deltas["{$script}: {$name}"] = round($percent, 4);
            $delta = sprintf('%+.2f%%', $percent);
            if (GATE_PERCENT !== null && $script === GATE_SCRIPT && str_ends_with($name, GATE_SUFFIX) && $percent > GATE_PERCENT) {
                $gateFailures[] = "{$script}: {$name} {$delta}";
                $delta = "**{$delta}**";
            }
        }
        printf(
            "| %s | %s | %s | %s |\n",
            str_ends_with($name, '(bytes)') ? substr($name, 0, -7) . '(MiB)' : $name,
            $baseValue === null ? '—' : $format($baseValue, $name),
            $headValue === null ? '—' : $format($headValue, $name),
            $delta,
        );
    }
}

printf(
    "\nOnly `%s` rows ending in `%s` fail the job, above %s. Time and the other memory rows are informational.\n",
    GATE_SCRIPT,
    GATE_SUFFIX,
    GATE_PERCENT === null ? 'nothing (gate off)' : sprintf('+%.1f%%', GATE_PERCENT),
);
fwrite(STDERR, 'BENCH_DELTAS ' . json_encode((object) $deltas, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n");

foreach ($gateFailures as $failure) {
    echo "\n**Gate failed:** {$failure}\n";
    fwrite(STDERR, "::error::Peak memory grew past +" . GATE_PERCENT . "%: {$failure}\n");
}

exit($gateFailures === [] ? 0 : 1);
