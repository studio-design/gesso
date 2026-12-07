<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Compatibility;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Cli\BaselineDiffCommand;
use Studio\Gesso\Cli\ConfigMigrateCommand;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Cli\ExplainCommand;
use Studio\Gesso\Cli\FuzzExportCommand;
use Studio\Gesso\Cli\StubsCommand;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\JsonValidationResultRenderer;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Integration\ConfigMigrateCliIntegrationTest;
use Studio\Gesso\Tests\Integration\Laravel\GessoConfigMigrateCommandIntegrationTest;
use Studio\Gesso\Tests\Integration\Laravel\OpenApiRoutesCommandIntegrationTest;
use Studio\Gesso\Tests\Unit\Cli\BaselineDiffCommandTest;
use Studio\Gesso\Tests\Unit\Cli\CoverageGateCommandTest;
use Studio\Gesso\Tests\Unit\Cli\DoctorCommandTest;
use Studio\Gesso\Tests\Unit\Cli\ExplainCommandTest;
use Studio\Gesso\Tests\Unit\Cli\FuzzExportCommandTest;
use Studio\Gesso\Tests\Unit\Cli\StubsCommandTest;
use Studio\Gesso\Tests\Unit\Coverage\CoverageMergeCommandTest;
use Studio\Gesso\Tests\Unit\Coverage\JsonCoverageRendererTest;
use Studio\Gesso\Tests\Unit\JsonValidationResultRendererTest;
use Studio\Gesso\Tests\Unit\Laravel\LaravelRouteParityAnalyzerTest;
use Studio\Gesso\Tests\Unit\PHPUnit\CoverageReportSubscriberThresholdTest;
use Studio\Gesso\Tests\Unit\ValidatesOpenApiSchemaJsonOutputTest;

use function basename;
use function class_uses;
use function dirname;
use function file_get_contents;
use function glob;
use function json_decode;
use function json_encode;
use function preg_match;
use function sprintf;

/**
 * The published JSON Schemas in `docs/schemas/` (issue #777): one per
 * versioned JSON output document, each checked against real output by the
 * tests listed in {@see self::DOCUMENTS}.
 */
