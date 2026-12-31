<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const PHP_BINARY;

use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\OpenApiSpecExploration;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_keys;
use function array_map;
use function array_unique;
use function bin2hex;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_match_all;
use function random_bytes;
use function rmdir;
use function sort;
use function sys_get_temp_dir;
use function unlink;

class RegressionTestWriterTest extends TestCase
{
    private string $dir;
    private int $dispatches = 0;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        $this->dir = sys_get_temp_dir() . '/gesso-regression-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        if (is_dir($this->dir)) {
            array_map(unlink(...), glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        } elseif (is_file($this->dir)) {
            unlink($this->dir);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideRejects_unusable_options_up_frontCases(): iterable
    {
        yield 'empty directory' => ['', 'laravel', ''];
        yield 'plain phpunit' => ['tests', 'phpunit', ''];
        yield 'symfony' => ['tests', 'symfony', ''];
        yield 'protocol-relative prefix' => ['tests', 'laravel', '//x'];
    }

    #[Test]
    public function reduces_to_the_members_that_keep_the_failure(): void
    {
        $message = $this->failure($this->plan('createItem', function (ExploredCase $case): array {
            $body = (array) $case->body;

            return ['status' => isset($body['b'], $body['c']) ? 500 : 201];
        }));
        $code = $this->written($message);

        $this->assertSame(['b', 'c'], $this->contentKeys($code));
        $this->assertStringContainsString('self::assertNotSame(500, $response->getStatusCode());', $code);
        $this->assertStringContainsString('$this->assertOpenApiResponse($response);', $code);
        $this->assertStringContainsString(' * Recorded failure: status 500', $code);
        $this->assertStringContainsString("#[OpenApiSpec('fuzz-regression')]", $code);
        $this->assertStringContainsString('namespace Tests\Feature;', $code);
        $this->assertStringNotContainsString('markTestIncomplete', $code);
        // The original dispatch plus one per top-level member.
        $this->assertSame(6, $this->dispatches);
    }

    #[Test]
    public function an_object_body_reduced_to_nothing_stays_an_object(): void
    {
        $message = $this->failure($this->plan('createItem', fn(): array => ['status' => 500]));

        $this->assertStringContainsString("    content: '{}',", $this->written($message));
    }

    #[Test]
    public function a_candidate_that_changes_the_failure_is_not_taken(): void
    {
        $message = $this->failure($this->plan('createItem', function (ExploredCase $case): array {
            $body = (array) $case->body;

            return ['status' => match (true) {
                !isset($body['a']) => 422,
                isset($body['b'], $body['c']) => 500,
                default => 201,
            }];
        }));

        $this->assertSame(['a', 'b', 'c'], $this->contentKeys($this->written($message)));
    }

    #[Test]
    public function a_negative_case_is_not_reduced_and_asserts_the_expected_class(): void
    {
        $message = $this->failure($this->plan('createItem', fn(): array => ['status' => 500], static function (mixed $response, ExploredCase $case): void {
            self::assertIsArray($response);
            self::assertContains($response['status'] / 100 | 0, $case->expectedStatusClasses);
        })->negativeCases([4]));
        $code = $this->written($message);

        $this->assertSame(1, $this->dispatches);
        $this->assertStringContainsString('self::assertContains(intdiv($response->getStatusCode(), 100), [4]);', $code);
        $this->assertStringNotContainsString('assertNotSame', $code);
    }

    #[Test]
    public function an_expected_status_with_a_failed_user_assertion_is_incomplete(): void
    {
        $message = $this->failure($this->plan('createItem', fn(): array => ['status' => 201], static function (): void {
            throw new AssertionFailedError('the body lacks an id');
        }));
        $code = $this->written($message);

        $this->assertSame(1, $this->dispatches);
        $this->assertStringContainsString('(incomplete: the failure carries no failure code or unexpected status to assert)', $message);
        $this->assertStringContainsString('$this->markTestIncomplete(', $code);
        $this->assertStringContainsString('// TODO: ', $code);
        $this->assertStringNotContainsString('assertNotSame', $code);
    }

    #[Test]
    public function an_assertion_thrown_inside_the_dispatch_is_not_reduced(): void
    {
        $message = $this->failure($this->plan('createItem', static function (): never {
            throw new AssertionFailedError('the dispatcher asserted something');
        }));

        $this->assertStringContainsString('(incomplete: ', $message);
        $this->assertCount(5, $this->contentKeys($this->written($message)));
    }

    #[Test]
    public function a_failure_code_is_the_reason_and_reduction_keeps_it(): void
    {
        $message = $this->failure($this->plan('createItem', function (ExploredCase $case): array {
            if (isset(((array) $case->body)['b'])) {
                throw new AssertionFailedError("Response failed:\n[GSO212] schema mismatch");
            }

            return ['status' => 201];
        }));
        $code = $this->written($message);

        $this->assertSame(['b'], $this->contentKeys($code));
        $this->assertStringContainsString(' * Recorded failure: GSO212', $code);
        $this->assertStringNotContainsString('assertNotSame', $code);
    }

    #[Test]
    public function hooks_make_the_test_incomplete(): void
    {
        $message = $this->failure($this->plan('createItem', fn(): array => ['status' => 500])
            ->authenticateUsing(static function (): void {}));
        $code = $this->written($message);

        $this->assertStringContainsString('(incomplete: the plan registers setUpUsing() or authenticateUsing()', $message);
        $this->assertStringContainsString('$this->markTestIncomplete(', $code);
    }

    #[Test]
    public function credentials_a_hook_adds_are_redacted_and_generated_ones_kept(): void
    {
        $password = null;
        $message = $this->failure($this->plan('login', function (ExploredCase $case) use (&$password): array {
            $body = (array) $case->body;
            $password ??= $body['password'] ?? null;

            return ['status' => isset($body['password']) ? 500 : 200];
        })->mutateCasesUsing(static fn(ExploredCase $case): ExploredCase => $case
            ->withHeaders([...$case->headers, 'Authorization' => 'Bearer s3cr3t-value'])
            ->withQuery([...$case->query, 'api_key' => 'k-123'])));
        $code = $this->written($message);

        $this->assertIsString($password);
        $this->assertStringContainsString((string) json_encode($password), $code);
        $this->assertStringNotContainsString('s3cr3t-value', $code);
        $this->assertStringNotContainsString('k-123', $code);
        $this->assertStringContainsString("'Authorization' => '<redacted>'", $code);
        $this->assertStringContainsString('(incomplete: sensitive values set by mutateCasesUsing() are redacted)', $message);
    }

    #[Test]
    public function a_credential_a_hook_writes_into_a_generated_object_is_redacted(): void
    {
        $message = $this->failure($this->plan('createNested', static fn(ExploredCase $case): array => [
            'status' => isset(((array) $case->body)['a']) ? 500 : 201,
        ])->mutateCasesUsing(static function (ExploredCase $case): ExploredCase {
            // Writes into the generated object itself, not a copy.
            $generated = $case->body['a'];
            $generated->password = 'p-s3cr3t';

            return $case;
        }));
        $code = $this->written($message);

        $this->assertStringNotContainsString('p-s3cr3t', $code);
        $this->assertStringContainsString('(incomplete: sensitive values set by mutateCasesUsing() are redacted)', $message);
    }

    #[Test]
    public function a_json_null_body_is_sent_and_no_body_is_not(): void
    {
        $null = $this->written($this->failure($this->plan('postNull', fn(): array => ['status' => 500])));
        $this->assertStringContainsString("    content: 'null',", $null);
        $this->assertStringContainsString("'Content-Type' => 'application/json'", $null);

        $none = $this->written($this->failure($this->plan('listThings', fn(): array => ['status' => 500])));
        $this->assertStringNotContainsString('content:', $none);
        $this->assertStringNotContainsString('Content-Type', $none);
    }

    #[Test]
    public function a_user_assertion_on_a_response_without_a_status_is_incomplete(): void
    {
        $message = $this->failure($this->plan('createItem', static fn(): object => new stdClass(), static function (): void {
            throw new RuntimeException('the DTO lacks an id');
        }));

        $this->assertSame(1, $this->dispatches);
        $this->assertStringContainsString('(incomplete: the failure carries no failure code or unexpected status to assert)', $message);
        $this->assertCount(5, $this->contentKeys($this->written($message)));
    }

    #[Test]
    public function an_existing_file_is_left_untouched(): void
    {
        $plan = $this->plan('createItem', fn(): array => ['status' => 500]);
        $file = $this->writtenFile($this->failure($plan));
        file_put_contents($file, 'edited');

        $this->assertStringContainsString($file . ' (already exists)', $this->failure($plan));
        $this->assertSame('edited', file_get_contents($file));
    }

    #[Test]
    public function a_write_failure_keeps_the_original_failure(): void
    {
        file_put_contents($this->dir, 'a file where the directory should be');

        try {
            $this->plan('createItem', fn(): array => ['status' => 500])->assertResponses();
            $this->fail('Expected the case to fail.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Whole-spec exploration failed.', $e->getMessage());
            $this->assertMatchesRegularExpression('/\nRegression test: not written: cannot create /', $e->getMessage());
            $this->assertInstanceOf(AssertionFailedError::class, $e->getPrevious());
        }
    }

    #[Test]
    public function without_opting_in_the_message_is_unchanged(): void
    {
        $dispatch = static fn(): array => ['status' => 500];
        $plain = $this->failure(OpenApiSpecExplorer::explore('fuzz-regression', 1, 7)
            ->includeOperations(['createItem'])
            ->dispatchUsing($dispatch)
            ->assertResponseUsing($this->assertBelow500(...)));
        $opted = $this->failure($this->plan('createItem', $dispatch));

        $this->assertStringStartsWith($plain . "\nRegression test: " . $this->dir . '/', $opted);
        $this->assertStringNotContainsString('Regression test', $plain);
    }

    #[Test]
    #[DataProvider('provideRejects_unusable_options_up_frontCases')]
    public function rejects_unusable_options_up_front(string $directory, string $adapter, string $prefix): void
    {
        $this->expectException(InvalidArgumentException::class);

        OpenApiSpecExplorer::explore('fuzz-regression')->writeRegressionTestsTo($directory, $adapter, requestPrefix: $prefix);
    }

    #[Test]
    public function a_link_chain_failure_writes_nothing(): void
    {
        try {
            OpenApiSpecExplorer::explore('links-chain', 1, 7)
                ->includeOperations(['createPet'])
                ->writeRegressionTestsTo($this->dir, 'laravel')
                ->dispatchUsing(static fn(ExploredCase $case): Response => $case->method->value === 'POST'
                    ? new Response(201, ['Content-Type' => 'application/json'], '{"id":1,"name":"a"}')
                    : throw new RuntimeException('follow-up failed'))
                ->followLinksUsing(static fn(Response $response): Response => $response)
                ->assertResponses();
            $this->fail('Expected the chain to fail.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Link chain failed', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->dir);
    }

    #[Test]
    public function a_comment_closer_in_the_path_still_parses(): void
    {
        $file = $this->writtenFile($this->failure($this->plan('oddPath', fn(): array => ['status' => 500])));

        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));
    }

