<?php

declare(strict_types=1);

use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\DiscriminatorContext;

require \dirname(__DIR__) . '/vendor/autoload.php';

// What a large document costs to load and to lower (issue #1142): component
// schemas that refer to each other six levels deep, `allOf` subtypes of a base
// with a `discriminator`, and operations that go through component responses
// and request bodies. Nothing in it is recursive, so the same script measures
// revisions that refuse recursion. The argument is the number of schemas per
// level.
$asJson = \in_array('--json', $argv, true);
$argv = \array_values(\array_diff($argv, ['--json']));
$asJson && \ob_start();
$metrics = [];
$width = isset($argv[1]) ? \max(1, (int) $argv[1]) : 50;
$levels = 6;
$bases = 5;
$rounds = 5;

$ref = static fn(string $name, string $section = 'schemas'): array => ['$ref' => "#/components/{$section}/{$name}"];
$scalars = [
    'id' => ['type' => 'integer', 'minimum' => 1, 'readOnly' => true],
    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120, 'description' => 'Display name'],
    'status' => ['type' => 'string', 'enum' => ['draft', 'active', 'archived']],
    'createdAt' => ['type' => 'string', 'format' => 'date-time', 'readOnly' => true],
    'email' => ['type' => 'string', 'format' => 'email', 'nullable' => true],
    'secret' => ['type' => 'string', 'writeOnly' => true],
    'score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'exclusiveMaximum' => true],
    'labels' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'x-internal' => true],
];

$schemas = [];
for ($base = 0; $base < $bases; $base++) {
    $mapping = [];
    foreach (['circle', 'square', 'triangle', 'polygon'] as $kind) {
        $schemas["Shape{$base}{$kind}"] = ['allOf' => [
            $ref("Shape{$base}"),
            ['type' => 'object', 'required' => ["{$kind}Size"], 'properties' => ["{$kind}Size" => ['type' => 'integer'], 'note' => $scalars['name']]],
        ]];
        $mapping[$kind] = "#/components/schemas/Shape{$base}{$kind}";
    }
    $schemas["Shape{$base}"] = [
        'type' => 'object',
        'required' => ['kind'],
        'properties' => ['kind' => ['type' => 'string']],
        'discriminator' => ['propertyName' => 'kind', 'mapping' => $mapping],
    ];
}

$responses = [];
$requestBodies = [];
$paths = [];
for ($level = $levels - 1; $level >= 0; $level--) {
    for ($i = 0; $i < $width; $i++) {
        $name = "Level{$level}Item{$i}";
        $properties = $scalars;
        if ($level < $levels - 1) {
            $properties['child'] = $ref(\sprintf('Level%dItem%d', $level + 1, $i));
            $properties['children'] = ['type' => 'array', 'items' => $ref(\sprintf('Level%dItem%d', $level + 1, ($i + 1) % $width))];
        }
        // One level only: every use lowers the base into all of its subtypes.
        if ($level === 2) {
            $properties['shape'] = $ref('Shape' . ($i % $bases));
        }
        $schemas[$name] = ['type' => 'object', 'required' => ['id', 'name'], 'properties' => $properties];

        $content = ['content' => ['application/json' => ['schema' => $ref($name)]]];
        $responses[$name] = ['description' => 'OK'] + $content;
        $requestBodies[$name] = ['required' => true] + $content;
        $paths["/level{$level}/item{$i}"] = [
            'get' => ['responses' => ['200' => $ref($name, 'responses')]],
            'post' => ['requestBody' => $ref($name, 'requestBodies'), 'responses' => ['201' => $ref($name, 'responses')]],
        ];
    }
}

$json = \json_encode([
    'openapi' => '3.0.3',
    'info' => ['title' => 'bench', 'version' => '1'],
    'paths' => $paths,
    'components' => ['schemas' => $schemas, 'responses' => $responses, 'requestBodies' => $requestBodies],
], \JSON_THROW_ON_ERROR);
$dir = \sys_get_temp_dir() . '/gesso-bench-' . \bin2hex(\random_bytes(6));
\mkdir($dir);
\file_put_contents("{$dir}/large.json", $json);
OpenApiSpecLoader::configure($dir);

/**
 * @param array<string, mixed> $spec
 *
 * @return iterable<array<string, mixed>>
 */
$bodies = static function (array $spec, SchemaContext $context): iterable {
    foreach ($spec['paths'] as $operations) {
        foreach ($operations as $operation) {
            $holders = $context === SchemaContext::Response
                ? $operation['responses']
                : (isset($operation['requestBody']) ? [$operation['requestBody']] : []);
            foreach ($holders as $holder) {
                yield $holder['content']['application/json']['schema'];
            }
        }
    }
};
$convert = static fn(array $schema, array $spec, SchemaContext $context): array
    => OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, $context, new DiscriminatorContext($spec, true));
$contexts = ['convert responses' => SchemaContext::Response, 'convert requests' => SchemaContext::Request];

// Load the classes before the first round is timed.
$spec = OpenApiSpecLoader::load('large');
foreach ($contexts as $context) {
    foreach ($bodies($spec, $context) as $schema) {
        $convert($schema, $spec, $context);

        break;
    }
}

$samples = [];
for ($round = 0; $round < $rounds; $round++) {
    unset($spec);
    OpenApiSpecLoader::clearCache();
    \gc_collect_cycles();
    $start = \hrtime(true);
    $spec = OpenApiSpecLoader::load('large');
    $samples['load'][] = (\hrtime(true) - $start) / 1_000_000;

    foreach ($contexts as $name => $context) {
        $start = \hrtime(true);
        foreach ($bodies($spec, $context) as $schema) {
            $convert($schema, $spec, $context);
        }
        $samples[$name][] = (\hrtime(true) - $start) / 1_000_000;
    }
}

\printf(
    "%d component schemas, %d operations, %d KB, median of %d rounds, PHP %s\n\n",
    \count($schemas),
    2 * \count($paths),
    \intdiv(\strlen($json), 1024),
    $rounds,
    \PHP_VERSION,
);
echo "| Step | Time (ms) | Output |\n|---|---:|---|\n";

foreach ($samples as $name => $times) {
    \sort($times);
    $metrics["{$name} (ms)"] = $times[\intdiv($rounds, 2)];
    // The digests take more memory than the work above and would hide its peak.
    if ($asJson) {
        continue;
    }
    // The digests of two revisions agree when neither changed what it produces.
    $digest = \hash_init('sha256');
    if (isset($contexts[$name])) {
        foreach ($bodies($spec, $contexts[$name]) as $schema) {
            \hash_update($digest, \serialize($convert($schema, $spec, $contexts[$name])));
        }
    } else {
        \hash_update($digest, \serialize($spec));
    }
    \printf("| %s | %.1f | `%s` |\n", $name, $metrics["{$name} (ms)"], \substr(\hash_final($digest), 0, 12));
}

\unlink("{$dir}/large.json");
\rmdir($dir);
if ($asJson) {
    \ob_end_clean();
    echo \json_encode($metrics + ['process peak (bytes)' => \memory_get_peak_usage()], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), "\n";
}
