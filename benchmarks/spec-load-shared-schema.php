<?php

declare(strict_types=1);

use Studio\Gesso\Spec\OpenApiSpecLoader;

require \dirname(__DIR__) . '/vendor/autoload.php';

// What a cold load costs when many operations use one schema (issue #1019).
// The fan-out and the width of the schema vary independently; `distinct` and
// `small` are the specs that have nothing to share. It only uses the public
// loader, so the same script measures any revision.
$asJson = \in_array('--json', $argv, true);
$argv = \array_values(\array_diff($argv, ['--json']));
$asJson && \ob_start();
$metrics = [];
$fanout = isset($argv[1]) ? \max(1, (int) $argv[1]) : 1000;
$width = isset($argv[2]) ? \max(2, (int) $argv[2]) : 128;
$rounds = 5;

$pet = static function (int $width, bool $empty = false, string $prefix = 'field'): array {
    $properties = ['id' => ['type' => 'integer', 'minimum' => 1], 'name' => ['type' => 'string', 'minLength' => 1]];
    for ($i = 2; $i < $width; $i++) {
        $properties["{$prefix}{$i}"] = ['type' => 'integer', 'minimum' => 1];
    }

    return ['type' => 'object', 'required' => ['id', 'name'], 'properties' => $properties + ($empty ? ['extension' => new stdClass()] : [])];
};
/** @param callable(int): array<string, mixed> $item */
$document = static function (int $fanout, callable $item, array $schemas = []): array {
    $paths = [];
    for ($i = 0; $i < $fanout; $i++) {
        $paths["/pets{$i}"] = ['get' => ['operationId' => "listPets{$i}", 'responses' => ['200' => [
            'description' => 'OK',
            'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => $item($i)]]],
        ]]]];
    }

    return ['openapi' => '3.0.3', 'info' => ['title' => 'bench', 'version' => '1'], 'paths' => $paths]
        + ($schemas === [] ? [] : ['components' => ['schemas' => $schemas]]);
};
$component = static fn(): array => ['$ref' => '#/components/schemas/Pet'];

$files = [
    'bundled' => $document($fanout, $component, ['Pet' => $pet($width)]),
    'split' => $document($fanout, static fn(): array => ['$ref' => './schemas/Pet.json']),
    'bundled-empty' => $document($fanout, $component, ['Pet' => $pet($width, true)]),
    'split-empty' => $document($fanout, static fn(): array => ['$ref' => './schemas/PetEmpty.json']),
    'distinct' => $document($fanout, static fn(int $i): array => $pet(8, prefix: "op{$i}_")),
    'small' => $document(5, $component, ['Pet' => $pet(2)]),
    'schemas/Pet' => $pet($width),
    'schemas/PetEmpty' => $pet($width, true),
];

$dir = \sys_get_temp_dir() . '/gesso-bench-' . \bin2hex(\random_bytes(6));
\mkdir("{$dir}/schemas", recursive: true);
foreach ($files as $name => $content) {
    \file_put_contents("{$dir}/{$name}.json", \json_encode($content, \JSON_THROW_ON_ERROR));
}
OpenApiSpecLoader::configure($dir);

// [label, loads per round]: one load of the small spec is too short to time.
$rows = [
    'bundled' => ["bundled, {$fanout} uses of {$width} properties", 1],
    'split' => ["split, {$fanout} uses of {$width} properties", 1],
    'bundled-empty' => ["bundled, {$fanout} uses of {$width} properties and a `{}`", 1],
    'split-empty' => ["split, {$fanout} uses of {$width} properties and a `{}`", 1],
    'distinct' => ["distinct, {$fanout} inline schemas of 8 properties", 1],
    'small' => ['small, 5 uses of 2 properties', 200],
];

\printf("Cold load, median of %d rounds, PHP %s\n\n", $rounds, \PHP_VERSION);
echo "| Spec | Time (ms) | Peak (MiB) | Retained (MiB) | Resolved paths |\n|---|---:|---:|---:|---|\n";

unset($files);
// Load the classes before the first row is timed.
OpenApiSpecLoader::load('split');

foreach ($rows as $name => [$label, $loads]) {
    $times = [];
    $peak = 0;
    $retained = 0;
    $digest = '';
    for ($round = 0; $round < $rounds; $round++) {
        OpenApiSpecLoader::clearCache();
        \gc_collect_cycles();
        $before = \memory_get_usage();
        \memory_reset_peak_usage();
        $start = \hrtime(true);
        $spec = OpenApiSpecLoader::load($name);
        for ($load = 1; $load < $loads; $load++) {
            unset($spec);
            OpenApiSpecLoader::clearCache();
            $spec = OpenApiSpecLoader::load($name);
        }
        $times[] = (\hrtime(true) - $start) / 1_000_000 / $loads;
        $peak = \memory_get_peak_usage() - $before;
        $retained = \memory_get_usage() - $before;
        // Bundled and split resolve to the same paths, so their digests must
        // agree, as must those of the revisions being compared.
        $digest = \substr(\hash('sha256', \serialize($spec['paths'])), 0, 12);
        unset($spec);
    }
    \sort($times);
    $metrics["{$name} (ms)"] = $times[\intdiv($rounds, 2)];
    $metrics["{$name} peak (bytes)"] = $peak;
    $metrics["{$name} retained (bytes)"] = $retained;
    \printf("| %s | %.2f | %.2f | %.2f | `%s` |\n", $label, $times[\intdiv($rounds, 2)], $peak / 1_048_576, $retained / 1_048_576, $digest);
}

\array_map(\unlink(...), [...\glob("{$dir}/schemas/*") ?: [], ...\glob("{$dir}/*.json") ?: []]);
\rmdir("{$dir}/schemas");
\rmdir($dir);
if ($asJson) {
    \ob_end_clean();
    echo \json_encode($metrics, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), "\n";
}