    #[Test]
    public function form_cookie_and_empty_object_values_go_out_as_sent(): void
    {
        $form = $this->written($this->failure($this->plan('submitForm', fn(): array => ['status' => 500])));
        $this->assertStringContainsString('    parameters: [', $form);
        $this->assertStringNotContainsString('content:', $form);
        $this->assertStringContainsString("'Content-Type' => 'application/x-www-form-urlencoded'", $form);

        $nested = $this->written($this->failure($this->plan('createNested', static fn(ExploredCase $case): array => [
            'status' => isset(((array) $case->body)['a']) ? 500 : 201,
        ])));
        $this->assertStringContainsString("    content: '{\"a\":{}}',", $nested);

        $things = $this->written($this->failure($this->plan('listThings', fn(): array => ['status' => 500])));
        $this->assertStringContainsString("'/things?q=x'", $things);
        $this->assertStringContainsString("cookies: [\n                'n' => '6',\n            ],", $things);
        $this->assertStringContainsString("'X-Trace' => 't1'", $things);
    }

    #[Test]
    public function generated_code_names_only_the_three_point_oh_surfaces(): void
    {
        $code = $this->written($this->failure($this->plan('createItem', fn(): array => ['status' => 500])));

        preg_match_all('/Studio\\\Gesso\\\[A-Za-z\\\]+/', $code, $matches);
        $names = array_unique($matches[0]);
        sort($names);
        $this->assertSame(['Studio\Gesso\Attribute\OpenApiSpec', 'Studio\Gesso\Laravel\ValidatesOpenApiSchema'], $names);
    }

