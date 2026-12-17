<?php

declare(strict_types=1);

use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Spec\OpenApiSpecLoader;

require \dirname(__DIR__) . '/vendor/autoload.php';

// What recording the spec digest (issue #1014, `coverage.spec_digest`) adds
// to a run: the digest is computed once per spec at the end of the run, from
// the spec the coverage report has already loaded (warm). The cold rows add
// the load for a worker whose loader cache was cleared, and show the load
// alone for scale. Same specs as benchmarks/spec-load-split.php.
$asJson = \in_array('--json', $argv, true);
$argv = \array_values(\array_diff($argv, ['--json']));
$asJson && \ob_start();
$metrics = [];
$resources = isset($argv[1]) ? \max(1, (int) $argv[1]) : 100;
$rounds = 5;

/**
 * @param callable(string): array{'$ref': string} $ref
 *
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
$build = static function (int $resources, callable $ref): array {
    $schemas = [
        'Owner' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer'], 'displayName' => ['type' => 'string']]],
        'Error' => ['type' => 'object', 'required' => ['code', 'message'], 'properties' => ['code' => ['type' => 'string'], 'message' => ['type' => 'string']]],
    ];
    $json = static fn(array $schema): array => ['content' => ['application/json' => ['schema' => $schema]]];
    $error = ['description' => 'Error'] + $json($ref('Error'));
    $paths = [];
    for ($i = 0; $i < $resources; $i++) {
        $schemas["Resource{$i}"] = [
            'type' => 'object',
            'required' => ['id', "name{$i}", 'status', 'createdAt'],
            'properties' => [
                'id' => ['type' => 'integer', 'minimum' => 1],
                "name{$i}" => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                'status' => ['type' => 'string', 'enum' => ['draft', 'active', 'archived']],
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                'email' => ['type' => ['string', 'null'], 'format' => 'email'],
                'score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20],
                'owner' => $ref('Owner'),
            ],
        ];
        $one = ['description' => 'OK'] + $json($ref("Resource{$i}"));
        $id = [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]];
        $paths["/v1/resource{$i}"] = [
            'get' => ['responses' => [
                '200' => ['description' => 'OK'] + $json(['type' => 'array', 'items' => $ref("Resource{$i}")]),
                'default' => $error,
            ]],
            'post' => ['requestBody' => ['required' => true] + $json($ref("Resource{$i}")), 'responses' => ['201' => $one, 'default' => $error]],
        ];
        $paths["/v1/resource{$i}/{id}"] = [
            'get' => ['parameters' => $id, 'responses' => ['200' => $one, 'default' => $error]],
            'put' => ['parameters' => $id, 'requestBody' => ['required' => true] + $json($ref("Resource{$i}")), 'responses' => ['200' => $one, 'default' => $error]],
            'delete' => ['parameters' => $id, 'responses' => ['204' => ['description' => 'No content'], 'default' => $error]],
        ];
    }

    return [$paths, $schemas];
};
$document = static fn(array $paths): array => ['openapi' => '3.1.0', 'info' => ['title' => 'bench', 'version' => '1'], 'paths' => $paths];

$dir = \sys_get_temp_dir() . '/gesso-bench-' . \bin2hex(\random_bytes(6));
\mkdir("{$dir}/schemas", recursive: true);

[$paths, $schemas] = $build($resources, static fn(string $name): array => ['$ref' => "#/components/schemas/{$name}"]);
$bundledBytes = \file_put_contents("{$dir}/bundled.json", \json_encode($document($paths) + ['components' => ['schemas' => $schemas]], \JSON_THROW_ON_ERROR));

// From the entry document a schema file is `./schemas/Name.json`; from another
// schema file it is `./Name.json`. Both name the same file.
[$paths] = $build($resources, static fn(string $name): array => ['$ref' => "./schemas/{$name}.json"]);
[, $schemas] = $build($resources, static fn(string $name): array => ['$ref' => "./{$name}.json"]);
\file_put_contents("{$dir}/split.json", \json_encode($document($paths), \JSON_THROW_ON_ERROR));
foreach ($schemas as $name => $schema) {
    \file_put_contents("{$dir}/schemas/{$name}.json", \json_encode($schema, \JSON_THROW_ON_ERROR));
}

OpenApiSpecLoader::configure($dir);

\printf(
    "%d resources (%d operations), median of %d rounds, PHP %s\n\n",
    $resources,
    $resources * 5,
    $rounds,
    \PHP_VERSION,
);
echo "| Layout | Load (ms) | Load + digest, cold (ms) | Digest, warm (ms) | Digest |\n|---|---:|---:|---:|---|\n";

$median = static function (array $times) use ($rounds): float {
    \sort($times);

    return $times[\intdiv($rounds, 2)];
};
foreach (['bundled', 'split'] as $name) {
    $load = $cold = $warm = [];
    $digest = null;
    for ($round = 0; $round < $rounds; $round++) {
        OpenApiSpecLoader::clearCache();
        \gc_collect_cycles();
        $start = \hrtime(true);
        OpenApiSpecLoader::load($name);
        $load[] = (\hrtime(true) - $start) / 1_000_000;

        OpenApiSpecLoader::clearCache();
        \gc_collect_cycles();
        $start = \hrtime(true);
        CoverageGateCommand::specDigest(OpenApiSpecLoader::load($name));
        $cold[] = (\hrtime(true) - $start) / 1_000_000;

        $spec = OpenApiSpecLoader::load($name);
        $start = \hrtime(true);
        $digest = CoverageGateCommand::specDigest($spec);
        $warm[] = (\hrtime(true) - $start) / 1_000_000;
    }
    $metrics["{$name} load (ms)"] = $median($load);
    $metrics["{$name} cold (ms)"] = $median($cold);
    $metrics["{$name} warm (ms)"] = $median($warm);
    // Both layouts resolve to the same tree, so the digests must agree.
    \printf("| %s | %.1f | %.1f | %.1f | `%s` |\n", $name, $median($load), $median($cold), $median($warm), (string) $digest);
}

\array_map(\unlink(...), \glob("{$dir}/schemas/*") ?: []);
\rmdir("{$dir}/schemas");
\unlink("{$dir}/bundled.json");
\unlink("{$dir}/split.json");
\rmdir($dir);
if ($asJson) {
    \ob_end_clean();
    echo \json_encode($metrics, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), "\n";
}
