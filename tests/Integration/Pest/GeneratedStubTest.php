<?php

declare(strict_types=1);

use Studio\Gesso\Cli\StubsCommand;
use Studio\Gesso\Tests\Helpers\PestLaravelTestCase;

/*
|--------------------------------------------------------------------------
| Generated stub run
|--------------------------------------------------------------------------
|
| Runs what `gesso stubs --adapter=pest` writes, so a template that names an
| expectation the plugin does not register fails here. The generated file is
| run by its own Pest process, after the two edits its docblock asks for: the
| test case binding, and dropping `->todo()` from the response to enable.
*/

it('runs a stub generated for Pest', function (): void {
    // Pest derives a namespace from the path, so a system temp directory with
    // a segment that starts with a digit (as on macOS) cannot hold the file.
    $directory = \dirname(__DIR__, 3) . '/.phpunit.cache/PestStub' . \bin2hex(\random_bytes(6));
    $file = $directory . '/GetV1PetsTest.php';
    $discard = static function (string $output): void {};

    try {
        (new StubsCommand($discard, $discard))->run(StubsCommand::parseArgv([
            '--spec=' . \dirname(__DIR__, 2) . '/fixtures/specs/petstore-3.0.json',
            '--adapter=pest',
            '--output-dir=' . $directory,
        ]));

        // The 200 response is the first test in the file.
        [$enabled, $rest] = \explode('->todo();', (string) \file_get_contents($file), 2);
        \file_put_contents($file, $enabled . ';' . $rest . "\nuses(\\" . PestLaravelTestCase::class . "::class);\n");

        \exec(\sprintf(
            '%s %s --colors=never %s 2>&1',
            \escapeshellarg(\PHP_BINARY),
            \escapeshellarg(\dirname(__DIR__, 3) . '/vendor/bin/pest'),
            \escapeshellarg($file),
        ), $output, $exitCode);
    } finally {
        \array_map(\unlink(...), \glob($directory . '/*') ?: []);
        \rmdir($directory);
    }

    expect(\implode("\n", $output))->toContain('GET /v1/pets returns 200 application/json', '1 passed')
        ->and($exitCode)->toBe(0);
});
