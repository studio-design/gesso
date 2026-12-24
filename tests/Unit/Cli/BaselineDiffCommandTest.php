<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\BaselineDiffCommand;
use Studio\Gesso\Internal\ToolVersion;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;

use function array_merge;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function json_encode;
use function mkdir;
use function rmdir;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

class BaselineDiffCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const VIOLATION = [
        'spec' => 'front',
        'method' => 'GET',
        'path' => '/v1/pets',
        'status_code' => '200',
        'content_type' => 'application/json',
        'category' => 'response.body',
        'parameter' => null,
        'instance_path' => '/data/*/id',
        'keyword' => 'type',
    ];
    private const COVERAGE = [
        'spec' => 'front',
        'method' => 'GET',
        'path' => '/v1/pets',
        'status' => '200',
        'content_type' => 'application/json',
    ];
    private string $workDir;
    private string $stdout = '';
    private string $stderr = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/gesso-baseline-diff-' . uniqid('', true);
        mkdir($this->workDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workDir . '/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->workDir);
        parent::tearDown();
    }

    /** @return iterable<string, array{0: string}> */
    public static function provideKinds(): iterable
    {
        yield 'violations' => ['violations'];
        yield 'coverage' => ['coverage'];
    }

    /** @return iterable<string, array{0: string, 1: array<string, null|string>, 2: array<string, null|string>, 3: int}> */
    public static function provideEntries_compare_after_normalisationCases(): iterable
    {
        yield 'fixed method casing' => ['violations', ['method' => 'get'], ['method' => 'GET'], 0];
        yield 'coverage fixed method casing' => ['coverage', ['method' => 'get'], ['method' => 'GET'], 0];
        yield 'numeric instance path segment' => ['violations', ['instance_path' => '/data/0/id'], ['instance_path' => '/data/*/id'], 0];
        yield 'custom method is case-sensitive' => ['violations', ['method' => 'COPY'], ['method' => 'copy'], 1];
        yield 'null instance path is not the root' => ['violations', ['instance_path' => null], ['instance_path' => ''], 1];
        yield 'coverage empty content type is not the wildcard' => ['coverage', ['content_type' => ''], ['content_type' => '*'], 1];
    }

    /** @return iterable<string, array{0: string}> */
    public static function provideAllow_growth_takes_no_valueCases(): iterable
    {
        foreach (['', 'off', 'FALSE', '1'] as $value) {
            yield "={$value}" => [$value];
        }
    }

    /** @return iterable<string, array{0: list<string>, 1: string}> */
    public static function provideUsage_errors_exit_two_with_empty_stdoutCases(): iterable
    {
        yield 'missing base' => [['--head=head.json'], '--base is required.'];
        yield 'missing head' => [['--base=base.json'], '--head is required.'];
        yield 'bare base' => [['--base', '--head=head.json'], 'Unknown argument(s): --base (requires a value)'];
        yield 'bare output file' => [['--base=base.json', '--head=head.json', '--output-file'], 'Unknown argument(s): --output-file (requires a value)'];
        yield 'unknown flag' => [['--base=base.json', '--head=head.json', '--nope'], 'Unknown argument(s): --nope'];
        yield 'positional' => [['--base=base.json', '--head=head.json', 'extra'], 'Unknown argument(s): extra'];
        yield 'format' => [['--base=base.json', '--head=head.json', '--format=xml'], 'Unsupported --format=xml.'];
    }

    /** @return iterable<string, array{0: ?string, 1: string}> */
    public static function provideA_broken_file_names_the_flag_that_failedCases(): iterable
    {
        yield 'nonexistent' => [null, 'Could not read baseline file: '];
        yield 'zero bytes' => ['', 'Baseline file is not valid JSON: '];
        yield 'invalid json' => ['{', 'Baseline file is not valid JSON: '];
        yield 'neither key' => ['{"violations":[]}', 'not a Gesso baseline file: expected "baseline_version" or "coverage_baseline_version".'];
        yield 'both keys' => ['{"baseline_version":1,"violations":[],"coverage_baseline_version":1,"uncovered_responses":[]}', 'has both "baseline_version" and "coverage_baseline_version"; a baseline file is one kind.'];
        yield 'violation version 2' => ['{"baseline_version":2,"violations":[]}', 'Unsupported baseline_version: expected 1.'];
        yield 'coverage version 2' => ['{"coverage_baseline_version":2,"uncovered_responses":[]}', 'Unsupported coverage_baseline_version: expected 1.'];
        yield 'unknown entry field' => [
            '{"baseline_version":1,"violations":[{"spec":"front","method":"GET","path":"/","category":"x","extra":"y"}]}',
            'Baseline violation #0 has unknown field(s): extra.',
        ];
    }

    #[Test]
    public function parses_every_supported_flag(): void
    {
        $this->assertSame(
            [
                'invalid_options' => [],
                'base' => 'base.json',
                'head' => 'head.json',
                'allow_growth' => true,
                'format' => 'json',
                'output_file' => 'build/diff.json',
            ],
            BaselineDiffCommand::parseArgv([
                '--base=base.json',
                '--head=head.json',
                '--allow-growth',
                '--format=json',
                '--output-file=build/diff.json',
            ]),
        );
    }

    #[Test]
    #[DataProvider('provideKinds')]
    public function identical_files_pass(string $kind): void
    {
        $entry = self::entry($kind);
        $this->write('base.json', $kind, [$entry]);
        $this->write('head.json', $kind, [$entry]);

        $this->assertSame(0, $this->diff());
        $label = $kind === 'violations' ? 'violation' : 'coverage';
        $this->assertSame("[Gesso] {$label} baseline: no entries added against the base (1 -> 1 entries, 0 removed).\n", $this->stdout);
        $this->assertSame('', $this->stderr);
    }

    #[Test]
    public function an_added_violation_fails_with_the_entry_named(): void
    {
        $this->write('base.json', 'violations', []);
        $this->write('head.json', 'violations', [self::VIOLATION]);

        $this->assertSame(1, $this->diff());
        $this->assertSame(
            "[Gesso] violation baseline: 1 entry added against the base (0 -> 1 entries, 0 removed).\n"
                . "\nAdded:\n"
                . "  + [front] GET /v1/pets status=200 content-type=application/json response.body instance_path=/data/*/id keyword=type\n"
                . "\n[GSO407] A baseline gains entries only by an approved decision. Fix the listed violation and remove the entry; a maintainer can allow intended growth with --allow-growth.\n",
            $this->stdout,
        );
        $this->assertSame('', $this->stderr);
    }

    #[Test]
    public function an_added_coverage_entry_fails_with_the_entry_named(): void
    {
        $this->write('base.json', 'coverage', []);
        $this->write('head.json', 'coverage', [self::COVERAGE]);

        $this->assertSame(1, $this->diff());
        $this->assertStringContainsString("  + [front] GET /v1/pets status=200 content-type=application/json\n", $this->stdout);
        $this->assertStringContainsString('[GSO407] A baseline gains entries only by an approved decision. Cover the listed response with a test and remove the entry;', $this->stdout);
        $this->assertSame('', $this->stderr);
    }

    #[Test]
    #[DataProvider('provideKinds')]
    public function removed_entries_pass_and_are_counted_not_listed(string $kind): void
    {
        $this->write('base.json', $kind, [self::entry($kind), self::entry($kind, ['path' => '/v1/owners'])]);
        $this->write('head.json', $kind, [self::entry($kind)]);

        $this->assertSame(0, $this->diff());
        $this->assertStringContainsString('no entries added against the base (2 -> 1 entries, 1 removed).', $this->stdout);
        $this->assertStringNotContainsString('/v1/owners', $this->stdout);
    }

    #[Test]
    #[DataProvider('provideKinds')]
    public function removing_five_and_adding_one_fails(string $kind): void
    {
        $base = [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $base[] = self::entry($kind, ['path' => "/{$name}"]);
        }
        $this->write('base.json', $kind, $base);
        $this->write('head.json', $kind, [self::entry($kind, ['path' => '/new'])]);

        $this->assertSame(1, $this->diff());
        $this->assertStringContainsString('1 entry added against the base (5 -> 1 entries, 5 removed).', $this->stdout);
    }

    /**
     * @param array<string, null|string> $baseOverride
     * @param array<string, null|string> $headOverride
     */
    #[Test]
    #[DataProvider('provideEntries_compare_after_normalisationCases')]
    public function entries_compare_after_normalisation(string $kind, array $baseOverride, array $headOverride, int $exit): void
    {
        $this->write('base.json', $kind, [self::entry($kind, $baseOverride)]);
        $this->write('head.json', $kind, [self::entry($kind, $headOverride)]);

        $this->assertSame($exit, $this->diff());
    }

    #[Test]
    public function an_omitted_instance_path_equals_null(): void
    {
        $omitted = self::VIOLATION;
        unset($omitted['instance_path']);
        $this->write('base.json', 'violations', [self::entry('violations', ['instance_path' => null])]);
        $this->write('head.json', 'violations', [$omitted]);

        $this->assertSame(0, $this->diff());
    }

    #[Test]
    #[DataProvider('provideKinds')]
    public function reordered_and_duplicated_entries_pass(string $kind): void
    {
        $a = self::entry($kind, ['path' => '/a']);
        $b = self::entry($kind, ['path' => '/b']);
        $this->write('base.json', $kind, [$a, $b]);
        $this->write('head.json', $kind, [$b, $a, $b]);

        $this->assertSame(0, $this->diff());
        $this->assertStringContainsString('(2 -> 2 entries, 0 removed)', $this->stdout);
    }

    #[Test]
    public function allow_growth_lists_the_entries_and_passes(): void
    {
        $this->write('base.json', 'violations', []);
        $this->write('head.json', 'violations', [self::VIOLATION]);

        $this->assertSame(0, $this->diff(['--allow-growth']));
        $this->assertStringContainsString('  + [front] GET /v1/pets', $this->stdout);
        $this->assertStringEndsWith("\nGrowth allowed by --allow-growth.\n", $this->stdout);
        $this->assertStringNotContainsString('GSO407', $this->stdout);

        $this->stdout = '';
        $this->assertSame(0, $this->diff(['--allow-growth', '--format=json']));
        $json = self::decode($this->stdout);
        $this->assertTrue($json['allow_growth']);
        $this->assertNull($json['code']);
        $this->assertNull($json['docs_url']);
    }

    #[Test]
    #[DataProvider('provideAllow_growth_takes_no_valueCases')]
    public function allow_growth_takes_no_value(string $value): void
    {
        $this->write('base.json', 'violations', []);
        $this->write('head.json', 'violations', [self::VIOLATION]);

        $this->assertSame(2, $this->diff(["--allow-growth={$value}"]));
        $this->assertSame('', $this->stdout);
        $this->assertStringContainsString("[Gesso] Unknown argument(s): --allow-growth={$value} (takes no value)", $this->stderr);
    }

    #[Test]
    public function allow_growth_does_not_hide_input_or_output_errors(): void
    {
        $this->write('head.json', 'violations', [self::VIOLATION]);
        $this->assertSame(2, $this->diff(['--allow-growth']));

        $this->write('base.json', 'violations', []);
        $this->assertSame(2, $this->diff(['--allow-growth', '--output-file=' . $this->workDir . '/missing/report.txt']));
        $this->assertStringContainsString('Cannot write --output-file:', $this->stderr);
    }

    #[Test]
    public function json_report_for_violations(): void
    {
        $shared = self::entry('violations', ['path' => '/a']);
        $removed = self::entry('violations', ['path' => '/old']);
        $this->write('base.json', 'violations', [$shared, $removed]);
        $this->write('head.json', 'violations', [$shared, self::VIOLATION]);

        $this->assertSame(1, $this->diff(['--format=json']));
        self::assertMatchesPublishedSchema('baseline-diff', $this->stdout);
        $this->assertSame('', $this->stderr);
        $this->assertSame(
            json_encode([
                'schema_version' => 1,
                'tool' => ['name' => 'studio-design/gesso', 'version' => ToolVersion::resolve()],
                'kind' => 'violations',
                'summary' => ['base' => 2, 'head' => 2, 'added' => 1, 'removed' => 1],
                'allow_growth' => false,
                'code' => 'GSO407',
                'docs_url' => 'https://studio-design.github.io/gesso/3.x/failure-codes#gso407',
                'added' => [self::VIOLATION],
                'removed' => [$removed],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            $this->stdout,
        );
    }

    #[Test]
    public function json_schema_takes_the_entry_shape_from_the_report_kind(): void
    {
        $this->write('base.json', 'violations', []);
        $this->write('head.json', 'violations', [self::VIOLATION]);
        $this->assertSame(1, $this->diff(['--format=json']));
        $schema = self::publishedJsonDocumentSchema('baseline-diff', 1);
        $this->assertSame([], self::jsonDocumentSchemaErrors($schema, $this->stdout));

        $document = self::decode($this->stdout);
        $document['added'] = [self::COVERAGE];
        $swapped = json_encode($document, JSON_THROW_ON_ERROR);

        $this->assertNotSame([], self::jsonDocumentSchemaErrors($schema, $swapped));

        // An unknown kind would select no entry shape, so it fails instead.
        $document = self::decode($this->stdout);
        $document['kind'] = 'violation';
        $this->assertNotSame([], self::jsonDocumentSchemaErrors($schema, json_encode($document, JSON_THROW_ON_ERROR)));
    }

    #[Test]
    public function json_report_for_coverage(): void
    {
        // The shared entry sorts first, so a filter without array_values()
        // would leave index 1 and encode `added` as an object.
        $shared = self::entry('coverage', ['path' => '/a']);
        $this->write('base.json', 'coverage', [$shared]);
        $this->write('head.json', 'coverage', [$shared, self::COVERAGE]);

        $this->assertSame(1, $this->diff(['--format=json']));
        self::assertMatchesPublishedSchema('baseline-diff', $this->stdout);
        $this->assertSame(
            json_encode([
                'schema_version' => 1,
                'tool' => ['name' => 'studio-design/gesso', 'version' => ToolVersion::resolve()],
                'kind' => 'coverage',
                'summary' => ['base' => 1, 'head' => 2, 'added' => 1, 'removed' => 0],
                'allow_growth' => false,
                'code' => 'GSO407',
                'docs_url' => 'https://studio-design.github.io/gesso/3.x/failure-codes#gso407',
                'added' => [self::COVERAGE],
                'removed' => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            $this->stdout,
        );
    }

    #[Test]
    public function output_file_receives_the_report(): void
    {
        $this->write('base.json', 'violations', []);
        $this->write('head.json', 'violations', [self::VIOLATION]);
        $this->diff();
        $expected = $this->stdout;
        $this->stdout = '';

        $this->assertSame(1, $this->diff(['--output-file=' . $this->workDir . '/report.txt']));
        $this->assertSame('', $this->stdout);
        $this->assertSame($expected, file_get_contents($this->workDir . '/report.txt'));
    }

    #[Test]
    public function output_file_must_not_overwrite_an_input(): void
    {
        $this->write('base.json', 'violations', []);
        $this->write('head.json', 'violations', [self::VIOLATION]);
        $before = file_get_contents($this->workDir . '/head.json');

        symlink($this->workDir . '/head.json', $this->workDir . '/link.json');

        foreach (['base.json', 'head.json', './head.json', 'link.json'] as $input) {
            $this->stderr = '';
            $this->assertSame(2, $this->diff(['--output-file=' . $this->workDir . '/' . $input]), $input);
            $this->assertStringContainsString('--output-file must not be the --base or --head file.', $this->stderr, $input);
        }
        $this->assertSame($before, file_get_contents($this->workDir . '/head.json'));
    }

    #[Test]
    public function entry_fields_cannot_start_a_log_line(): void
    {
        $this->write('base.json', 'violations', []);
        $this->write('head.json', 'violations', [self::entry('violations', ['keyword' => "type\n::error::x\x1b[2J"])]);

        $this->assertSame(1, $this->diff());
        $this->assertStringContainsString("keyword=type?::error::x?[2J\n", $this->stdout);
        $this->assertStringNotContainsString("\n::error::", $this->stdout);
    }

    /** @param list<string> $args */
    #[Test]
    #[DataProvider('provideUsage_errors_exit_two_with_empty_stdoutCases')]
    public function usage_errors_exit_two_with_empty_stdout(array $args, string $message): void
    {
        $this->assertSame(2, (new BaselineDiffCommand($this->stdoutWriter(), $this->stderrWriter()))->run(BaselineDiffCommand::parseArgv($args)));
        $this->assertSame('', $this->stdout);
        $this->assertStringContainsString('[Gesso] ' . $message, $this->stderr);
    }

    #[Test]
    #[DataProvider('provideA_broken_file_names_the_flag_that_failedCases')]
    public function a_broken_file_names_the_flag_that_failed(?string $contents, string $message): void
    {
        foreach (['base', 'head'] as $broken) {
            $this->stdout = $this->stderr = '';
            $valid = $broken === 'base' ? 'head' : 'base';
            $this->write("{$valid}.json", 'violations', []);
            @unlink($this->workDir . "/{$broken}.json");
            if ($contents !== null) {
                file_put_contents($this->workDir . "/{$broken}.json", $contents);
            }

            $this->assertSame(2, $this->diff(), $broken);
            $this->assertSame('', $this->stdout, $broken);
            $this->assertStringContainsString("[Gesso] [GSO010] --{$broken} ({$this->workDir}/{$broken}.json): {$message}", $this->stderr, $broken);
        }
    }

    #[Test]
    public function different_kinds_are_a_usage_error(): void
    {
        $this->write('base.json', 'violations', []);
        $this->write('head.json', 'coverage', []);
        $this->assertSame(2, $this->diff());
        $this->assertStringContainsString('[Gesso] --base is a violation baseline but --head is a coverage baseline.', $this->stderr);

        $this->write('base.json', 'coverage', []);
        $this->write('head.json', 'violations', []);
        $this->assertSame(2, $this->diff());
        $this->assertStringContainsString('[Gesso] --base is a coverage baseline but --head is a violation baseline.', $this->stderr);
        $this->assertSame('', $this->stdout);
    }

    /**
     * @param array<string, null|string> $override
     *
     * @return array<string, null|string>
     */
    private static function entry(string $kind, array $override = []): array
    {
        return array_merge($kind === 'violations' ? self::VIOLATION : self::COVERAGE, $override);
    }

    /** @return array<string, mixed> */
    private static function decode(string $json): array
    {
        return self::assertMatchesPublishedSchema('baseline-diff', $json);
    }

    /** @param list<array<string, null|string>> $entries */
    private function write(string $name, string $kind, array $entries): void
    {
        $document = $kind === 'violations'
            ? ['baseline_version' => 1, 'violations' => $entries]
            : ['coverage_baseline_version' => 1, 'uncovered_responses' => $entries];
        file_put_contents($this->workDir . '/' . $name, json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $extra */
    private function diff(array $extra = []): int
    {
        $command = new BaselineDiffCommand($this->stdoutWriter(), $this->stderrWriter());

        return $command->run(BaselineDiffCommand::parseArgv([
            '--base=' . $this->workDir . '/base.json',
            '--head=' . $this->workDir . '/head.json',
            ...$extra,
        ]));
    }

    /** @return callable(string): void */
    private function stdoutWriter(): callable
    {
        return function (string $message): void {
            $this->stdout .= $message;
        };
    }

    /** @return callable(string): void */
    private function stderrWriter(): callable
    {
        return function (string $message): void {
            $this->stderr .= $message;
        };
    }
}
