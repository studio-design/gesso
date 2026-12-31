<?php

declare(strict_types=1);

// Loading a large YAML spec without the cache of decoded documents (issue
// #1215), on the run that fills it, and on the runs after that.
//
//   php benchmarks/spec-load-yaml.php [operations] [iterations] [--json]

use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\Spec\OpenApiSpecLoader;

require __DIR__ . '/../vendor/autoload.php';

$json = in_array('--json', $argv, true);
$args = array_values(array_filter(array_slice($argv, 1), static fn(string $arg): bool => $arg !== '--json'));
$operations = max(1, (int) ($args[0] ?? 2000));
$iterations = max(1, (int) ($args[1] ?? 5));

$root = sys_get_temp_dir() . '/gesso-bench-yaml-' . bin2hex(random_bytes(6));
mkdir($root, 0o700);
$yaml = "openapi: 3.1.0\ninfo: {title: benchmark, version: '1'}\npaths:\n";
for ($i = 0; $i < $operations; $i++) {
    $yaml .= "  /things-{$i}/{id}:\n    get:\n      operationId: getThing{$i}\n      parameters:\n"
        . "        - {name: id, in: path, required: true, schema: {type: integer}}\n      responses:\n        '200':\n"
        . "          description: One thing\n          content:\n            application/json:\n              schema:\n"
        . "                type: object\n                required: [id, name]\n                properties:\n"
        . "                  id: {type: integer}\n                  name: {type: string, minLength: 1}\n";
}
file_put_contents($root . '/api.yaml', $yaml);

$load = static function () use ($root): float {
    OpenApiSpecLoader::reset();
    OpenApiSpecLoader::configure($root);
    $start = hrtime(true);
    OpenApiSpecLoader::load('api');

    return (hrtime(true) - $start) / 1e6;
};
$clear = static function () use ($root): void {
    foreach (glob($root . '/*/*') ?: [] as $file) {
        unlink($file);
    }
};

$times = ['off' => [], 'first' => [], 'cached' => []];
for ($i = 0; $i < $iterations; $i++) {
    YamlDocumentCache::configure(false);
    $times['off'][] = $load();
    YamlDocumentCache::configure(true, $root);
    $clear();
    $times['first'][] = $load();
    $times['cached'][] = $load();
}
$clear();
array_map(rmdir(...), glob($root . '/*', GLOB_ONLYDIR) ?: []);
unlink($root . '/api.yaml');
rmdir($root);

$metrics = [];
foreach ($times as $name => $values) {
    sort($values);
    $metrics["{$name} (ms)"] = round($values[intdiv(count($values), 2)], 2);
}
if ($json) {
    echo json_encode($metrics, JSON_THROW_ON_ERROR), "\n";
    exit(0);
}
printf("%d operations, %.1f MB of YAML\n", $operations, strlen($yaml) / 1e6);
foreach ($metrics as $name => $value) {
    printf("%-14s %8.2f\n", $name, $value);
}
