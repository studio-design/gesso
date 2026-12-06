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
// It only uses the public validators, so on a revision without the feature it
// prints the "off" rows alone.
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
$scenarios = [
    'Single object, 3 nullable locations' => ['/pet', $item(1)],
    '100-item list, 3 nullable locations each' => ['/pets', \array_map($item, \range(1, 100))],
];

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
foreach ($scenarios as $label => [$path, $body]) {
    $modes = $hasFeature ? ['off' => false, 'on' => true] : ['off' => false];
    foreach ($modes as $mode => $recording) {
        if ($hasFeature) {
            SchemaBranchTracker::resetCurrent();
            SchemaBranchTracker::current()->setRecording($recording);
        }
        \printf("%-44s %-3s %8.1f\n", $label, $mode, $median(static fn() => $run($path, $body)));
    }
}
