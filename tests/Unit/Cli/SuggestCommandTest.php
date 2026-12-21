<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_THROW_ON_ERROR;
use const PREG_SET_ORDER;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\SuggestCommand;
use Studio\Gesso\Internal\CliDocuments;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Validation\Strict\StrictRequiredSchemaWalker;

use function array_column;
use function array_map;
use function copy;
use function count;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function preg_match_all;
use function rmdir;
use function sha1_file;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * @phpstan-type Json array<string, mixed>
 */
final class SuggestCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const TEST = ['class' => 'App\\Tests\\PetTest', 'method' => 'test_pet', 'data_provider' => false];
    private string $dir;
    private string $stdout = '';
    private string $stderr = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/gesso-suggest-' . uniqid('', true);
        mkdir($this->dir, 0o700);
        copy(__DIR__ . '/../../fixtures/specs/suggest.json', $this->dir . '/suggest.json');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function provideInvalid_usage_exits_twoCases(): iterable
    {
        yield 'no spec' => [['--coverage={dir}/coverage.json'], '--spec is required.'];
        yield 'no coverage' => [['--spec={dir}/suggest.json'], '--coverage is required.'];
        yield 'unknown flag' => [['--apply'], 'Unknown argument(s): --apply'];
        yield 'yaml output' => [['--format=yaml'], 'Unsupported --format=yaml.'];
        yield 'missing spec' => [['--spec={dir}/none.json', '--coverage={dir}/coverage.json'], 'Spec is not a readable file'];
        yield 'missing coverage' => [['--spec={dir}/suggest.json', '--coverage={dir}/none.json'], 'Coverage file is not a readable file'];
        yield 'unknown spec name' => [['--spec={dir}/suggest.json', '--coverage={dir}/coverage.json', '--spec-name=front'], 'no spec named "front"'];
        yield 'output over the spec' => [['--spec={dir}/suggest.json', '--coverage={dir}/coverage.json', '--output-file={dir}/suggest.json'], 'must not be the --spec file'];
        yield 'output over the coverage' => [['--spec={dir}/suggest.json', '--coverage={dir}/coverage.json', '--output-file={dir}/coverage.json'], 'must not be the --coverage file'];
        yield 'unwritable output' => [['--spec={dir}/suggest.json', '--coverage={dir}/coverage.json', '--output-file={dir}/none/o.json'], 'Cannot write --output-file'];
    }

    /** @return iterable<string, array{Json, string}> */
    public static function provideA_coverage_file_without_the_evidence_exits_twoCases(): iterable
    {
        yield 'no test index' => [['strict_required' => ['findings' => []]], 'Set coverage.test_index to true'];
        yield 'no strict findings' => [['test_index' => ['entries' => []]], 'Set strict.required.run or strict.additional_properties.run'];
        yield 'unreadable test' => [['test_index' => ['entries' => [['endpoint' => 'GET /inline', 'status_key' => '200', 'content_type_key' => 'application/json', 'tests' => [[]]]]], 'strict_required' => ['findings' => []]], 'cannot read'];
        yield 'unreadable finding' => [['test_index' => ['entries' => []], 'strict_required' => ['findings' => [['endpoint' => 'GET /inline']]]], 'cannot read'];
    }

    /** @param list<string> $argv */
    #[Test]
    #[DataProvider('provideInvalid_usage_exits_twoCases')]
    public function invalid_usage_exits_two(array $argv, string $message): void
    {
        $this->coverage([self::required('GET /inline', '/', ['name'])]);

        $this->assertSame(SuggestCommand::EXIT_USAGE, $this->suggest(array_map(fn(string $arg): string => str_replace('{dir}', $this->dir, $arg), $argv)));
        $this->assertStringContainsString($message, $this->stderr);
        $this->assertSame('', $this->stdout);
    }

    /** @param Json $spec */
    #[Test]
    #[DataProvider('provideA_coverage_file_without_the_evidence_exits_twoCases')]
    public function a_coverage_file_without_the_evidence_exits_two(array $spec, string $message): void
    {
        file_put_contents($this->dir . '/coverage.json', json_encode(['schema_version' => 3, 'specs' => ['suggest' => $spec]], JSON_THROW_ON_ERROR));

        $this->assertSame(SuggestCommand::EXIT_USAGE, $this->suggest());
        $this->assertStringContainsString($message, $this->stderr);
    }

    #[Test]
    public function each_action_names_the_tests_behind_it(): void
    {
        $before = sha1_file($this->dir . '/suggest.json');
        $this->coverage([self::required('GET /inline', '/', ['name'], 3)]);

        $this->assertSame(SuggestCommand::EXIT_OK, $this->suggest(), $this->stderr);
        $overlay = $this->overlay();

        $this->assertSame('1.0.0', $overlay['overlay']);
        $this->assertSame(['title' => 'Gesso suggestions for suggest', 'version' => '2026-12-21T00:00:00+00:00'], $overlay['info']);
        $this->assertArrayNotHasKey('extends', $overlay);
        $this->assertSame([[
            'target' => "$['paths']['/inline']['get']['responses']['200']['content']['application/json']['schema']['required']",
            'description' => 'Add `name` to `required`: present in every observed response of GET /inline 200 application/json (3).',
            'update' => 'name',
            'x-gesso' => [
                'kind' => 'strict-required',
                'applicability' => 'MachineApplicable',
                'applicability_reasons' => [],
                'evidence' => [[
                    'code' => 'GSO501', 'endpoint' => 'GET /inline', 'status_key' => '200', 'content_type_key' => 'application/json',
                    'pointer' => '/', 'keys' => ['name'], 'hits' => 3, 'tests' => [self::TEST], 'tests_truncated' => false,
                ]],
            ],
        ]], $overlay['actions']);
        $this->assertSame("[Gesso] suggest: 1 action(s) from 1 finding(s); 0 not placed.\n", $this->stderr);
        $this->assertSame($before, sha1_file($this->dir . '/suggest.json'), 'the spec was written to');
    }

    /** Appending to a `required` the same Overlay created is undefined in Overlay 1.0.0. */
    #[Test]
    public function a_new_required_list_is_one_action(): void
    {
        $this->coverage([self::required('GET /inline', '/data[*]', ['b', 'a'])]);
        $this->suggest();
        $actions = $this->overlay()['actions'];

        $this->assertCount(1, $actions);
        $this->assertSame(['required' => ['a', 'b']], $actions[0]['update']);
        $this->assertStringEndsWith("['properties']['data']['items']", $actions[0]['target']);
    }

    #[Test]
    public function findings_for_one_component_share_an_action(): void
    {
        $this->coverage([self::required('GET /shared', '[*]', ['name']), self::required('GET /shared/{id}', '/', ['name'])]);
        $this->suggest();
        $actions = $this->overlay()['actions'];

        $this->assertCount(1, $actions);
        $this->assertSame("$['components']['schemas']['Pet']['required']", $actions[0]['target']);
        $this->assertSame('MaybeIncorrect', $actions[0]['x-gesso']['applicability']);
        $this->assertSame(['shared-target'], $actions[0]['x-gesso']['applicability_reasons']);
        $this->assertSame(['GET /shared', 'GET /shared/{id}'], array_column($actions[0]['x-gesso']['evidence'], 'endpoint'));
    }

    #[Test]
    public function incomplete_evidence_lowers_the_applicability(): void
    {
        $this->coverage([self::required('GET /inline', '/', ['name'])], index: ['workers_missing' => 1], truncated: true);
        $this->suggest();
        $action = $this->overlay()['actions'][0]['x-gesso'];

        $this->assertSame('MaybeIncorrect', $action['applicability']);
        $this->assertSame(['tests-truncated', 'workers-missing'], $action['applicability_reasons']);
        $this->assertTrue($action['evidence'][0]['tests_truncated']);
    }

    #[Test]
    public function a_spec_that_refers_to_other_files_is_never_machine_applicable(): void
    {
        $spec = str_replace('#/components/schemas/Base', 'base.json', (string) file_get_contents($this->dir . '/suggest.json'));
        file_put_contents($this->dir . '/suggest.json', $spec);
        $this->coverage([self::required('GET /inline', '/', ['name'])]);
        $this->suggest();

        $this->assertSame(['external-refs'], $this->overlay()['actions'][0]['x-gesso']['applicability_reasons']);
    }

    #[Test]
    public function an_undeclared_property_leaves_a_placeholder(): void
    {
        $this->coverage([], [self::additional('GET /inline', '/0', '0')]);
        $this->suggest(['--extends=openapi.json']);

        $this->assertSame('openapi.json', $this->overlay()['extends']);
        $action = $this->overlay()['actions'][0];
        $this->assertSame('HasPlaceholders', $action['x-gesso']['applicability']);
        $this->assertStringContainsString('"properties": {' . "\n" . '                    "0": {}', $this->stdout);
    }

    #[Test]
    public function a_finding_without_a_place_or_a_test_is_listed(): void
    {
        $this->coverage(
            [self::required('GET /inline', '/', ['name', 'nope']), self::required('GET /composed', '/', ['x'])],
            tested: ['GET /inline'],
        );
        $this->suggest();
        $unplaced = $this->overlay()['x-gesso']['unplaced'];

        $this->assertSame([['nope'], ['x']], array_column($unplaced, 'keys'));
        $this->assertSame(['property-not-declared', 'no-test-evidence'], array_column($unplaced, 'reason'));
        $this->assertStringContainsString("1 action(s) from 2 finding(s); 2 not placed.\n  - GSO501 GET /inline 200 application/json / (nope): property-not-declared\n", $this->stderr);
    }

    #[Test]
    public function nothing_to_suggest_writes_no_overlay(): void
    {
        file_put_contents($this->dir . '/overlay.json', 'old');
        $this->coverage([]);

        $this->assertSame(SuggestCommand::EXIT_OK, $this->suggest(['--output-file=' . $this->dir . '/overlay.json']));
        $this->assertSame('', $this->stdout);
        $this->assertSame('old', file_get_contents($this->dir . '/overlay.json'));
        $this->assertStringContainsString('no Overlay written', $this->stderr);
        $this->assertStringContainsString('already exists and was left as it is', $this->stderr);
    }

    /**
     * The locator reads the document as written and the strict check reads the
     * resolved one. Applying every action and resolving again must leave no
     * suggested key out of `required`, or the two disagree about the spec.
     */
    #[Test]
    public function applying_the_overlay_settles_every_finding(): void
    {
        $findings = [
            self::required('GET /inline', '/', ['name', "it's/odd", 'data']),
            self::required('GET /inline', '/data[*]', ['a', 'b']),
            self::required('GET /once', '/', ['id', 'name']),
            self::required('GET /shared', '[*]', ['name']),
            self::required('GET /composed', '/', ['x']),
            self::required('GET /nullable', '/owner', ['email']),
            self::required('GET /siblings', '/', ['extra', 'id']),
            self::required('GET /inside', '/', ['z']),
        ];
        $this->coverage($findings, [self::additional('GET /inline', '/data[*]/new', 'new'), self::additional('GET /once', '/new', 'new')]);
        $this->assertSame(SuggestCommand::EXIT_OK, $this->suggest(), $this->stderr);
        $overlay = $this->overlay();
        $this->assertSame([], $overlay['x-gesso']['unplaced']);

        $applied = json_decode((string) file_get_contents($this->dir . '/suggest.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($overlay['actions'] as $action) {
            self::apply($applied, $action['target'], $action['update']);
        }
        file_put_contents($this->dir . '/applied.json', json_encode($applied, JSON_THROW_ON_ERROR));
        $resolved = CliDocuments::loadSpec($this->dir . '/applied.json', 'applied.json');

        foreach ($findings as $finding) {
            [$method, $path] = explode(' ', $finding['endpoint']);
            $schema = StrictRequiredSchemaWalker::resolveResponseSchema($resolved, $method, $path, '200', 'application/json');
            $this->assertNotNull($schema);
            $required = StrictRequiredSchemaWalker::collectRequiredByPointer($schema)['walked'][$finding['schema_pointer']] ?? [];
            foreach ($finding['missing_from_required'] as $key) {
                $this->assertContains($key, $required, "{$finding['endpoint']} {$finding['schema_pointer']}");
            }
        }
        $this->assertArrayHasKey('new', $applied['components']['schemas']['Single']['properties']);
    }

    /**
     * @param array<array-key, mixed> $document
     */
    private static function apply(array &$document, string $target, mixed $update): void
    {
        self::assertGreaterThan(0, preg_match_all("/\\[(?:(\\d+)|'((?:[^'\\\\]|\\\\.)*)')\\]/", $target, $matches, PREG_SET_ORDER));
        $node = &$document;
        foreach ($matches as $match) {
            $key = isset($match[2]) ? str_replace(["\\'", '\\\\'], ["'", '\\'], $match[2]) : (int) $match[1];
            self::assertIsArray($node);
            self::assertArrayHasKey($key, $node, $target);
            $node = &$node[$key];
        }
        self::assertIsArray($node, "{$target} selects a primitive");
        if (is_string($update)) {
            $node[] = $update;

            return;
        }
        self::assertIsArray($update);
        $node = self::merge($node, $update);
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<array-key, mixed> $update
     *
     * @return array<array-key, mixed>
     */
    private static function merge(array $node, array $update): array
    {
        foreach ($update as $key => $value) {
            self::assertIsNotInt($key);
            $node[$key] = is_array($value) && is_array($node[$key] ?? null) ? self::merge($node[$key], $value) : $value;
        }

        return $node;
    }

    /**
     * @param list<string> $keys
     *
     * @return array{endpoint: string, status_key: string, content_type_key: string, schema_pointer: string, missing_from_required: list<string>, hits: int}
     */
    private static function required(string $endpoint, string $pointer, array $keys, int $hits = 2): array
    {
        return ['endpoint' => $endpoint, 'status_key' => '200', 'content_type_key' => 'application/json', 'schema_pointer' => $pointer, 'missing_from_required' => $keys, 'hits' => $hits];
    }

    /** @return array{endpoint: string, status_key: string, content_type_key: string, instance_pointer: string, property: string, hits: int} */
    private static function additional(string $endpoint, string $pointer, string $property): array
    {
        return ['endpoint' => $endpoint, 'status_key' => '200', 'content_type_key' => 'application/json', 'instance_pointer' => $pointer, 'property' => $property, 'hits' => 1];
    }

    /**
     * @param list<Json> $required
     * @param list<Json> $additional
     * @param Json $index
     * @param null|list<string> $tested endpoints the test index lists; every one when null
     */
    private function coverage(array $required, array $additional = [], array $index = [], bool $truncated = false, ?array $tested = null): void
    {
        $entries = [];
        foreach ($tested ?? array_column([...$required, ...$additional], 'endpoint') as $endpoint) {
            $entries[] = ['endpoint' => $endpoint, 'status_key' => '200', 'content_type_key' => 'application/json', 'truncated' => $truncated, 'tests' => [self::TEST]];
        }
        file_put_contents($this->dir . '/coverage.json', json_encode([
            'schema_version' => 3,
            'generated_at' => '2026-12-21T00:00:00+00:00',
            'specs' => ['suggest' => [
                'strict_required' => ['findings' => $required],
                'strict_additional_properties' => ['findings' => $additional],
                'test_index' => ['truncated' => $truncated, 'workers_missing' => 0, 'observations_without_test' => 0, 'entries' => $entries, ...$index],
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $argv replaces the inputs when it names one, else is added to them */
    private function suggest(array $argv = []): int
    {
        $this->stdout = $this->stderr = '';
        $usesDefaults = $argv === [] || (count($argv) === 1 && (str_replace(['--extends', '--output-file'], '', $argv[0]) !== $argv[0]));

        return (new SuggestCommand(
            function (string $message): void {
                $this->stdout .= $message;
            },
            function (string $message): void {
                $this->stderr .= $message;
            },
        ))->run(SuggestCommand::parseArgv($usesDefaults ? ["--spec={$this->dir}/suggest.json", "--coverage={$this->dir}/coverage.json", ...$argv] : $argv));
    }

    /**
     * The document on stdout, checked against the official Overlay 1.0 schema
     * (https://spec.openapis.org/overlay/1.0/schema/2024-10-22) and Gesso's own.
     *
     * @return Json
     */
    private function overlay(): array
    {
        $official = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/overlay/overlay-1.0-schema-2024-10-22.json'), false, flags: JSON_THROW_ON_ERROR);
        $this->assertIsObject($official);
        $this->assertSame([], self::jsonDocumentSchemaErrors($official, $this->stdout));

        return self::assertMatchesPublishedSchema('suggest', $this->stdout);
    }
}
