<?php

declare(strict_types=1);

use Studio\Gesso\Coverage\SchemaBranchObserver;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

require \dirname(__DIR__) . '/vendor/autoload.php';

// What recording schema branches (issue #742, `coverage.schema_branches`)
// adds to a validated response: the same bodies with recording off and on.
// "on" keeps one tracker across calls, as a test run does, so an outcome
// proven once is not proven again (steady state); "first" starts every call
// with an empty tracker, so every optional property and array is proven
// again. The "Wide" bodies omit N optional `minimum: 1` integers, so no
// candidate value is ever accepted: "skipped" declares no example, and the
// observer does not try a zero value `minimum` could reject; "bad example"
// declares `example: 0`, which is tried, and fails, on every call; "full
// parent" declares a valid `example: 1`, but every object is already at its
// `maxProperties` (issue #1012). "Wide200 bad example" has 200 such
// properties, more than the per-body budget of array and property proofs
// (issue #869); "Wide100 date-time" omits 100 optional `format: date-time`
// strings, tried with a sample date-time. "WideN dependent" lists items of
// two key shapes whose `tag` requires every one of N optional integers
// (`dependentRequired`): none can be removed from the first item nor, on the
// retry, from the second. "Enum50" has a 50-value string `enum` (issue
// #867): every value the body does not show costs one proof until the budget
// runs out, once per tracker; "Enum50 pinned" adds a `maxLength` only the
// shown value fits, so every proof fails, and runs again, on every call.
// "IntEnum2000" has a 2,000-value integer `enum`: the cost of finding each
// value among the others.
// "Union3" has a `oneOf` of a string, an integer and a boolean branch (issue
// #867): each instance is checked against every branch, and the two branches
// the body does not show are proven once per tracker. "Union50 pinned" has
// 50 `const` branches and a `maxLength` only the shown value fits: a list
// spends the whole probe budget on every call, and a single object every
// proof the probe budget leaves room for.
// "proofs" counts the whole-body validations one "first" call adds, and
// "probes" the branch validations.
// It only uses the public validators, so on a revision without the feature it
// prints the "off" rows alone.
$asJson = \in_array('--json', $argv, true);
$argv = \array_values(\array_diff($argv, ['--json']));
$asJson && \ob_start();
$metrics = [];
$calls = isset($argv[1]) ? \max(1, (int) $argv[1]) : 1_000;
// CI also ends a round after this many milliseconds: one call takes from 10 µs
// to 100 ms depending on the row, so no number of calls suits them all.
$roundNs = isset($argv[2]) ? (int) $argv[2] * 1_000_000 : \PHP_INT_MAX;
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
$wide = static function (int $width, array $property, array $bound = []): array {
    $properties = ['id' => ['type' => 'integer']];
    for ($i = 0; $i < $width; $i++) {
        $properties["o{$i}"] = $property;
    }

    return ['type' => 'object', 'required' => ['id'], 'properties' => $properties] + $bound;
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
$positive = ['type' => 'integer', 'minimum' => 1];
$shapes = [];
foreach ([10, 100] as $width) {
    $shapes["Wide{$width}skipped"] = $wide($width, $positive);
    $shapes["Wide{$width}bad"] = $wide($width, $positive + ['example' => 0]);
    $shapes["Wide{$width}full"] = $wide($width, $positive + ['example' => 1], ['maxProperties' => 2]);
}
$shapes['Wide200bad'] = $wide(200, $positive + ['example' => 0]);
$shapes['Wide100datetime'] = $wide(100, ['type' => 'string', 'format' => 'date-time']);
foreach ([10, 100] as $width) {
    $shape = $wide($width, ['type' => 'integer']);
    $shape['properties']['tag'] = ['type' => 'string'];
    $shape['dependentRequired'] = ['tag' => \array_map(static fn(int $i): string => "o{$i}", \range(0, $width - 1))];
    $shapes["Wide{$width}dependent"] = $shape;
}
foreach ($shapes as $name => $shape) {
    $spec['components']['schemas'][$name] = $shape;
    $spec['paths']["/{$name}"] = ['get' => ['responses' => $json(['$ref' => "#/components/schemas/{$name}"])]];
    $spec['paths']["/{$name}s"] = ['get' => ['responses' => $json(['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$name}"]])]];
}
$enum = static fn(array $values, array $sibling = [], string $type = 'string'): array => [
    'type' => 'object',
    'required' => ['id', 'status'],
    'properties' => ['id' => ['type' => 'integer'], 'status' => ['type' => $type, 'enum' => $values] + $sibling],
];
$values = \array_map(static fn(int $i): string => \sprintf('s%02d', $i), \range(0, 49));
foreach (['Enum50' => $enum($values), 'Enum50pinned' => $enum(['a', ...\array_slice($values, 1)], ['maxLength' => 1]), 'IntEnum2000' => $enum(\range(0, 1999), type: 'integer')] as $name => $schema) {
    $spec['components']['schemas'][$name] = $schema;
    $spec['paths']["/{$name}"] = ['get' => ['responses' => $json(['$ref' => "#/components/schemas/{$name}"])]];
    $spec['paths']["/{$name}s"] = ['get' => ['responses' => $json(['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$name}"]])]];
}
$union = static fn(array $branches, array $sibling = []): array => [
    'type' => 'object',
    'required' => ['id', 'kind'],
    'properties' => ['id' => ['type' => 'integer'], 'kind' => ['oneOf' => $branches] + $sibling],
];
$consts = \array_map(static fn(string $value): array => ['const' => $value], ['a', ...\array_slice($values, 1)]);
foreach (['Union3' => $union([['type' => 'string'], ['type' => 'integer'], ['type' => 'boolean']]), 'Union50pinned' => $union($consts, ['maxLength' => 1])] as $name => $schema) {
    $spec['components']['schemas'][$name] = $schema;
    $spec['paths']["/{$name}"] = ['get' => ['responses' => $json(['$ref' => "#/components/schemas/{$name}"])]];
    $spec['paths']["/{$name}s"] = ['get' => ['responses' => $json(['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$name}"]])]];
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
$tagged = static fn(int $id): array => ['id' => $id, 'tag' => 'x'];
$scenarios = [
    'Single object (Pet)' => ['/pet', $item(1)],
    '100-item list (Pet)' => ['/pets', \array_map($item, \range(1, 100))],
];
foreach ([10, 100] as $width) {
    foreach (['skipped' => ['skipped', $ids], 'bad' => ['bad example', $ids], 'full' => ['full parent', $tagged]] as $variant => [$label, $make]) {
        $scenarios["Single object, Wide{$width} {$label}"] = ["/Wide{$width}{$variant}", $make(1)];
        $scenarios["100-item list, Wide{$width} {$label}"] = ["/Wide{$width}{$variant}s", \array_map($make, \range(1, 100))];
    }
}
foreach (['Wide200 bad example' => '/Wide200bad', 'Wide100 date-time' => '/Wide100datetime'] as $label => $path) {
    $scenarios["Single object, {$label}"] = [$path, $ids(1)];
    $scenarios["100-item list, {$label}"] = ["{$path}s", \array_map($ids, \range(1, 100))];
}
foreach ([10, 100] as $width) {
    $make = static fn(int $id): array => ['id' => $id, 'tag' => 'x'] + \array_fill_keys(\array_map(static fn(int $i): string => "o{$i}", \range(0, $width - 1)), 1) + ($id % 2 === 0 ? ['x' => 1] : []);
    $scenarios["10-item list, Wide{$width} dependent"] = ["/Wide{$width}dependents", \array_map($make, \range(1, 10))];
}
foreach (['Enum50' => 's00', 'Enum50 pinned' => 'a', 'IntEnum2000' => 0] as $label => $status) {
    $path = '/' . \str_replace(' ', '', $label);
    $make = static fn(int $id): array => ['id' => $id, 'status' => $status];
    $scenarios["Single object, {$label}"] = [$path, $make(1)];
    $scenarios["100-item list, {$label}"] = ["{$path}s", \array_map($make, \range(1, 100))];
}
foreach (['Union3' => 'a', 'Union50 pinned' => 'a'] as $label => $kind) {
    $path = '/' . \str_replace(' ', '', $label);
    $make = static fn(int $id): array => ['id' => $id, 'kind' => $kind];
    $scenarios["Single object, {$label}"] = [$path, $make(1)];
    $scenarios["100-item list, {$label}"] = ["{$path}s", \array_map($make, \range(1, 100))];
}

// The adapters build their validators per test case, so every call does too.
$run = static function (string $path, array $body) use ($strictRequired): void {
    if (!(new OpenApiResponseValidator($strictRequired))->validateWithoutRecording('bench', 'GET', $path, 200, DecodedBody::fromLegacy($body), 'application/json')->isValid()) {
        throw new RuntimeException("The benchmark body for {$path} did not validate.");
    }
};
$median = static function (callable $call) use ($calls, $roundNs, $rounds): float {
    $call();
    $samples = [];
    for ($round = 0; $round < $rounds; $round++) {
        $i = 0;
        $start = \hrtime(true);
        do {
            $call();
            $i++;
        } while ($i < $calls && \hrtime(true) - $start < $roundNs);
        $samples[] = (\hrtime(true) - $start) / 1e3 / $i;
    }
    \sort($samples);

    return $samples[\intdiv($rounds, 2)];
};

$hasFeature = \class_exists(SchemaBranchTracker::class);
\printf("PHP %s, %d calls%s x %d rounds, median microseconds per call\n", \PHP_VERSION, $calls, isset($argv[2]) ? " or {$argv[2]} ms" : '', $rounds);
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
    if ($hasFeature) {
        SchemaBranchTracker::current()->setRecording(false);
        // The observer reads `$ref`-inlined schemas, as the validator hands them over.
        $name = \ucfirst(\rtrim(\substr($path, 1), 's'));
        $schema = $spec['components']['schemas'][$name];
        $proofs = 0;
        $probes = 0;
        $runner = new SchemaValidatorRunner(1);
        SchemaBranchObserver::observe(
            ObjectConverter::convert($body),
            \array_is_list($body) ? ['type' => 'array', 'items' => $schema] : $schema,
            OpenApiVersion::V3_1,
            static function (mixed $copy) use (&$proofs, $strictRequired, $path): bool {
                $proofs++;

                return (new OpenApiResponseValidator($strictRequired))->validateWithoutRecording('bench', 'GET', $path, 200, DecodedBody::fromLegacy($copy), 'application/json')->isValid();
            },
            acceptsBranch: static function (string $key, array $branch, mixed $value) use (&$probes, $runner): bool {
                $probes++;

                return $runner->acceptsAt(null, static fn(): mixed => ObjectConverter::convert(OpenApiSchemaConverter::convert($branch, OpenApiVersion::V3_1)), $value);
            },
        );
        $metrics["{$label}, proofs (count)"] = $proofs;
        $metrics["{$label}, probes (count)"] = $probes;
        \printf("%-40s %-6s %9d\n", $label, 'proofs', $proofs);
        \printf("%-40s %-6s %9d\n", $label, 'probes', $probes);
    }
}
if ($asJson) {
    \ob_end_clean();
    echo \json_encode($metrics + ['process peak (bytes)' => \memory_get_peak_usage()], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), "\n";
}
