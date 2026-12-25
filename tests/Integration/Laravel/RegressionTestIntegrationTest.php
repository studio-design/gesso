<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use const PHP_BINARY;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Laravel\ExploresOpenApiEndpoint;
use Studio\Gesso\Tests\Helpers\RegressionLaravelTestCase;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;

use function array_map;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function implode;
use function preg_match;
use function preg_match_all;
use function random_bytes;
use function sys_get_temp_dir;

/**
 * A written regression test, run on its own, fails for the reason the
 * exploration failed and passes once the application is fixed.
 */
class RegressionTestIntegrationTest extends RegressionLaravelTestCase
{
    use ExploresOpenApiEndpoint;
    use RemovesDirectories;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/gesso-regression-it-' . bin2hex(random_bytes(6));
        config()->set('gesso.laravel.auto_assert', true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
        parent::tearDown();
    }

    #[Test]
    public function a_spec_violation_is_reproduced_with_its_failure_code(): void
    {
        [$message, $previous] = $this->failingExploration('listThings');
        $this->assertSame(1, preg_match_all('/\[(GSO\d{3})\]/', $previous, $codes), $previous);
        $file = $this->file($message);
        $this->assertStringNotContainsString('use ValidatesOpenApiSchema;', (string) file_get_contents($file));

        [$exit, $output] = $this->runWritten($file, fixed: false);
        $this->assertNotSame(0, $exit, $output);
        $this->assertStringContainsString('[' . $codes[1][0] . ']', $output);

        [$exit, $output] = $this->runWritten($file, fixed: true);
        $this->assertSame(0, $exit, $output);
    }

    #[Test]
    public function a_server_error_is_reproduced_with_the_reduced_body(): void
    {
        [$message] = $this->failingExploration('createItem');
        $file = $this->file($message);
        // auto_assert fails the 500 itself, so the file asserts the contract.
        $this->assertStringContainsString('$this->assertOpenApiResponse($response);', (string) file_get_contents($file));

        [$exit, $output] = $this->runWritten($file, fixed: false);
        $this->assertNotSame(0, $exit, $output);
        $this->assertStringContainsString('[GSO203] Status code 500 not defined', $output);

        [$exit, $output] = $this->runWritten($file, fixed: true);
        $this->assertSame(0, $exit, $output);
    }

    /** @return array{string, string} the failure message and the original failure's message */
    private function failingExploration(string $operationId): array
    {
        try {
            $this->exploreSpec(casesPerOperation: 1, seed: 7)
                ->includeOperations([$operationId])
                ->writeRegressionTestsTo($this->dir, 'laravel', baseClass: RegressionLaravelTestCase::class)
                ->dispatchUsing(fn(ExploredCase $case): TestResponse => $this->call(
                    $case->method->value,
                    $case->uri(),
                    cookies: $case->cookies,
                    server: $this->transformHeadersToServerVars([
                        'Accept' => 'application/json', 'Content-Type' => $case->contentType, ...$case->wireHeaders(),
                    ]),
                    content: $case->body === null ? null : $case->bodyAsString(),
                ))
                ->assertResponseUsing(static function (mixed $response): void {
                    self::assertInstanceOf(TestResponse::class, $response);
                    $response->assertSuccessful();
                })
                ->assertResponses();
        } catch (RuntimeException $e) {
            return [$e->getMessage(), (string) $e->getPrevious()?->getMessage()];
        }

        $this->fail('Expected the exploration to fail.');
    }

    private function file(string $message): string
    {
        $this->assertSame(1, preg_match('/^Regression test: (\S+\.php)$/m', $message, $m), $message);

        return $m[1];
    }

    /** @return array{int, string} */
    private function runWritten(string $file, bool $fixed): array
    {
        $root = dirname(__DIR__, 3);
        exec(($fixed ? 'GESSO_REGRESSION_FIXED=1 ' : '') . implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result',
            '--bootstrap', $root . '/vendor/autoload.php', $file,
        ])) . ' 2>&1', $output, $exit);

        return [$exit, implode("\n", $output)];
    }
}