    #[Test]
    public function pest_writes_an_it_block(): void
    {
        $code = $this->written($this->failure(OpenApiSpecExplorer::explore('fuzz-regression', 1, 7)
            ->includeOperations(['createItem'])
            ->writeRegressionTestsTo($this->dir, 'pest', 'Ignored', '/api')
            ->dispatchUsing(fn(): array => ['status' => 500])
            ->assertResponseUsing($this->assertBelow500(...))));

        $this->assertStringContainsString("it('POST /items regression: status 500', function (): void {", $code);
        $this->assertStringContainsString("    \$response = \$this->withoutValidation()->call(\n        'POST',\n        '/api/items',", $code);
        $this->assertStringContainsString('expect($response->getStatusCode())->not->toBe(500);', $code);
        $this->assertStringContainsString("expect(\$response)->toMatchOpenApiResponse('fuzz-regression');", $code);
        $this->assertStringEndsWith("\n});\n", $code);
        $this->assertStringNotContainsString('namespace', $code);
    }

    #[Test]
    public function a_case_that_fails_before_dispatch_writes_nothing(): void
    {
        $message = $this->failure($this->plan('createItem', fn(): array => ['status' => 500])
            ->mutateCasesUsing(static fn(ExploredCase $case): ExploredCase => throw new RuntimeException('the hook failed')));

        $this->assertStringEndsWith("\nRegression test: not written: the case failed before it was dispatched", $message);
    }

