<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\FuzzExportCommand;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Helpers\ReportsFormTargets;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function get_resources;
use function in_array;
use function is_string;
use function json_decode;
use function json_encode;
use function str_repeat;
use function strlen;
use function strtolower;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class FuzzExportCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    use ReportsFormTargets;

    private const FIXTURE = __DIR__ . '/../../fixtures/specs/fuzz-export.json';
    private const GENERATION_FAILURES = __DIR__ . '/../../fixtures/specs/fuzz-export-generation-failures.json';
    private const OPERATION_IDS = __DIR__ . '/../../fixtures/specs/fuzz-export-operation-ids.json';
    private string $stdout = '';
    private string $stderr = '';

    protected function setUp(): void
    {
        OpenApiSpecLoader::reset();
        SdkExerciseCoverageTracker::resetCurrent();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        SdkExerciseCoverageTracker::resetCurrent();
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function provideUsage_errors_exit_2Cases(): iterable
    {
        yield 'missing spec' => [[], '--spec is required.'];
        yield 'unknown flag' => [['--spec=' . self::FIXTURE, '--nope'], 'Unknown argument(s): --nope'];
        yield 'format' => [['--spec=' . self::FIXTURE, '--format=jsonl'], 'Unsupported --format=jsonl.'];
        yield 'side' => [['--spec=' . self::FIXTURE, '--side=all'], 'Unsupported --side=all.'];
        yield 'seed' => [['--spec=' . self::FIXTURE, '--seed=x'], '--seed must be an integer.'];
        yield 'cases' => [['--spec=' . self::FIXTURE, '--cases=0'], '--cases must be an integer of at least 1.'];
        yield 'unreadable spec' => [['--spec=/nonexistent/openapi.json'], 'Spec is not a readable file'];
        yield 'unwritable output' => [['--spec=' . self::FIXTURE, '--output-file=/nonexistent/out.json'], 'Cannot write --output-file'];
        yield 'empty operation ID' => [['--spec=' . self::FIXTURE, '--operation-id='], '--operation-id requires an operation ID.'];
        yield 'operation ID without a value' => [['--spec=' . self::FIXTURE, '--operation-id'], '--operation-id requires an operation ID.'];
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function provideA_generation_failure_names_the_target_and_the_constraintCases(): iterable
    {
        yield 'unsatisfiable response' => ['responses', 'unsatisfiableResponse', [
            'Side: responses',
            'Method/path: GET /unsatisfiable',
            'Status: 400 (declared 4XX)',
            'Content type: application/problem+json',
            "OpenApiResponseExplorer::explore('fuzz-export-generation-failures', 'GET', '/unsatisfiable', 400, 'application/problem+json', seed: ",
            " at schema pointer '/properties/a~1b/m",
        ]];
        // The pointer is the pattern's own place in the schema, inside `allOf`.
        yield 'unsupported pattern in a response' => ['responses', 'unsupportedPattern', [
            'Side: responses',
            'Method/path: POST /unsupported-pattern',
            "Status: 200\n",
            'Content type: application/json',
            "Cause: keyword 'pattern' at schema pointer '/allOf/0/properties/value/pattern': ",
            '^(?=a)b$',
        ]];
        yield 'unsatisfiable request parameter' => ['requests', 'unsatisfiableParameter', [
            'Side: requests (valid cases)',
            'Method/path: GET /unsatisfiable-parameter',
            'Case: 0',
            "OpenApiEndpointExplorer::explore('fuzz-export-generation-failures', 'GET', '/unsatisfiable-parameter', cases: 1, seed: ",
            "Cause: keyword 'type' at schema pointer '/type' of query parameter 'limit': ",
        ]];
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideThe_export_is_one_pretty_printed_json_documentCases(): iterable
    {
        foreach (['fuzz-export', 'petstore-3.0', 'petstore-3.1'] as $fixture) {
            foreach (['both', 'responses', 'requests'] as $side) {
                yield "{$fixture}, {$side}" => [$fixture, $side];
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideEach_selected_operation_exports_exactly_its_rows_of_the_full_exportCases(): iterable
    {
        foreach (['fuzz-export', 'petstore-3.0', 'petstore-3.1'] as $fixture) {
            foreach (['both', 'responses', 'requests'] as $side) {
                yield "{$fixture}, {$side}" => [$fixture, $side];
            }
        }
        // Its responses are all bodiless, so only the request sides export.
        yield 'fuzz-parameter-styles, both' => ['fuzz-parameter-styles', 'both'];
        yield 'fuzz-parameter-styles, requests' => ['fuzz-parameter-styles', 'requests'];
    }

    /** @return iterable<string, array{string}> */
    public static function provideEach_target_is_the_one_php_replaysCases(): iterable
    {
        foreach (['fuzz-export', 'fuzz-export-targets', 'fuzz-escaped-names', 'fuzz-parameter-styles', 'fuzz-cookie-parameters', 'fuzz-wire-headers'] as $fixture) {
            yield $fixture => [$fixture];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function provideThe_validator_reports_the_target_of_each_invalid_form_rowCases(): iterable
    {
        foreach (['fuzz-export', 'fuzz-form-targets', 'fuzz-regression', 'contract-checks', 'consumer-fake', 'non-json-content-schema'] as $fixture) {
            yield $fixture => [$fixture];
        }
    }

    #[Test]
    public function the_same_spec_and_seed_give_identical_bytes(): void
    {
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::FIXTURE, '--cases=3']));
        $first = $this->stdout;

        $this->stdout = '';
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::FIXTURE, '--cases=3']));

        $this->assertSame($first, $this->stdout);
    }

    #[Test]
    public function the_seed_reaches_every_case(): void
    {
        $this->export(['--spec=' . self::FIXTURE, '--side=requests', '--cases=2', '--seed=7']);
        $document = $this->document();

        $this->assertSame(7, $document['seed']);
        $valid = array_values(array_filter(
            $document['requests'],
            static fn(array $record): bool => $record['kind'] === 'valid' && $record['path'] === '/prices',
        ));
        // The exported case is the one a PHP explorer replays from the same seed.
        OpenApiSpecLoader::configure(dirname(self::FIXTURE));
        $replayed = OpenApiEndpointExplorer::explore('fuzz-export', 'GET', '/prices', 2, $valid[0]['seed']);
        $this->assertSame($replayed->cases[1]->uri(), $valid[1]['uri']);
    }

    #[Test]
    public function responses_carry_the_declared_status_and_keep_empty_objects(): void
    {
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::FIXTURE, '--side=responses']));
        $document = $this->document();

        $this->assertSame([], $document['requests']);
        $response = $document['responses'][0];
        $this->assertSame(
            ['method', 'path', 'operation_id', 'status', 'declared_status', 'content_type', 'seed', 'case', 'pinned_branch', 'body'],
            array_keys($response),
        );
        $this->assertSame(['GET', '/prices', 'listPrices', 200, '200', 'application/json'], [
            $response['method'], $response['path'], $response['operation_id'],
            $response['status'], $response['declared_status'], $response['content_type'],
        ]);
        $this->assertStringContainsString('"meta": {}', $this->stdout);
        $this->assertCount(1, $document['skips']);
        $skip = $document['skips'][0];
        $this->assertSame(['response', 'GET', '/prices', 'listPrices', '204', null], [
            $skip['scope'], $skip['method'], $skip['path'], $skip['operation_id'], $skip['status'], $skip['content_type'],
        ]);
        $this->assertNotSame('', $skip['reason']);
        $this->assertStringContainsString('1 declared request or response shape(s) skipped', $this->stderr);
    }

    #[Test]
    public function the_export_records_no_sdk_exercise_coverage(): void
    {
        $this->export(['--spec=' . self::FIXTURE, '--side=responses']);

        $this->assertSame([], SdkExerciseCoverageTracker::current()->observationsForSpecOn('fuzz-export'));
    }

    #[Test]
    public function requests_send_no_body_as_null_and_forms_as_their_wire_string(): void
    {
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::FIXTURE, '--side=requests', '--cases=2']));
        $document = $this->document();

        $this->assertSame(['valid', 'invalid'], array_values(array_unique(array_column($document['requests'], 'kind'))));
        $this->assertStringContainsString('"headers": {}', $this->stdout);

        $forms = array_values(array_filter(
            $document['requests'],
            static fn(array $record): bool => $record['path'] === '/tokens',
        ));
        $this->assertSame('application/x-www-form-urlencoded', $forms[0]['content_type']);
        $this->assertSame('grant_type=client_credentials&scopes%5B0%5D=read&scopes%5B1%5D=write', $forms[0]['body']);
        // The missing-required-body probe goes out with no body at all.
        $removed = array_values(array_filter($forms, static fn(array $record): bool => $record['kind'] === 'invalid' && $record['body'] === null));
        $this->assertNotSame([], $removed);
        $this->assertNull($removed[0]['content_type']);

        $query = array_values(array_filter($document['requests'], static fn(array $record): bool => $record['path'] === '/prices'));
        $this->assertSame('/prices?ratio=0.123456789012', $query[0]['uri']);
        $this->assertNull($query[0]['body']);
        $this->assertNull($query[0]['content_type']);
    }

    #[Test]
    public function a_json_null_body_keeps_its_content_type_and_a_removed_body_has_none(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/links-malformed.json';
        $this->export(['--spec=' . $spec, '--side=requests', '--cases=1']);
        $records = array_values(array_filter(
            $this->document()['requests'],
            static fn(array $record): bool => $record['path'] === '/null-body' && $record['body'] === null,
        ));

        // The schema is `type: null`: the valid case sends JSON `null`, the
        // missing-required-body probe sends nothing.
        $this->assertSame(
            [['valid', 'application/json'], ['invalid', null]],
            array_map(static fn(array $record): array => [$record['kind'], $record['content_type']], $records),
        );
    }

    #[Test]
    public function the_output_file_holds_the_same_bytes_as_stdout(): void
    {
        $file = sys_get_temp_dir() . '/gesso-fuzz-export-' . uniqid() . '.json';

        try {
            $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::FIXTURE, '--output-file=' . $file]));
            $this->assertSame('', $this->stdout);

            $this->export(['--spec=' . self::FIXTURE]);
            $this->assertSame($this->stdout, file_get_contents($file));
        } finally {
            @unlink($file);
        }
    }

    #[Test]
    public function a_generation_failure_exits_1_with_no_export(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/fuzz-generation-failure.json';

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $this->export(['--spec=' . $spec, '--side=requests']));
        $this->assertSame('', $this->stdout);
        $this->assertStringContainsString('Whole-spec input generation failed', $this->stderr);
        $this->assertStringContainsString("Cause: keyword 'type' at schema pointer '/type': ", $this->stderr);
    }

    /** @param list<string> $expected */
    #[DataProvider('provideA_generation_failure_names_the_target_and_the_constraintCases')]
    #[Test]
    public function a_generation_failure_names_the_target_and_the_constraint(string $side, string $operationId, array $expected): void
    {
        $exit = $this->export(['--spec=' . self::GENERATION_FAILURES, '--side=' . $side, '--seed=7', '--operation-id=' . $operationId]);

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $exit);
        $this->assertSame('', $this->stdout);
        foreach (['Spec: fuzz-export-generation-failures', "Operation: {$operationId}", 'Global seed: 7', 'Operation seed: ', ...$expected] as $text) {
            $this->assertStringContainsString($text, $this->stderr);
        }
        foreach (['do-not-print-me', '(unknown)', '(unavailable', '#0 ', '.php'] as $text) {
            $this->assertStringNotContainsString($text, $this->stderr);
        }
    }

    #[Test]
    public function a_generation_failure_prints_a_long_pattern_as_one_bounded_safe_line(): void
    {
        $document = json_decode((string) file_get_contents(self::GENERATION_FAILURES), true, 512, JSON_THROW_ON_ERROR);
        $document['paths']['/unsupported-pattern']['post']['responses']['200']['content']['application/json']['schema']
            = ['type' => 'string', 'pattern' => "^(?=a)b\n\u{1b}[31m" . str_repeat('é', 5000) . '$'];
        $spec = sys_get_temp_dir() . '/gesso-fuzz-pattern-' . uniqid('', true) . '.json';
        file_put_contents($spec, json_encode($document, JSON_THROW_ON_ERROR));

        try {
            $exit = $this->export(['--spec=' . $spec, '--side=responses', '--operation-id=unsupportedPattern']);
        } finally {
            unlink($spec);
        }

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $exit);
        $this->assertStringNotContainsString("\u{1b}", $this->stderr);
        $this->assertLessThan(2000, strlen($this->stderr));
        $this->assertMatchesRegularExpression("/^Cause: keyword 'pattern' at schema pointer '\\/pattern': .*…\n\\z/mu", $this->stderr);
    }

    #[Test]
    public function a_pattern_used_in_several_places_gets_no_schema_pointer(): void
    {
        $document = json_decode((string) file_get_contents(self::GENERATION_FAILURES), true, 512, JSON_THROW_ON_ERROR);
        $pattern = ['type' => 'string', 'pattern' => '^(?=a)b$'];
        $document['paths']['/unsupported-pattern']['post']['responses']['200']['content']['application/json']['schema']
            = ['type' => 'object', '$defs' => ['unused' => $pattern], 'required' => ['real'], 'properties' => ['real' => $pattern]];
        $spec = sys_get_temp_dir() . '/gesso-fuzz-pattern-' . uniqid('', true) . '.json';
        file_put_contents($spec, json_encode($document, JSON_THROW_ON_ERROR));

        try {
            $exit = $this->export(['--spec=' . $spec, '--side=responses', '--operation-id=unsupportedPattern']);
        } finally {
            unlink($spec);
        }

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $exit);
        $this->assertMatchesRegularExpression('/^Cause: .*\^\(\?=a\)b\$/m', $this->stderr);
        $this->assertStringNotContainsString('schema pointer', $this->stderr);
    }

    #[Test]
    public function a_response_failure_names_no_case_index(): void
    {
        // Both branches are dropped as unreachable, so the plan's index of the
        // failing case is not an index into the returned cases.
        $document = json_decode((string) file_get_contents(self::GENERATION_FAILURES), true, 512, JSON_THROW_ON_ERROR);
        $document['paths']['/unsupported-pattern']['post']['responses']['200']['content']['application/json']['schema']
            = ['type' => 'string', 'anyOf' => [['type' => 'integer'], ['type' => 'integer', 'minimum' => 1]]];
        $spec = sys_get_temp_dir() . '/gesso-fuzz-index-' . uniqid('', true) . '.json';
        file_put_contents($spec, json_encode($document, JSON_THROW_ON_ERROR));

        try {
            $exit = $this->export(['--spec=' . $spec, '--side=responses', '--operation-id=unsupportedPattern']);
        } finally {
            unlink($spec);
        }

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $exit);
        $this->assertDoesNotMatchRegularExpression('/\bcase:? \d/i', $this->stderr);
        $this->assertStringNotContainsString('->cases[', $this->stderr);
        $this->assertMatchesRegularExpression('/^Replay: OpenApiResponseExplorer::explore\\(.+\\)$/m', $this->stderr);
    }

    #[Test]
    public function an_unsupported_request_pattern_stays_a_skip(): void
    {
        $exit = $this->export(['--spec=' . self::GENERATION_FAILURES, '--side=requests', '--operation-id=unsupportedPattern']);

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $exit);
        $this->assertStringContainsString('Skipped request.valid POST /unsupported-pattern: ', $this->stderr);
        $this->assertStringContainsString('^(?=a)b$', $this->stderr);
    }

    #[Test]
    public function a_late_generation_failure_still_leaves_no_export_and_no_open_stream(): void
    {
        $document = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/specs/fuzz-generation-failure.json'), true, 512, JSON_THROW_ON_ERROR);
        $paths = [];
        for ($i = 0; $i < 120; $i++) {
            $paths["/r{$i}"] = ['get' => [
                'parameters' => [['in' => 'query', 'name' => 'limit', 'required' => true, 'schema' => ['type' => 'integer']]],
                'responses' => ['200' => ['description' => 'ok']],
            ]];
        }
        $document['paths'] = $paths + $document['paths'];
        $spec = sys_get_temp_dir() . '/gesso-fuzz-late-' . uniqid('', true) . '.json';
        file_put_contents($spec, json_encode($document, JSON_THROW_ON_ERROR));
        $streams = count(get_resources('stream'));

        try {
            // More than 2 MiB of cases are generated before the failure.
            $exit = $this->export(['--spec=' . $spec, '--side=requests', '--cases=100']);
        } finally {
            unlink($spec);
        }

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $exit);
        $this->assertSame('', $this->stdout);
        $this->assertStringContainsString('Whole-spec input generation failed', $this->stderr);
        $this->assertCount($streams, get_resources('stream'));
    }

    #[Test]
    #[DataProvider('provideThe_export_is_one_pretty_printed_json_documentCases')]
    public function the_export_is_one_pretty_printed_json_document(string $fixture, string $side): void
    {
        $this->assertSame(
            FuzzExportCommand::EXIT_OK,
            $this->export(['--spec=' . __DIR__ . "/../../fixtures/specs/{$fixture}.json", '--cases=3', "--side={$side}"]),
            $this->stderr,
        );

        // Decoded as objects, so `{}` and `[]` stay apart.
        $this->assertSame(
            json_encode(
                json_decode($this->stdout, false, 512, JSON_THROW_ON_ERROR),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
            ) . "\n",
            $this->stdout,
        );
    }

    #[Test]
    public function a_spec_without_any_generatable_case_exits_1(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/fuzz-generation-failure.json';

        // Its only response is a bodiless 204: one skip, no case.
        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $this->export(['--spec=' . $spec, '--side=responses']));
        $this->assertSame('', $this->stdout);
        $this->assertStringContainsString('The spec yields no case to export.', $this->stderr);
    }

    #[Test]
    public function request_uris_use_the_openapi_spelling_and_values_stay_typed(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/fuzz-parameter-styles.json';
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . $spec, '--side=requests', '--cases=1']));
        $records = [];
        foreach ($this->document()['requests'] as $record) {
            $records[$record['kind'] . ' ' . $record['path']] ??= $record;
        }

        $this->assertMatchesRegularExpression('~^/links/target\?copied=[a-z]+&tags=a&tags=a$~', $records['valid /links/target']['uri']);
        $this->assertSame([1, 2], $records['valid /links/source']['headers']['X-Ids']);
        $this->assertSame('/comma?t=a%2Cb,c', $records['valid /comma']['uri']);
    }

    #[Test]
    public function wire_headers_carry_the_declared_style_of_every_header(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/fuzz-wire-headers.json';
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . $spec, '--side=requests', '--cases=6', '--seed=1']), $this->stderr);
        $document = $this->document();

        $valid = [];
        $kinds = [];
        OpenApiSpecLoader::configure(dirname($spec));
        foreach ($document['requests'] as $record) {
            $kinds[$record['kind']] = true;
            if ($record['kind'] === 'valid') {
                $valid[$record['path']] = [$record['headers'], $record['wire_headers']];
            }

            $count = $record['case'] + 1;
            $cases = $record['kind'] === 'valid'
                ? OpenApiEndpointExplorer::explore('fuzz-wire-headers', $record['method'], $record['path'], $count, $record['seed'])
                : OpenApiEndpointExplorer::exploreInvalid('fuzz-wire-headers', $record['method'], $record['path'], [4], $count, $record['seed']);
            $this->assertSame($cases->cases[$record['case']]->wireHeaders(), $record['wire_headers']);
        }

        $this->assertSame(['valid' => true, 'invalid' => true], $kinds);
        $this->assertSame([['X-Obj' => ['k' => 'abc']], ['X-Obj' => 'k,abc']], $valid['/flat']);
        $this->assertSame([['X-Obj' => ['k' => 'abc']], ['X-Obj' => 'k=abc']], $valid['/exploded']);
        // The optional empty map has nothing to send, so neither map names it; the cookie is not a header.
        $this->assertSame([['X-List' => [1, 2], 'X-Flag' => true], ['X-List' => '1,2', 'X-Flag' => 'true']], $valid['/values']);
        $this->assertSame([[], []], $valid['/none']);
        $this->assertStringContainsString('"wire_headers": {}', $this->stdout);
        $this->assertArrayNotHasKey('/content', $valid);
        $this->assertContains('/content', array_column($document['skips'], 'path'));
    }

    #[Test]
    public function invalid_rows_name_the_input_and_the_constraint_they_break(): void
    {
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::FIXTURE, '--side=requests', '--cases=4', '--seed=1']), $this->stderr);
        $rows = $this->document()['requests'];

        foreach ($rows as $row) {
            $this->assertSame($row['kind'] === 'valid', $row['target'] === null);
        }
        // The seed and the targets of issue #1017; the bodies are form-encoded.
        $this->assertSame([
            [1550864268, 0, null, ['location' => 'body', 'parameter' => null, 'pointer' => '', 'keyword' => 'required']],
            [1550864268, 1, 'scopes%5B0%5D=write&scopes%5B1%5D=read', ['location' => 'body', 'parameter' => null, 'pointer' => '/grant_type', 'keyword' => 'required']],
            [1550864268, 2, 'grant_type=client_credentials', ['location' => 'body', 'parameter' => null, 'pointer' => '/scopes', 'keyword' => 'required']],
            [1550864268, 3, 'grant_type=x&scopes%5B0%5D=write&scopes%5B1%5D=read', ['location' => 'body', 'parameter' => null, 'pointer' => '/grant_type', 'keyword' => 'enum']],
        ], array_map(
            static fn(array $row): array => [$row['seed'], $row['case'], $row['body'], $row['target']],
            array_values(array_filter($rows, static fn(array $row): bool => $row['kind'] === 'invalid' && $row['path'] === '/tokens')),
        ));
    }

    #[Test]
    public function targets_tell_parameters_and_nested_properties_apart(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/fuzz-export-targets.json';
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . $spec, '--side=requests', '--cases=14', '--seed=1']), $this->stderr);
        $rows = [];
        foreach ($this->document()['requests'] as $row) {
            if ($row['kind'] === 'invalid') {
                ['location' => $location, 'parameter' => $parameter, 'pointer' => $pointer, 'keyword' => $keyword] = $row['target'];
                $rows["{$row['path']} {$location} " . ($parameter ?? '-') . " '{$pointer}' {$keyword}"][] = $row;
            }
        }

        $this->assertSame('/prices?ratio=0&scale=0.5', $rows["/prices query ratio '' enum"][0]['uri']);
        $this->assertSame('/prices?ratio=0.5&scale=0', $rows["/prices query scale '' enum"][0]['uri']);
        $this->assertStringStartsWith('/items/not-a-number?', $rows["/items/{id} path id '' type"][0]['uri']);
        $this->assertStringEndsWith('?123=not-a-number', $rows["/items/{id} query 123 '' type"][0]['uri']);
        $this->assertSame([], $rows["/items/{id} header X-Level '' required"][0]['wire_headers']);
        $this->assertSame(['X-Level' => '6'], $rows["/items/{id} header X-Level '' maximum"][0]['wire_headers']);
        // An exploded cookie object goes out as one cookie per property, under its declared name here.
        $this->assertSame('256', $rows["/items/{id} cookie color '/R' maximum"][0]['cookies']['R']);

        $meta = static fn(string $target): array => $rows["/nested body - {$target}"][0]['body']['meta'];
        $this->assertArrayNotHasKey('a/b~c', $meta("'/meta/a~1b~0c' required"));
        $this->assertNotSame('x', $meta("'/meta/a~1b~0c' enum")['a/b~c']);
        $this->assertSame(42, $meta("'/meta/007' type")['007']);
        $this->assertSame([], $meta("'/meta/tags' minItems")['tags']);
        $this->assertTrue($meta("'/meta/__unexpected__' additionalProperties")['__unexpected__']);

        // Both bodies are null: one is not sent, the other is a JSON `null`.
        $removed = $rows["/nullable body - '' required"][0];
        $null = $rows["/nullable body - '' oneOf"][0];
        $this->assertSame([null, null], [$removed['content_type'], $removed['body']]);
        $this->assertSame(['application/json', null], [$null['content_type'], $null['body']]);
    }

    #[Test]
    #[DataProvider('provideEach_target_is_the_one_php_replaysCases')]
    public function each_target_is_the_one_php_replays(string $fixture): void
    {
        $spec = __DIR__ . "/../../fixtures/specs/{$fixture}.json";
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . $spec, '--side=requests', '--cases=14', '--seed=3']), $this->stderr);
        $invalid = array_filter($this->document()['requests'], static fn(array $row): bool => $row['kind'] === 'invalid');
        $this->assertNotSame([], $invalid);

        OpenApiSpecLoader::configure(dirname($spec));
        foreach ($invalid as $row) {
            $case = OpenApiEndpointExplorer::exploreInvalid($fixture, $row['method'], $row['path'], [4], $row['case'] + 1, $row['seed'])->cases[$row['case']];
            $target = $row['target'];
            $this->assertSame(
                [$case->targetPointer, $case->targetParameter, $case->targetKeyword],
                [$target['location'] . $target['pointer'], $target['parameter'], $target['keyword']],
            );
            $this->assertSame($target['location'] === 'body', $target['parameter'] === null);
        }
    }

    #[Test]
    #[DataProvider('provideThe_validator_reports_the_target_of_each_invalid_form_rowCases')]
    public function the_validator_reports_the_target_of_each_invalid_form_row(string $fixture): void
    {
        $spec = __DIR__ . "/../../fixtures/specs/{$fixture}.json";
        $this->export(['--spec=' . $spec, '--side=requests', '--cases=30', '--seed=3']);

        OpenApiSpecLoader::configure(dirname($spec));
        $paths = OpenApiSpecLoader::load($fixture)['paths'];
        $rows = 0;
        foreach ($this->document()['requests'] as $row) {
            $content = $paths[$row['path']][strtolower($row['method'])]['requestBody']['content'] ?? [];
            if ($row['target'] === null || $row['target']['location'] !== 'body' || array_keys($content) !== ['application/x-www-form-urlencoded']) {
                continue;
            }
            $rows++;
            $this->assertTrue(
                self::reportsFormTarget($fixture, $row['path'], $row['body'], $row['target']['pointer'], $row['target']['keyword']),
                "{$row['path']} case {$row['case']}: {$row['target']['pointer']} {$row['target']['keyword']}",
            );
        }
        $this->assertGreaterThan(0, $rows);
    }

    #[Test]
    public function a_spec_whose_requests_are_all_skipped_names_the_reasons(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/fuzz-export-unsendable.json';

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $this->export(['--spec=' . $spec, '--side=requests']));
        $this->assertStringContainsString('The spec yields no case to export.', $this->stderr);
        $this->assertStringContainsString("[Gesso] Skipped request.valid GET /pipe-scalar: Operation GET '/pipe-scalar'", $this->stderr);
        $this->assertStringContainsString('has style pipeDelimited, which carries only an array or object', $this->stderr);
    }

    /** @param list<string> $argv */
    #[Test]
    #[DataProvider('provideUsage_errors_exit_2Cases')]
    public function usage_errors_exit_2(array $argv, string $message): void
    {
        $this->assertSame(FuzzExportCommand::EXIT_USAGE, $this->export($argv));
        $this->assertStringContainsString($message, $this->stderr);
        $this->assertStringContainsString('gesso fuzz:export --spec=<path>', $this->stderr);
    }

    #[Test]
    public function an_https_only_uri_exports_the_same_bytes_every_run(): void
    {
        $arguments = ['--spec=' . __DIR__ . '/../../fixtures/specs/fuzz-format-pattern.json', '--side=requests', '--cases=1', '--seed=1'];

        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export($arguments), $this->stderr);
        $first = $this->stdout;
        $valid = array_column(
            array_filter($this->document()['requests'], static fn(array $record): bool => $record['kind'] === 'valid'),
            null,
            'operation_id',
        );
        $this->assertStringStartsWith('https://', $valid['createLink']['body']['target']);
        $this->assertMatchesRegularExpression('#^https?://#', $valid['createAnyLink']['body']['target']);

        $this->stdout = '';
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export($arguments));
        $this->assertSame($first, $this->stdout);
    }

    #[Test]
    #[DataProvider('provideEach_selected_operation_exports_exactly_its_rows_of_the_full_exportCases')]
    public function each_selected_operation_exports_exactly_its_rows_of_the_full_export(string $fixture, string $side): void
    {
        $arguments = ['--spec=' . __DIR__ . "/../../fixtures/specs/{$fixture}.json", '--cases=2', "--side={$side}"];
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export($arguments), $this->stderr);
        $full = json_decode($this->stdout, false, 512, JSON_THROW_ON_ERROR);
        $ids = array_values(array_unique(array_filter(array_merge(
            array_column($full->responses, 'operation_id'),
            array_column($full->requests, 'operation_id'),
            array_column($full->skips, 'operation_id'),
        ), is_string(...))));
        $this->assertNotSame([], $ids);

        foreach ($ids as $id) {
            $this->stdout = '';
            $expected = self::onlyOperations($full, [$id]);
            $exit = $this->export([...$arguments, "--operation-id={$id}"]);
            if ($expected->responses === [] && $expected->requests === []) {
                $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $exit, $id);

                continue;
            }
            $this->assertSame(FuzzExportCommand::EXIT_OK, $exit, $id);
            $this->assertSame(self::encode($expected), $this->stdout, $id);
        }
    }

    #[Test]
    public function the_order_and_repeats_of_the_selected_ids_do_not_change_the_export(): void
    {
        $this->export(['--spec=' . self::FIXTURE, '--cases=2']);
        $expected = self::encode(self::onlyOperations(json_decode($this->stdout, false, 512, JSON_THROW_ON_ERROR), ['listPrices', 'createToken']));

        $this->stdout = '';
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::FIXTURE, '--cases=2', '--operation-id=createToken', '--operation-id=listPrices']));
        $this->assertSame($expected, $this->stdout);

        $this->stdout = '';
        $this->export(['--spec=' . self::FIXTURE, '--cases=2', '--operation-id=listPrices']);
        $once = $this->stdout;
        $this->stdout = '';
        $this->export(['--spec=' . self::FIXTURE, '--cases=2', '--operation-id=listPrices', '--operation-id=listPrices']);
        $this->assertSame($once, $this->stdout);
    }

    #[Test]
    public function an_unmatched_id_exits_2_with_no_export_and_names_every_unmatched_id(): void
    {
        $output = sys_get_temp_dir() . '/gesso-fuzz-export-' . uniqid() . '.json';

        $this->assertSame(FuzzExportCommand::EXIT_USAGE, $this->export([
            '--spec=' . self::FIXTURE,
            '--operation-id=listPrices',
            '--operation-id=typo',
            '--operation-id=listPrices,createToken',
            '--output-file=' . $output,
        ]));

        $this->assertSame('', $this->stdout);
        $this->assertFileDoesNotExist($output);
        $this->assertStringContainsString("has operationId 'typo'.\n", $this->stderr);
        $this->assertStringContainsString("has operationId 'listPrices,createToken'. --operation-id is not split on commas; repeat it for each ID.\n", $this->stderr);
        $this->assertStringNotContainsString("'listPrices'", $this->stderr);
    }

    #[Test]
    public function an_id_declared_twice_exports_both_operations_and_says_so(): void
    {
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::OPERATION_IDS, '--cases=1', '--operation-id=twin']), $this->stderr);

        $this->assertSame(['GET /twins/a', 'POST /twins/b'], self::operations($this->document()));
        $this->assertStringContainsString("[Gesso] operationId 'twin' is declared by 2 operations (GET /twins/a, POST /twins/b); all are exported.", $this->stderr);
    }

    #[Test]
    public function a_deprecated_operation_cannot_be_selected_but_a_current_namesake_is(): void
    {
        $this->assertSame(FuzzExportCommand::EXIT_USAGE, $this->export(['--spec=' . self::OPERATION_IDS, '--operation-id=old']));
        $this->assertSame('', $this->stdout);
        $this->assertStringContainsString("[Gesso] Operation 'old' (GET /old) is deprecated; fuzz:export does not export deprecated operations.", $this->stderr);

        $this->stderr = '';
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::OPERATION_IDS, '--cases=1', '--operation-id=mixed']), $this->stderr);
        $this->assertSame(['GET /mixed/new'], self::operations($this->document()));
        $this->assertStringNotContainsString('mixed', $this->stderr);
    }

    #[Test]
    public function an_operation_without_an_id_is_never_selected(): void
    {
        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . self::OPERATION_IDS, '--cases=1', '--operation-id=current']), $this->stderr);

        $this->assertSame(['GET /current'], self::operations($this->document()));
    }

    #[Test]
    public function a_selection_without_any_case_on_the_side_exits_1(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/fuzz-generation-failure.json';

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $this->export(['--spec=' . $spec, '--side=responses', '--operation-id=createBrokenResource']));
        $this->assertSame('', $this->stdout);
        $this->assertStringContainsString('[Gesso] The selected operations yield no case to export.', $this->stderr);
        $this->assertStringContainsString('[Gesso] Skipped response POST /broken', $this->stderr);
    }

    #[Test]
    public function a_malformed_paths_object_fails_the_preflight_before_ids_are_matched(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/malformed-paths-list.json';

        $this->assertSame(FuzzExportCommand::EXIT_FAILURE, $this->export(['--spec=' . $spec, '--operation-id=x']));
        $this->assertSame("[Gesso] Malformed 'paths' in 'malformed-paths-list' spec: expected object, got list.\n", $this->stderr);
    }

    #[Test]
    public function a_class_sequence_pattern_exports_every_operation(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/fuzz-class-sequence.json';

        $this->assertSame(FuzzExportCommand::EXIT_OK, $this->export(['--spec=' . $spec, '--side=responses', '--seed=1']), $this->stderr);
        $responses = array_column($this->document()['responses'], null, 'path');

        $this->assertSame(['/ok', '/records'], array_keys($responses));
        $this->assertMatchesRegularExpression('/^[0-9]{4}-[0-9]{2}$/', $responses['/records']['body']['value']);
    }

    /**
     * The full export with only the rows of these operations, in the shape a
     * selection would write it.
     *
     * @param list<string> $ids
     */
    private static function onlyOperations(object $document, array $ids): object
    {
        $subset = clone $document;
        foreach (['responses', 'requests', 'skips'] as $list) {
            $subset->{$list} = array_values(array_filter(
                $document->{$list},
                static fn(object $row): bool => in_array($row->operation_id, $ids, true),
            ));
        }

        return $subset;
    }

    private static function encode(object $document): string
    {
        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string> the distinct `METHOD path` of every exported row
     */
    private static function operations(array $document): array
    {
        return array_values(array_unique(array_map(
            static fn(array $row): string => "{$row['method']} {$row['path']}",
            [...$document['responses'], ...$document['requests']],
        )));
    }

    /** @param list<string> $argv */
    private function export(array $argv): int
    {
        $command = new FuzzExportCommand(
            function (string $out): void {
                $this->stdout .= $out;
            },
            function (string $err): void {
                $this->stderr .= $err;
            },
        );

        return $command->run(FuzzExportCommand::parseArgv($argv));
    }

    /** @return array<string, mixed> */
    private function document(): array
    {
        $document = self::assertMatchesPublishedSchema('fuzz-export', $this->stdout);
        $this->assertSame(FuzzExportCommand::JSON_SCHEMA_VERSION, $document['schema_version']);

        return $document;
    }
}
