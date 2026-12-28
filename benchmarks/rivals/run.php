<?php

declare(strict_types=1);

// Usage: php benchmarks/rivals/run.php [--quick] [--json]
// Validates the same messages with Gesso, league/openapi-psr7-validator,
// osteel/openapi-httpfoundation-testing and hotmeteor/spectator (issue #788).
// Prints the results for docs/benchmarks/other-validators.md, or every sample
// with --json.

require __DIR__ . '/documents.php';

[$rounds, $milliseconds, $tests] = in_array('--quick', $argv, true) ? [1, 10, 20] : [7, 100, 200];
// The large document needs more than the default.
ini_set('memory_limit', '-1');

foreach (['', '/laravel'] as $project) {
    if (!is_file(__DIR__ . "{$project}/vendor/autoload.php")) {
        fwrite(STDERR, "Run this first: composer install --working-dir=benchmarks/rivals{$project}\n");

        exit(1);
    }
}

// The children measure, so they get the settings that move the figures from here.
$settings = ['memory_limit', 'pcre.jit', 'opcache.enable_cli', 'opcache.jit'];
$settings = array_filter(array_combine($settings, array_map(ini_get(...), $settings)), is_string(...));
$php = static function (array $command, array $environment = []) use ($settings): string {
    foreach ($settings as $setting => $value) {
        array_unshift($command, '-d', "{$setting}={$value}");
    }
    $process = proc_open([PHP_BINARY, ...$command], [1 => ['pipe', 'w']], $pipes, __DIR__ . '/laravel', $environment + getenv());
    $output = stream_get_contents($pipes[1]);
    if (proc_close($process) !== 0) {
        fwrite(STDERR, $output);

        exit(1);
    }

    return $output;
};
$engine = static fn(string $name, string $document): string => $php(['../engine.php', $name, $document, (string) $milliseconds]);
$suite = static function (string $name, string $document) use ($php, $tests): string {
    $result = __DIR__ . '/cache/result.json';
    @unlink($result);
    $php([
        'vendor/bin/phpunit',
        '--no-configuration',
        '--bootstrap=vendor/autoload.php',
        '--cache-directory=../cache/phpunit',
        // The extension is a step of Gesso's setup; Spectator's is optional. With
        // the large document the extension's report throws, which PHPUnit counts
        // as a warning after the last test.
        ...($name === 'Gesso' ? ['--extension=Studio\Gesso\PHPUnit\OpenApiCoverageExtension', '--do-not-fail-on-phpunit-warning'] : []),
        "{$name}Test.php",
    ], [
        'RIVALS_DOCUMENT' => $document,
        'RIVALS_RESULT' => $result,
        'RIVALS_TESTS' => (string) $tests,
        'SPEC_PATH' => __DIR__ . '/cache',
    ]);

    return file_get_contents($result);
};

$load = static fn(): string => vsprintf('%.1f, %.1f, %.1f', sys_getloadavg());
$loadBefore = $load();
$documents = writeDocuments(__DIR__ . '/cache');
$samples = [];
for ($round = 0; $round < $rounds; $round++) {
    fprintf(STDERR, "Round %d of %d\n", $round + 1, $rounds);
    foreach (array_keys($documents) as $document) {
        foreach (['psr7' => [$engine, ['gesso', 'league', 'osteel']], 'laravel' => [$suite, ['Baseline', 'Gesso', 'Spectator']]] as $part => [$measure, $names]) {
            // Another one goes first in each round.
            foreach ([...array_slice($names, $round % 3), ...array_slice($names, 0, $round % 3)] as $name) {
                foreach (json_decode($measure($name, $document), true, flags: JSON_THROW_ON_ERROR) as $figure => $value) {
                    $samples[$part][$document][$name][$figure][] = $value;
                }
            }
        }
    }
}

