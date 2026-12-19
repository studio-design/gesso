<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\RegressionLaravelTestCase;

/*
|--------------------------------------------------------------------------
| Written regression test run
|--------------------------------------------------------------------------
|
| Runs what `writeRegressionTestsTo(..., 'pest')` writes, in its own Pest
| process bound to the Laravel harness its docblock asks for: it fails for
| the recorded reason while the application is broken and passes once it is
| fixed.
*/

dataset('failures', [
    'spec violation' => ['listThings', static function (): never {
        throw new AssertionFailedError("OpenAPI schema validation failed for GET /things (spec: fuzz-regression):\n[GSO212] [/id] The data (string) must match the type: integer");
    }, 'regression: GSO212'],
    // 500 only while `b` and `c` are sent, as the harness route does.
    'server error' => ['createItem', static fn(ExploredCase $case): array => [
        'status' => isset(((array) $case->body)['b'], ((array) $case->body)['c']) ? 500 : 201,
    ], 'not->toBe(500)'],
]);

it('runs a regression test written for Pest', function (string $operationId, Closure $dispatch, string $expected): void {
    // Pest derives a namespace from the path, so a system temp directory with
    // a segment that starts with a digit (as on macOS) cannot hold the file.
    $directory = \dirname(__DIR__, 3) . '/.phpunit.cache/PestRegression' . \bin2hex(\random_bytes(6));
    OpenApiSpecLoader::reset();
    OpenApiSpecLoader::configure(\dirname(__DIR__, 2) . '/fixtures/specs');

    try {
        try {
            OpenApiSpecExplorer::explore('fuzz-regression', 1, 7)
                ->includeOperations([$operationId])
                ->writeRegressionTestsTo($directory, 'pest')
                ->dispatchUsing($dispatch)
                ->assertResponseUsing(static function (mixed $response): void {
                    expect($response['status'])->toBeLessThan(500);
                })
                ->assertResponses();
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        expect($message ?? '')->toMatch('/^Regression test: \S+\.php$/m');
        \preg_match('/^Regression test: (\S+\.php)$/m', $message ?? '', $m);
        $file = $m[1];
        $code = (string) \file_get_contents($file);
        expect($code)->toContain($expected);
        \file_put_contents($file, $code . "\nuses(\\" . RegressionLaravelTestCase::class . "::class);\n");

        $run = static function (bool $fixed) use ($file): array {
            \exec(\sprintf(
                '%s%s %s --colors=never %s 2>&1',
                $fixed ? 'GESSO_REGRESSION_FIXED=1 ' : '',
                \escapeshellarg(\PHP_BINARY),
                \escapeshellarg(\dirname(__DIR__, 3) . '/vendor/bin/pest'),
                \escapeshellarg($file),
            ), $output, $exitCode);

            return [$exitCode, \implode("\n", $output)];
        };

        [$brokenExit, $brokenOutput] = $run(false);
        [$fixedExit, $fixedOutput] = $run(true);
    } finally {
        OpenApiSpecLoader::reset();
        \array_map(\unlink(...), \glob($directory . '/*') ?: []);
        if (\is_dir($directory)) {
            \rmdir($directory);
        }
    }

    expect($brokenExit)->not->toBe(0, $brokenOutput)
        ->and($fixedExit)->toBe(0, $fixedOutput);
    if ($operationId === 'listThings') {
        expect($brokenOutput)->toContain('[GSO212]');
    }
})->with('failures');
