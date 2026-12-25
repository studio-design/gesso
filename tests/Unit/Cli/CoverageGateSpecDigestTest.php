<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function putenv;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Issue #1014: `coverage:gate --require-spec-digest` tells a report collected
 * against another spec from low coverage, through the real validator,
 * subscriber, merge and renderer.
 *
 * @phpstan-type Exchange array{spec: string, path: string, json: string}
 */
final class CoverageGateSpecDigestTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const PET_STRING = ['type' => 'string'];
    private const PET_INTEGER = ['type' => 'integer'];
    private string $dir = '';

    /** @var array<string, false|string> */
    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['TEST_TOKEN', 'GESSO_SIDECAR_TOKEN', 'GESSO_RUN_ID'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
        $this->resetProcessState();
        $this->dir = sys_get_temp_dir() . '/gesso-spec-digest-' . uniqid('', true);
        mkdir($this->dir . '/sidecars', 0o755, recursive: true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->resetProcessState();
        parent::tearDown();
    }

    #[Test]
    public function a_report_collected_before_a_referenced_file_changed_fails_only_with_the_flag(): void
    {
        // api.json is byte-identical in both trees; only pet.json differs.
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->collectSequentially('base', [['spec' => 'api', 'path' => '/pets', 'json' => '"abc"']]);

        [$exit, $text] = $this->gate();
        $this->assertSame(CoverageGateCommand::EXIT_OK, $exit, 'without the flag the stale report passes, as before');
        $this->assertStringNotContainsString('GSO412', $text);

        [$exit, $text] = $this->gate(requireSpecDigest: true);
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $exit);
        $this->assertStringContainsString("Coverage report was collected against a different spec than --spec. [GSO412]\nAll changed responses are covered.\n", $text);

        [$exit, $json] = $this->gate(requireSpecDigest: true, format: 'json');
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $exit);
        $document = self::assertMatchesPublishedSchema('coverage-gate', $json);
        $this->assertTrue($document['require_spec_digest']);
        $this->assertSame(['spec_digest' => [
            'status' => 'mismatch',
            'code' => 'GSO412',
            'docs_url' => 'https://studio-design.github.io/gesso/3.x/failure-codes#gso412',
        ]], $document['report']);

        [, $markdown] = $this->gate(requireSpecDigest: true, format: 'markdown');
        $this->assertStringContainsString("**Coverage report was collected against a different spec than --spec.** ([GSO412](https://studio-design.github.io/gesso/3.x/failure-codes#gso412))\n", $markdown);
    }

    #[Test]
    public function a_report_collected_against_the_head_spec_passes(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->collectSequentially('head', [['spec' => 'api', 'path' => '/pets', 'json' => '42']]);

        [$exit, $text] = $this->gate(requireSpecDigest: true);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $exit, $text);
        $this->assertStringNotContainsString('GSO41', $text);

        [, $json] = $this->gate(requireSpecDigest: true, format: 'json');
        $this->assertSame(['spec_digest' => ['status' => 'match', 'code' => null, 'docs_url' => null]], self::assertMatchesPublishedSchema('coverage-gate', $json)['report']);
    }

    #[Test]
    public function without_the_flag_the_json_says_so_and_has_no_report(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->collectSequentially('head', [['spec' => 'api', 'path' => '/pets', 'json' => '42']]);

        [, $json] = $this->gate(format: 'json');
        $document = self::assertMatchesPublishedSchema('coverage-gate', $json);
        $this->assertFalse($document['require_spec_digest']);
        $this->assertArrayNotHasKey('report', $document);
    }

    #[Test]
    public function the_same_tree_has_one_digest_wherever_it_lives_and_however_it_is_split(): void
    {
        $this->writeSplitSpec('one', self::PET_INTEGER);
        $this->writeSplitSpec('two', self::PET_INTEGER);
        $inline = self::apiSpec(self::PET_INTEGER);
        $this->writeJson('inline/api.json', $inline);

        $digest = $this->digestOf('one');
        $this->assertNotNull($digest);
        $this->assertSame($digest, $this->digestOf('two'));
        $this->assertSame($digest, $this->digestOf('inline'));
        $this->assertNotSame($digest, CoverageGateCommand::specDigest(self::apiSpec(self::PET_STRING)), 'an inline change');
    }

    #[Test]
    public function the_digest_follows_what_the_gate_compares(): void
    {
        $spec = self::apiSpec(self::PET_INTEGER);
        $digest = CoverageGateCommand::specDigest($spec);

        $this->assertSame($digest, CoverageGateCommand::specDigest(['info' => ['title' => 'Other', 'version' => '9.9.9']] + $spec), 'info is not part of the contract');
        $this->assertNotSame($digest, CoverageGateCommand::specDigest(['openapi' => '3.0.3'] + $spec), 'the OpenAPI family');

        $dialect = ['jsonSchemaDialect' => 'http://json-schema.org/draft-07/schema#'] + $spec;
        $this->assertNotSame($digest, CoverageGateCommand::specDigest($dialect), 'the default dialect');
        $this->assertSame(
            CoverageGateCommand::specDigest($dialect),
            CoverageGateCommand::specDigest(['jsonSchemaDialect' => 'https://json-schema.org/draft-07/schema'] + $spec),
            'a spelling of the same dialect',
        );
    }

    #[Test]
    public function binary_example_data_does_not_take_the_digest_away(): void
    {
        $digest = static fn(string $type, string $bytes): ?string => CoverageGateCommand::specDigest(self::apiSpec(['type' => $type, 'example' => $bytes]));

        $this->assertNotNull($digest('string', "\xff"));
        $this->assertSame($digest('string', "\xff"), $digest('string', "\xff"));
        $this->assertNotSame($digest('string', "\xff"), $digest('integer', "\xff"));
        $this->assertNotSame($digest('string', "\xff"), $digest('string', "\xfe"));
    }

    #[Test]
    public function a_spec_digest_is_pinned(): void
    {
        // A change here changes the digest of every unchanged spec, so every
        // stored report reads as collected against another spec: bump
        // SpecDigest::VERSION with it.
        $this->assertSame('73ed45a6c3519bb9bf27e70dbbb14859', CoverageGateCommand::specDigest(self::apiSpec(self::PET_INTEGER)));
    }

    #[Test]
    public function each_named_spec_is_checked_on_its_own(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->writeJson('base/other.json', self::apiSpec(self::PET_STRING));
        $this->writeJson('head/other.json', self::apiSpec(self::PET_STRING));
        // `api` from the base tree, `other` unchanged.
        $this->collectSequentially('base', [
            ['spec' => 'api', 'path' => '/pets', 'json' => '"abc"'],
            ['spec' => 'other', 'path' => '/pets', 'json' => '"abc"'],
        ], specs: ['api', 'other']);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireSpecDigest: true)[0]);
        [$exit, $text] = $this->gate(requireSpecDigest: true, spec: 'other');
        $this->assertSame(CoverageGateCommand::EXIT_OK, $exit, $text);
    }

    #[Test]
    public function a_report_without_usable_evidence_fails_as_missing(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->collectSequentially('head', [['spec' => 'api', 'path' => '/pets', 'json' => '42']], specDigest: false);
        $report = $this->readJson('coverage.json');
        $this->assertArrayNotHasKey('spec_digest', $report['specs']['api'], 'collection is opt-in');

        [$exit, $text] = $this->gate(requireSpecDigest: true);
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $exit);
        $this->assertStringContainsString('Enable `coverage.spec_digest` and rebuild it with this version of Gesso (every worker on the same version). [GSO413]', $text);

        $head = CoverageGateCommand::specDigest(self::apiSpec(self::PET_INTEGER));
        foreach ([
            'another version' => ['version' => 2, 'digests' => [$head], 'workers_missing' => 0],
            'a worker without a digest' => ['version' => 1, 'digests' => [$head], 'workers_missing' => 1],
            'digests not a list' => ['version' => 1, 'digests' => ['a' => $head], 'workers_missing' => 0],
            'a digest not a string' => ['version' => 1, 'digests' => [1], 'workers_missing' => 0],
            'no worker count' => ['version' => 1, 'digests' => [$head]],
            'not an object' => 'x',
        ] as $case => $block) {
            $report['specs']['api']['spec_digest'] = $block;
            $this->writeJson('coverage.json', $report);
            [$exit, $json] = $this->gate(requireSpecDigest: true, format: 'json');
            $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $exit, $case);
            $this->assertSame('missing', self::assertMatchesPublishedSchema('coverage-gate', $json)['report']['spec_digest']['status'], $case);
        }
    }

    #[Test]
    public function workers_that_disagree_fail_as_mixed(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->collectInWorkers([
            ['head', ['spec' => 'api', 'path' => '/pets', 'json' => '42'], true],
            ['base', ['spec' => 'api', 'path' => '/pets', 'json' => '"abc"'], true],
        ], mergeFrom: 'head');

        $block = $this->readJson('coverage.json')['specs']['api']['spec_digest'];
        $this->assertCount(2, $block['digests']);
        $this->assertSame(0, $block['workers_missing']);

        [$exit, $text] = $this->gate(requireSpecDigest: true);
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $exit);
        $this->assertStringContainsString('Coverage report merges workers that ran against different specs. [GSO412]', $text);
    }

    #[Test]
    public function a_worker_without_the_setting_is_counted_missing(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->collectInWorkers([
            ['head', ['spec' => 'api', 'path' => '/pets', 'json' => '42'], true],
            ['head', ['spec' => 'api', 'path' => '/pets', 'json' => '43'], false],
        ], mergeFrom: 'head');

        $this->assertSame(
            ['version' => 1, 'digests' => [CoverageGateCommand::specDigest(self::apiSpec(self::PET_INTEGER))], 'workers_missing' => 1],
            $this->readJson('coverage.json')['specs']['api']['spec_digest'],
        );
        [$exit, $json] = $this->gate(requireSpecDigest: true, format: 'json');
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $exit);
        $this->assertSame('GSO413', self::assertMatchesPublishedSchema('coverage-gate', $json)['report']['spec_digest']['code']);
    }

    #[Test]
    public function the_merge_copies_what_the_workers_saw_and_never_rereads_the_spec(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        // The worker ran against the base tree; the merge step reads a tree
        // that now holds the head schema.
        $this->collectInWorkers([['base', ['spec' => 'api', 'path' => '/pets', 'json' => '"abc"'], true]], mergeFrom: 'head');

        $this->assertSame(
            [CoverageGateCommand::specDigest(self::apiSpec(self::PET_STRING))],
            $this->readJson('coverage.json')['specs']['api']['spec_digest']['digests'],
        );
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireSpecDigest: true)[0]);
    }

    #[Test]
    public function a_malformed_sidecar_half_fails_the_merge(): void
    {
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $worker = [['head', ['spec' => 'api', 'path' => '/pets', 'json' => '42'], true]];
        foreach ([
            'digests not an object' => ['version' => 1, 'digests' => 'x'],
            'a digest not a string' => ['version' => 1, 'digests' => ['api' => 1]],
            'another version' => ['version' => 2, 'digests' => ['api' => 'from-a-later-algorithm']],
        ] as $half) {
            $this->collectInWorkers($worker, mergeFrom: 'head', editSidecar: static fn(array $sidecar): array => ['specDigests' => $half] + $sidecar, mergeExit: CoverageMergeCommand::EXIT_FAILURE);
            foreach (glob($this->dir . '/sidecars/*') ?: [] as $file) {
                unlink($file);
            }
        }
    }

    #[Test]
    public function a_spec_no_worker_touched_is_unobserved_and_passes(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->writeJson('head/other.json', self::apiSpec(self::PET_INTEGER));
        $this->collectInWorkers([['head', ['spec' => 'api', 'path' => '/pets', 'json' => '42'], true]], mergeFrom: 'head', specs: ['api', 'other']);

        $this->assertSame(['version' => 1, 'digests' => [], 'workers_missing' => 0], $this->readJson('coverage.json')['specs']['other']['spec_digest']);
        [$exit, $json] = $this->gate(requireSpecDigest: true, format: 'json', spec: 'other', base: 'head');
        $this->assertSame(CoverageGateCommand::EXIT_OK, $exit);
        $this->assertSame('unobserved', self::assertMatchesPublishedSchema('coverage-gate', $json)['report']['spec_digest']['status']);
        [, $text] = $this->gate(requireSpecDigest: true, spec: 'other', base: 'head');
        $this->assertStringNotContainsString('Coverage report', $text);

        // A sequential run loads every spec to list it, so the same spec has a digest there.
        $this->collectSequentially('head', [['spec' => 'api', 'path' => '/pets', 'json' => '42']], specs: ['api', 'other']);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate(requireSpecDigest: true, spec: 'other', base: 'head')[0]);
    }

    #[Test]
    public function a_run_that_only_exercised_an_sdk_is_not_missing_evidence(): void
    {
        // No HTTP observation at all: the report lists the spec from its SDK result.
        $this->writeSplitSpec('head', self::PET_INTEGER);

        $this->collectSequentially('head', [], sdkOnly: 'api');
        [$exit, $json] = $this->gate(requireSpecDigest: true, format: 'json', base: 'head');
        $this->assertSame(CoverageGateCommand::EXIT_OK, $exit, 'sequential');
        $this->assertSame('match', self::assertMatchesPublishedSchema('coverage-gate', $json)['report']['spec_digest']['status'], 'sequential');

        $this->collectInWorkers([['head', null, true]], mergeFrom: 'head', sdkOnly: 'api');
        $this->assertSame(['version' => 1, 'digests' => [], 'workers_missing' => 0], $this->readJson('coverage.json')['specs']['api']['spec_digest']);
        [$exit, $json] = $this->gate(requireSpecDigest: true, format: 'json', base: 'head');
        $this->assertSame(CoverageGateCommand::EXIT_OK, $exit, 'merge');
        $this->assertSame('unobserved', self::assertMatchesPublishedSchema('coverage-gate', $json)['report']['spec_digest']['status'], 'merge');
    }

    #[Test]
    public function an_empty_digest_list_with_validated_rows_is_missing(): void
    {
        $this->writeSplitSpec('base', self::PET_STRING);
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->collectSequentially('head', [['spec' => 'api', 'path' => '/pets', 'json' => '42']]);
        $report = $this->readJson('coverage.json');
        $report['specs']['api']['spec_digest']['digests'] = [];
        $this->writeJson('coverage.json', $report);

        [$exit, $json] = $this->gate(requireSpecDigest: true, format: 'json');
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $exit);
        $this->assertSame('missing', self::assertMatchesPublishedSchema('coverage-gate', $json)['report']['spec_digest']['status']);
    }

    #[Test]
    public function with_the_setting_off_neither_the_report_nor_the_sidecars_change(): void
    {
        $this->writeSplitSpec('head', self::PET_INTEGER);
        $this->collectSequentially('head', [['spec' => 'api', 'path' => '/pets', 'json' => '42']], specDigest: false);
        $this->assertArrayNotHasKey('spec_digest', $this->readJson('coverage.json')['specs']['api']);

        $sidecars = $this->collectInWorkers([['head', ['spec' => 'api', 'path' => '/pets', 'json' => '42'], false]], mergeFrom: 'head');
        $this->assertArrayNotHasKey('specDigests', $sidecars[0]);
        $this->assertArrayNotHasKey('spec_digest', $this->readJson('coverage.json')['specs']['api']);
    }

    #[Test]
    public function parses_the_flag(): void
    {
        $this->assertTrue(CoverageGateCommand::parseArgv(['--require-spec-digest'])['require_spec_digest'] ?? null);
        $this->assertStringContainsString('--require-spec-digest', CoverageGateCommand::usage());
    }

    /**
     * A 3.1 spec with `GET /pets` answering 200 with `$pet`.
     *
     * @param array<string, mixed> $pet
     *
     * @return array<string, mixed>
     */
    private static function apiSpec(array $pet): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Pets', 'version' => '1.0.0'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => $pet]],
            ]]]]],
        ];
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }

    /** @param array<string, mixed> $pet */
    private function writeSplitSpec(string $tree, array $pet): void
    {
        $spec = self::apiSpec(['$ref' => './pet.json']);
        $this->writeJson("{$tree}/api.json", $spec);
        $this->writeJson("{$tree}/pet.json", $pet);
    }

    private function digestOf(string $tree): ?string
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->dir . '/' . $tree);

        return CoverageGateCommand::specDigest(OpenApiSpecLoader::load('api'));
    }

    /** @param array<string, mixed>|list<mixed>|string $document */
    private function writeJson(string $file, array|string $document): void
    {
        $path = $this->dir . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, recursive: true);
        }
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function readJson(string $file): array
    {
        $decoded = json_decode((string) file_get_contents($this->dir . '/' . $file), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> */
        return $decoded;
    }

    /** @param list<Exchange> $exchanges */
    private function validate(string $tree, array $exchanges): void
    {
        OpenApiSpecLoader::configure($this->dir . '/' . $tree);
        $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
        foreach ($exchanges as $exchange) {
            $outcome = $validator->validate($exchange['spec'], 'GET', $exchange['path'], 200, DecodedBody::fromLegacy(DecodedBody::decodeJson($exchange['json'])), 'application/json')->outcome();
            $this->assertSame(OpenApiValidationOutcome::Success, $outcome, "{$tree}: {$exchange['json']}");
        }
    }

    /**
     * @param list<Exchange> $exchanges
     * @param list<string> $specs
     */
    private function collectSequentially(string $tree, array $exchanges, bool $specDigest = true, array $specs = ['api'], ?string $sdkOnly = null): void
    {
        $this->resetProcessState();
        $this->validate($tree, $exchanges);
        $this->recordSdk($sdkOnly);
        $subscriber = new CoverageReportSubscriber(
            specs: $specs,
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (): void {},
            exitHandler: static function (): void {},
            jsonOutput: $this->dir . '/coverage.json',
            specDigest: $specDigest,
        );
        ob_start();
        $subscriber->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
        ob_get_clean();
        self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($this->dir . '/coverage.json'));
    }

    /**
     * One worker per entry, then a merge that loads the specs from `$mergeFrom`.
     *
     * @param list<array{string, ?Exchange, bool}> $workers tree, exchange, `coverage.spec_digest`
     * @param list<string> $specs
     * @param null|callable(array<string, mixed>): array<string, mixed> $editSidecar applied to each sidecar before the merge
     *
     * @return list<array<string, mixed>> the sidecars
     */
    private function collectInWorkers(array $workers, string $mergeFrom, array $specs = ['api'], ?callable $editSidecar = null, int $mergeExit = CoverageMergeCommand::EXIT_OK, ?string $sdkOnly = null): array
    {
        foreach ($workers as $i => [$tree, $exchange, $specDigest]) {
            $this->resetProcessState();
            $this->validate($tree, $exchange === null ? [] : [$exchange]);
            $this->recordSdk($sdkOnly);
            putenv('GESSO_SIDECAR_TOKEN=w' . $i);
            (new CoverageReportSubscriber(
                specs: $specs,
                outputFile: null,
                consoleOutput: ConsoleOutput::DEFAULT,
                githubSummaryPath: null,
                stderrWriter: static function (): void {},
                sidecarDir: $this->dir . '/sidecars',
                specDigest: $specDigest,
            ))->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
            putenv('GESSO_SIDECAR_TOKEN');
        }
        $sidecars = [];
        foreach (glob($this->dir . '/sidecars/*.json') ?: [] as $file) {
            $decoded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            $sidecars[] = $decoded;
            if ($editSidecar !== null) {
                file_put_contents($file, json_encode($editSidecar($decoded), JSON_THROW_ON_ERROR));
            }
        }
        $this->assertCount(count($workers), $sidecars);

        $this->resetProcessState();
        $stderr = '';
        $exit = (new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
            stdoutWriter: static function (): void {},
        ))->run([
            'sidecar_dir' => $this->dir . '/sidecars',
            'spec_base_path' => $this->dir . '/' . $mergeFrom,
            'specs' => $specs,
            'json_output' => $this->dir . '/coverage.json',
            'console_output' => ConsoleOutput::DEFAULT->value,
            'github_step_summary' => '',
            'cleanup' => true,
        ]);
        $this->assertSame($mergeExit, $exit, $stderr);
        if ($mergeExit !== CoverageMergeCommand::EXIT_OK) {
            $this->assertStringContainsString('"specDigests"', $stderr);

            return $sidecars;
        }
        self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($this->dir . '/coverage.json'));

        return $sidecars;
    }

    /** @return array{int, string} exit code and report */
    private function gate(bool $requireSpecDigest = false, string $format = 'text', string $spec = 'api', string $base = 'base'): array
    {
        $this->resetProcessState();
        $out = '';
        $options = [
            'base_spec' => "{$this->dir}/{$base}/{$spec}.json",
            'spec' => "{$this->dir}/head/{$spec}.json",
            'coverage' => $this->dir . '/coverage.json',
            'format' => $format,
            'invalid_options' => [],
        ];
        if ($requireSpecDigest) {
            $options['require_spec_digest'] = true;
        }
        $exit = (new CoverageGateCommand(
            static function (string $message) use (&$out): void {
                $out .= $message;
            },
            static function (): void {},
        ))->run($options);

        return [$exit, $out];
    }

    /** An SDK round-trip on `$spec`, which then has no HTTP observation. */
    private function recordSdk(?string $spec): void
    {
        if ($spec !== null) {
            SdkExerciseCoverageTracker::current()->recordOn($spec, 'GET', '/pets', '200', 'application/json');
        }
    }

    private function resetProcessState(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        SchemaBranchTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        Deprecations::resetForTesting();
    }
}