$shell = static fn(string $command): string => trim((string) shell_exec("{$command} 2>/dev/null")) ?: 'unknown';
$versions = static function (string $project, string ...$packages): string {
    $installed = (require __DIR__ . "{$project}/vendor/composer/installed.php")['versions'];

    return implode(', ', array_map(static fn(string $package): string => "`{$package}` {$installed[$package]['pretty_version']}", $packages));
};
$conditions = [
    'Date' => date('Y-m-d'),
    'Machine' => $shell(PHP_OS_FAMILY === 'Darwin' ? 'sysctl -n machdep.cpu.brand_string' : "sed -n 's/^model name[^:]*: //p' /proc/cpuinfo | head -n 1") . ', ' . $shell('getconf _NPROCESSORS_ONLN') . ' cores, ' . php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
    'Load average' => "{$loadBefore} before the run, {$load()} after it",
    'PHP' => PHP_VERSION . ', ' . implode(', ', array_map(static fn(string $setting): string => "`{$setting}={$settings[$setting]}`", array_keys($settings))),
    'Gesso' => $shell('git -C ' . escapeshellarg(__DIR__) . ' describe --tags --always --dirty'),
    'Without a framework' => $versions('', 'league/openapi-psr7-validator', 'devizzent/cebe-php-openapi', 'osteel/openapi-httpfoundation-testing', 'opis/json-schema'),
    'In Laravel' => $versions('/laravel', 'hotmeteor/spectator', 'cebe/php-openapi', 'opis/json-schema', 'laravel/framework', 'orchestra/testbench', 'phpunit/phpunit'),
    'Documents' => implode(', ', array_map(
        static fn(string $name, array $size): string => sprintf('%s with %s operations in %s KiB', $name, number_format($size['operations']), number_format($size['bytes'] / 1024)),
        array_keys($documents),
        $documents,
    )),
    'Medians' => "of {$rounds} rounds, {$tests} tests in a Laravel suite",
];

if (in_array('--json', $argv, true)) {
    echo json(['conditions' => $conditions, 'samples' => $samples]), "\n";

    exit;
}

$median = static function (array $values): float {
    sort($values);

    return (float) $values[intdiv(count($values), 2)];
};
$value = static fn(string $part, string $figure, int $decimals, int $unit = 1): Closure => static fn(string $document, string $name): string => number_format($median($samples[$part][$document][$name][$figure]) / $unit, $decimals);
// What a suite adds to the one without validation that ran in the same round.
$added = static fn(string $figure, int $decimals): Closure => static fn(string $document, string $name): string => $name === 'Baseline'
    ? $value('laravel', $figure, $decimals)($document, $name)
    : sprintf("%+.{$decimals}f", $median(array_map(static fn(float $with, float $without): float => $with - $without, $samples['laravel'][$document][$name][$figure], $samples['laravel'][$document]['Baseline'][$figure])));
$table = static function (string $title, array $columns, array $rows) use ($documents): void {
    echo "\n### {$title}\n\n| Document | | ", implode(' | ', $columns), " |\n|---|---|---:|---:|---:|\n";
    foreach (array_keys($documents) as $document) {
        foreach ($rows as $label => $cell) {
            echo "| {$document} | {$label} | ", implode(' | ', array_map(static fn(string $name): string => $cell($document, $name), array_keys($columns))), " |\n";
        }
    }
};

foreach ($conditions as $name => $text) {
    echo "- {$name}: {$text}\n";
}
$engines = ['gesso' => 'Gesso', 'league' => 'league', 'osteel' => 'osteel'];
$table('Time per validation', $engines, [
    'response with one object (µs)' => $value('psr7', 'object', 0),
    'response with 100 objects (µs)' => $value('psr7', 'list', 0),
    'request (µs)' => $value('psr7', 'request', 0),
]);
$table('First verdict in a new process', $engines, [
    'time (ms)' => $value('psr7', 'first', 1),
    'peak memory (MiB)' => $value('psr7', 'peak', 1, 1_048_576),
]);
$table('In Laravel', ['Baseline' => 'No validation', 'Gesso' => 'Gesso', 'Spectator' => 'Spectator'], [
    'time per test (ms)' => $added('test', 2),
    'time once per run (ms)' => $added('once', 0),
    'peak memory (MiB)' => $value('laravel', 'peak', 1, 1_048_576),
]);