    private function assertBelow500(mixed $response): void
    {
        $this->assertIsArray($response);
        $this->assertLessThan(500, $response['status']);
    }

    /**
     * @param callable(ExploredCase): mixed $dispatch
     * @param null|callable(mixed, ExploredCase): void $assert
     */
    private function plan(string $operationId, callable $dispatch, ?callable $assert = null): OpenApiSpecExploration
    {
        return OpenApiSpecExplorer::explore('fuzz-regression', 1, 7)
            ->includeOperations([$operationId])
            ->writeRegressionTestsTo($this->dir, 'laravel', 'Tests\Feature')
            ->dispatchUsing(function (ExploredCase $case) use ($dispatch): mixed {
                $this->dispatches++;

                return $dispatch($case);
            })
            ->assertResponseUsing($assert ?? $this->assertBelow500(...));
    }

    private function failure(OpenApiSpecExploration $plan): string
    {
        try {
            $plan->assertResponses();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('Expected the exploration to fail.');
    }

    private function writtenFile(string $message): string
    {
        $this->assertSame(1, preg_match('/^Regression test: (\S+\.php)/m', $message, $m), $message);

        return $m[1];
    }

    private function written(string $message): string
    {
        return (string) file_get_contents($this->writtenFile($message));
    }

    /** @return list<string> the top-level members of the JSON body the test sends */
    private function contentKeys(string $code): array
    {
        $this->assertSame(1, preg_match("/^ +content: '(.*)',$/m", $code, $m), $code);
        $body = json_decode($m[1], true);
        $this->assertIsArray($body);

        return array_keys($body);
    }
}
