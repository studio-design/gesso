<?php

declare(strict_types=1);

use PHPUnit\Runner\Extension\ExtensionFacade;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Builder;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\PHPUnit\OpenApiCoverageExtension;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

require dirname(__DIR__) . '/vendor/autoload.php';

// The per-call cost of validating one request and one response, with the
// validator reused and built per call, with the PHPUnit extension booted and
// not (issue #906): the baseline the 3.0 restructuring (RunState,
// SpecRepository) is held to. Each row runs in a process of its own so its
// peak memory is its own. See docs/benchmarks/validate-response.md.
$asJson = in_array('--json', $argv, true);
$argv = array_values(array_diff($argv, ['--json']));
$asJson && ob_start();
$metrics = [];
$iterations = isset($argv[1]) ? max(1, (int) $argv[1]) : 1_000;
$rounds = 5;
$specs = dirname(__DIR__) . '/tests/fixtures/specs';

if (($argv[2] ?? null) === null) {
    // The children measure, so they get the settings that move the figures.
    $ini = '';
    foreach (['pcre.jit', 'opcache.enable_cli', 'opcache.jit', 'memory_limit'] as $setting) {
        $value = ini_get($setting);
        $ini .= $value === false ? '' : ' -d ' . escapeshellarg("{$setting}={$value}");
    }
    printf("%d iterations, median of %d rounds, PHP %s,%s\n\n", $iterations, $rounds, PHP_VERSION, $ini);
    echo "| Extension | Validator | Kind | µs per call | Peak memory (MiB) |\n|---|---|---|---:|---:|\n";
    foreach (['not booted', 'booted'] as $boot) {
        foreach (['reused', 'fresh'] as $validator) {
            foreach (['request', 'response'] as $kind) {
                $row = "{$boot}|{$validator}|{$kind}";
                $out = shell_exec(escapeshellarg(PHP_BINARY) . $ini . ' ' . escapeshellarg(__FILE__) . " {$iterations} " . escapeshellarg($row));
                [$us, $peak] = explode(' ', trim((string) $out)) + [1 => ''];
                if (!is_numeric($us) || !is_numeric($peak)) {
                    fwrite(STDERR, "{$row}: {$out}\n");

                    exit(1);
                }
                printf("| %s | %s | %s | %.1f | %.2f |\n", $boot, $validator, $kind, $us, $peak / 1_048_576);
                $metrics["{$boot}, {$validator}, {$kind} (µs)"] = (float) $us;
                $metrics["{$boot}, {$validator}, {$kind} peak (bytes)"] = (int) $peak;
            }
        }
    }

    if ($asJson) {
        ob_end_clean();
        echo json_encode($metrics, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
    }

    exit(0);
}

[$boot, $validator, $kind] = explode('|', $argv[2]);
if ($boot === 'booted') {
    $dir = sys_get_temp_dir() . '/gesso-bench-' . bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents("{$dir}/gesso.php", '<?php return ' . var_export(['spec' => ['base_path' => $specs, 'names' => ['petstore-3.0'], 'default' => 'petstore-3.0']], true) . ';');
    // PHPUnit 12 and 13.0 ship the extension facade as a final class, 13.1+ as an interface.
    $facade = interface_exists(Facade::class) ? new ExtensionFacade() : new Facade();
    (new OpenApiCoverageExtension())->bootstrap(
        (new Builder())->build(['phpunit', '--no-configuration']),
        $facade,
        ParameterCollection::fromArray(['config' => "{$dir}/gesso.php"]),
    );
    unlink("{$dir}/gesso.php");
    rmdir($dir);
} else {
    OpenApiSpecLoader::configure($specs);
}

$request = static fn(OpenApiRequestValidator $v) => $v->validate(
    'petstore-3.0',
    'POST',
    '/v1/pets',
    ['dryRun' => 'true'],
    ['Content-Type' => 'application/json'],
    DecodedBody::present(['name' => 'Rex', 'tag' => null]),
    'application/json',
);
$response = static fn(OpenApiResponseValidator $v) => $v->validate(
    'petstore-3.0',
    'POST',
    '/v1/pets',
    201,
    DecodedBody::present(['data' => ['id' => 1, 'name' => 'Rex', 'tag' => null]]),
    'application/json',
);
$build = $kind === 'request'
    ? static fn(): OpenApiRequestValidator => new OpenApiRequestValidator()
    : static fn(): OpenApiResponseValidator => new OpenApiResponseValidator(StrictRequiredTracker::current());
$validate = $kind === 'request' ? $request : $response;
if ($validator === 'reused') {
    $reused = $build();
    $step = static fn() => $validate($reused);
} else {
    $step = static fn() => $validate($build());
}

// The measured path is the validated one; a skip or a failure means the fixture moved.
$result = $step();
if ($result->outcome() !== OpenApiValidationOutcome::Success) {
    fwrite(STDERR, $result->outcome()->name . ': ' . ($result->skipReason() ?? $result->errorMessage()) . "\n");

    exit(1);
}

$samples = [];
for ($round = 0; $round < $rounds; $round++) {
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $step();
    }
    $samples[] = (hrtime(true) - $start) / $iterations / 1_000;
}
sort($samples);
printf("%.3f %d\n", $samples[intdiv($rounds, 2)], memory_get_peak_usage());
