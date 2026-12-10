<?php

declare(strict_types=1);

use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

require \dirname(__DIR__) . '/vendor/autoload.php';

// What recording schema branches (issue #742, `coverage.schema_branches`)
// adds to a validated response: the same bodies with recording off and on.
// "on" keeps one tracker across calls, as a test run does, so an outcome
// proven once is not proven again (steady state); "first" starts every call
// with an empty tracker, so every optional property and array is proven
// again. The "Wide" bodies omit N optional `minimum: 1` integers, so no
// candidate value is ever accepted: "skipped" declares no example, and the
// observer does not try a zero value `minimum` could reject; "bad example"
// declares `example: 0`, which is tried, and fails, on every call.
// It only uses the public validators, so on a revision without the feature it
// prints the "off" rows alone.
$asJson = \in_array('--json', $argv, true);
$argv = \array_values(\array_diff($argv, ['--json']));
$asJson && \ob_start();
$metrics = [];
$calls = isset($argv[1]) ? \max(1, (int) $argv[1]) : 1_000;
$rounds = 5;

$pet = [
    'type' => 'object',
    'required' => ['id', 'name'],
    'properties' => [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'name' => ['type' => 'string', 'minLength' => 1],
        'nickname' => ['type' => ['string', 'null']],
        'email' => ['type' => ['string', 'null'], 'format' => 'email'],
        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
        'owner' => [
            'type' => 'object',
            'required' => ['id'],
            'properties' => ['id' => ['type' => 'integer'], 'displayName' => ['type' => ['string', 'null']]],
        ],
    ],
];
$wide = static function (int $width, bool $badExample): array {
    $properties = ['id' => ['type' => 'integer']];
    for ($i = 0; $i < $width; $i++) {
        $properties["o{$i}"] = ['type' => 'integer', 'minimum' => 1] + ($badExample ? ['example' => 0] : []);
    }

    return ['type' => 'object', 'required' => ['id'], 'properties' => $properties];
};
$json = static fn(array $schema): array => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $schema]]]];

$dir = \sys_get_temp_dir() . '/gesso-bench-' . \bin2hex(\random_bytes(6));
\mkdir($dir);
\file_put_contents("{$dir}/bench.json", \json_encode([
    'openapi' => '3.1.0',
    'info' => ['title' => 'bench', 'version' => '1'],
    'paths' => [
        '/pet' => ['get' => ['responses' => $json(['$ref' => '#/components/schemas/Pet'])]],
        '/pets' => ['get' => ['responses' => $json(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Pet']])]],
    ],
    'components' => ['schemas' => ['Pet' => $pet]],
], \JSON_THROW_ON_ERROR));
$spec = \json_decode((string) \file_get_contents("{$dir}/bench.json"), true, flags: \JSON_THROW_ON_ERROR);
foreach ([10, 100] as $width) {
    foreach (['skipped' => false, 'bad' => true] as $variant => $badExample) {
        $name = "Wide{$width}{$variant}";
        $spec['components']['schemas'][$name] = $wide($width, $badExample);
        $spec['paths']["/{$name}"] = ['get' => ['responses' => $json(['$ref' => "#/components/schemas/{$name}"])]];
        $spec['paths']["/{$name}s"] = ['get' => ['responses' => $json(['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$name}"]])]];
    }
}
\file_put_contents("{$dir}/bench.json", \json_encode($spec, \JSON_THROW_ON_ERROR));
OpenApiSpecLoader::configure($dir);
OpenApiSpecLoader::load('bench');
\unlink("{$dir}/bench.json");
\rmdir($dir);

$strictRequired = new StrictRequiredTracker();
$strictRequired->setRecording(false);
StrictAdditionalPropertiesTracker::current()->setRecording(false);

$item = static fn(int $id): array => [
    'id' => $id,
    'name' => "Pet {$id}",
    'nickname' => $id % 2 === 0 ? null : 'Rex',
    'email' => null,
    'tags' => ['a', 'b'],
    'owner' => ['id' => 7, 'displayName' => 'Ada'],
];
$ids = static fn(int $id): array => ['id' => $id];
$scenarios = [
    'Single object (Pet)' => ['/pet', $item(1)],
    '100-item list (Pet)' => ['/pets', \array_map($item, \range(1, 100))],
];
foreach ([10, 100] as $width) {
    foreach (['skipped' => 'skipped', 'bad' => 'bad example'] as $variant => $label) {
        $scenarios["Single object, Wide{$width} {$label}"] = ["/Wide{$width}{$variant}", $ids(1)];
        $scenarios["100-item list, Wide{$width} {$label}"] = ["/Wide{$width}{$variant}s", \array_map($ids, \range(1, 100))];
    }
}

// The adapters build their validators per test case, so every call does too.
$run = static function (string $path, array $body) use ($strictRequired): void {
    if (!(new OpenApiResponseValidator($strictRequired))->validateWithoutRecording('bench', 'GET', $path, 200, $body, 'application/json')->isValid()) {
        throw new RuntimeException("The benchmark body for {$path} did not validate.");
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

$hasFeature = \class_exists(SchemaBranchTracker::class);
\printf("PHP %s, %d calls x %d rounds, median microseconds per call\n", \PHP_VERSION, $calls, $rounds);
$fresh = static function (): void {
    SchemaBranchTracker::resetCurrent();
    SchemaBranchTracker::current()->setRecording(true);
};
foreach ($scenarios as $label => [$path, $body]) {
    $modes = $hasFeature ? ['off' => false, 'on' => true, 'first' => true] : ['off' => false];
    foreach ($modes as $mode => $recording) {
        if ($hasFeature) {
            SchemaBranchTracker::resetCurrent();
            SchemaBranchTracker::current()->setRecording($recording);
        }
        $call = $mode === 'first'
            ? static function () use ($fresh, $run, $path, $body): void {
                $fresh();
                $run($path, $body);
            }
            : static fn() => $run($path, $body);
        $us = $median($call);
        $metrics["{$label}, {$mode} (µs)"] = $us;
        \printf("%-40s %-5s %10.1f\n", $label, $mode, $us);
    }
}
if ($asJson) {
    \ob_end_clean();
    echo \json_encode($metrics + ['process peak (bytes)' => \memory_get_peak_usage()], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), "\n";
}