final class JsonDocumentSchemasTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    /** Every 3.x release keeps serving `/3.x/`, so a schema `$id` stays resolvable after v4. */
    private const string ID_BASE = 'https://studio-design.github.io/gesso/3.x/schemas/';

    /**
     * Current documents: the `schema_version` producers emit today, and the
     * entry points whose tests validate real output against the schema.
     *
     * @var array<string, array{int, list<array{class-string<TestCase>, string}>}>
     */
    private const array DOCUMENTS = [
        'coverage' => [JsonCoverageRenderer::SCHEMA_VERSION, [
            [JsonCoverageRendererTest::class, 'render_emits_per_spec_aggregates_and_endpoints'],
            [CoverageReportSubscriberThresholdTest::class, 'persistent_json_output_receives_sdk_results_without_http_results'],
            [CoverageMergeCommandTest::class, 'writes_json_to_configured_path'],
            [CoverageMergeCommandTest::class, 'format_json_without_output_file_writes_the_json_report_to_stdout'],
        ]],
        'validation' => [JsonValidationResultRenderer::SCHEMA_VERSION, [
            [JsonValidationResultRendererTest::class, 'failure_serialises_issues_with_all_fields'],
            [ValidatesOpenApiSchemaJsonOutputTest::class, 'response_assertion_failure_renders_the_json_document_after_the_header'],
        ]],
        'doctor' => [DoctorCommand::JSON_SCHEMA_VERSION, [
            [DoctorCommandTest::class, 'http_bearer_with_uppercase_scheme_is_not_reported_as_skipped'],
        ]],
        'coverage-gate' => [CoverageGateCommand::JSON_SCHEMA_VERSION, [
            [CoverageGateCommandTest::class, 'json_format_reports_the_touched_operations'],
        ]],
        'baseline-diff' => [BaselineDiffCommand::JSON_SCHEMA_VERSION, [
            [BaselineDiffCommandTest::class, 'json_report_for_violations'],
            [BaselineDiffCommandTest::class, 'json_report_for_coverage'],
        ]],
        'stubs' => [StubsCommand::JSON_SCHEMA_VERSION, [
            [StubsCommandTest::class, 'json_format_lists_written_skipped_and_not_stubbed'],
        ]],
        'explain' => [ExplainCommand::JSON_SCHEMA_VERSION, [
            [ExplainCommandTest::class, 'explains_one_code_as_json'],
            [ExplainCommandTest::class, 'lists_every_code_without_an_argument'],
        ]],
        'config-migrate' => [ConfigMigrateCommand::JSON_SCHEMA_VERSION, [
            [ConfigMigrateCliIntegrationTest::class, 'every_fixture_project_migrates'],
            [GessoConfigMigrateCommandIntegrationTest::class, 'artisan_forwards_the_json_format'],
        ]],
        'fuzz-export' => [FuzzExportCommand::JSON_SCHEMA_VERSION, [
            [FuzzExportCommandTest::class, 'the_seed_reaches_every_case'],
        ]],
        // RouteParityResult::jsonSerialize() emits the literal 2.
        'laravel-routes' => [2, [
            [OpenApiRoutesCommandIntegrationTest::class, 'json_output_is_versioned_and_supports_multiple_specs'],
            [LaravelRouteParityAnalyzerTest::class, 'ambiguous_and_unsupported_rows_match_the_published_schema'],
        ]],
    ];

    /** @return iterable<string, array{string, int, list<array{class-string<TestCase>, string}>}> */
    public static function provideEvery_current_document_has_a_schema_checked_against_real_outputCases(): iterable
    {
        foreach (self::DOCUMENTS as $document => [$version, $entryPoints]) {
            yield $document => [$document, $version, $entryPoints];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function schemaFiles(): iterable
    {
        foreach (glob(dirname(__DIR__, 3) . '/docs/schemas/*') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    /** @param list<array{class-string<TestCase>, string}> $entryPoints */
    #[Test]
    #[DataProvider('provideEvery_current_document_has_a_schema_checked_against_real_outputCases')]
    public function every_current_document_has_a_schema_checked_against_real_output(string $document, int $version, array $entryPoints): void
    {
        $this->assertFileExists(self::jsonDocumentSchemaFile($document, $version));
        foreach ($entryPoints as [$class, $method]) {
            $reflection = new ReflectionClass($class);
            $this->assertTrue($reflection->hasMethod($method), "{$class}::{$method}() is gone");
            $this->assertContains(AssertsJsonDocumentSchema::class, class_uses($class));
            $this->assertStringContainsString(
                "assertMatchesPublishedSchema('{$document}'",
                (string) file_get_contents((string) $reflection->getFileName()),
                "{$class} does not validate {$document} output",
            );
        }
    }

    #[Test]
    #[DataProvider('schemaFiles')]
    public function every_schema_file_names_its_dialect_id_and_version(string $file): void
    {
        $name = basename($file);
        $this->assertSame(1, preg_match('/\A([a-z-]+)\.v(\d+)\.schema\.json\z/', $name, $match), "{$name} is not <document>.v<N>.schema.json");
        $this->assertArrayHasKey($match[1], self::DOCUMENTS, "{$name} describes no current document");

        $schema = self::publishedJsonDocumentSchema($match[1], (int) $match[2]);
        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $schema->{'$schema'} ?? null);
        $this->assertSame(self::ID_BASE . $name, $schema->{'$id'} ?? null);
        $this->assertSame((int) $match[2], $schema->properties->schema_version->const ?? null);
        $this->assertNotEmpty($schema->title ?? null);
        $this->assertNotEmpty($schema->description ?? null);
        $this->assertNotSame([], self::jsonDocumentSchemaErrors($schema, '{}'), "{$name} accepts {}");
    }

    #[Test]
    public function the_published_schema_stays_open_and_typed(): void
    {
        $schema = self::publishedJsonDocumentSchema('validation', 1);

        $this->assertSame([], self::jsonDocumentSchemaErrors($schema, self::sample(static function (object $doc): void {})));
        $this->assertSame([], self::jsonDocumentSchemaErrors($schema, self::sample(static function (object $doc): void {
            $doc->added_later = true;
            $doc->issues[0]->added_later = true;
        })));
        $this->assertNotSame([], self::jsonDocumentSchemaErrors($schema, self::sample(static function (object $doc): void {
            $doc->outcome = 1;
        })));
    }

    #[Test]
    public function the_producer_check_rejects_undeclared_and_missing_fields(): void
    {
        $schema = self::closedJsonDocumentSchema(self::publishedJsonDocumentSchema('validation', 1), []);

        $this->assertSame([], self::jsonDocumentSchemaErrors($schema, self::sample(static function (object $doc): void {})));
        $this->assertNotSame([], self::jsonDocumentSchemaErrors($schema, self::sample(static function (object $doc): void {
            $doc->added_later = true;
        })));
        $this->assertNotSame([], self::jsonDocumentSchemaErrors($schema, self::sample(static function (object $doc): void {
            $doc->issues[0]->added_later = true;
        })));
        $this->assertNotSame([], self::jsonDocumentSchemaErrors($schema, self::sample(static function (object $doc): void {
            unset($doc->truncated);
        })));
    }

    /** Documents an older release produced under the same `schema_version`. */
    #[Test]
    public function documents_from_the_first_release_of_each_version_still_validate(): void
    {
        $fixtures = dirname(__DIR__, 2) . '/fixtures/compatibility/';

        $this->assertSame([], self::jsonDocumentSchemaErrors(
            self::publishedJsonDocumentSchema('coverage', 3),
            (string) file_get_contents($fixtures . 'v2.3-coverage-sample.json'),
        ));
        $this->assertSame([], self::jsonDocumentSchemaErrors(
            self::publishedJsonDocumentSchema('validation', 1),
            (string) file_get_contents($fixtures . 'v2.3-validation-sample.json'),
        ));
    }

    #[Test]
    public function committed_samples_match_the_current_producer(): void
    {
        $root = dirname(__DIR__, 3);

        self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($root . '/docs/samples/coverage.json'));
        self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($root . '/tests/fixtures/compatibility/v3-coverage-report.json'));
        self::assertMatchesPublishedSchema('validation', (string) file_get_contents($root . '/docs/samples/validation.json'));
        self::assertMatchesPublishedSchema('laravel-routes', (string) file_get_contents($root . '/tests/fixtures/compatibility/v2-laravel-route-parity.json'));
    }

    /** New state values are additive within coverage v3 (docs/coverage-json-schema.md). */
    #[Test]
    public function coverage_accepts_state_values_added_later(): void
    {
        $report = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/compatibility/v3-coverage-report.json'), false, flags: JSON_THROW_ON_ERROR);
        $endpoint = $report->specs->front->endpoints[0];
        $endpoint->endpoint_state = 'added-later';
        $endpoint->responses[0]->response_state = 'added-later';

        $this->assertSame([], self::jsonDocumentSchemaErrors(
            self::publishedJsonDocumentSchema('coverage', 3),
            json_encode($report, JSON_THROW_ON_ERROR),
        ));
    }

    #[Test]
    #[DataProvider('schemaFiles')]
    public function the_cli_reference_and_llms_txt_link_every_schema(string $file): void
    {
        $root = dirname(__DIR__, 3);
        $name = basename($file);

        $this->assertStringContainsString("(schemas/{$name})", (string) file_get_contents($root . '/docs/cli.md'));
        $this->assertStringContainsString(
            sprintf('(https://studio-design.github.io/gesso/schemas/%s)', $name),
            (string) file_get_contents($root . '/docs/public/llms.txt'),
        );
    }

    /** @param callable(object): void $mutate */
    private static function sample(callable $mutate): string
    {
        $document = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/docs/samples/validation.json'), false, flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($document);
        $mutate($document);

        return json_encode($document, JSON_THROW_ON_ERROR);
    }
}
