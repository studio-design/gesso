<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use Closure;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchObserver;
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

use function array_column;
use function array_fill;
use function array_key_exists;
use function array_map;
use function array_reverse;
use function count;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function implode;
use function in_array;
use function is_array;
use function json_decode;
use function json_encode;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function putenv;
use function rmdir;
use function sprintf;
use function str_contains;
use function strcmp;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function usort;

/**
 * Issue #742: the report names every schema location with an outcome the
 * validated responses never showed, identically for a sequential run and for
 * the same work split across parallel workers.
 *
 * Issue #857 adds the `array` and `property` kinds: an outcome no response
 * showed is listed only once a body built from an accepted one, with that
 * outcome, passed the same whole-body validation.
 *
 * @phpstan-type Exchange array{spec: string, path: string, body?: mixed, json?: string, contentType?: string, status?: int}
 */
final class SchemaBranchCoverageTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    private string $dir = '';

    /** @var array<string, false|string> */
    private array $env = [];

    /** @var list<OpenApiValidationOutcome> */
    private array $outcomes = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['TEST_TOKEN', 'GESSO_SIDECAR_TOKEN', 'GESSO_RUN_ID'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
        $this->startProcess();
        $this->dir = sys_get_temp_dir() . '/gesso-schema-branches-' . uniqid('', true);
        mkdir($this->dir . '/sidecars', 0o755, recursive: true);
    }

    protected function tearDown(): void
    {
        $this->cleanOutputs();
        @rmdir($this->dir . '/sidecars');
        @rmdir($this->dir);
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->resetProcessState();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideA_nullable_property_only_returned_as_a_string_is_listed_until_a_null_arrivesCases(): iterable
    {
        yield 'OpenAPI 3.0 nullable keyword' => ['schema-branches-3.0', '/properties/nickname/nullable'];
        yield 'OpenAPI 3.2 type list' => ['schema-branches-3.2', '/properties/nickname/type'];
    }

    /** @return iterable<string, array{string}> */
    public static function provideAn_optional_property_with_a_format_is_listed_as_never_presentCases(): iterable
    {
        yield 'OpenAPI 3.0' => ['schema-branches-3.0'];
        yield 'OpenAPI 3.2' => ['schema-branches-3.2'];
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideNothing_below_a_node_whose_keywords_add_rules_is_recordedCases(): iterable
    {
        yield 'sibling allOf requiring a nested property' => ['/wrap', '{"wrap":{"n":"x"},"c":"y"}', 'wrap'];
        yield 'enforced discriminator' => ['/discriminated', '{"pet":{"kind":"cat"},"c":"y"}', 'pet'];
    }

    /** @return iterable<string, array{string}> */
    public static function provideA_proof_that_throws_proves_nothing_and_the_response_still_passesCases(): iterable
    {
        yield 'pattern opis parses lazily (RuntimeException)' => ['/bad-pattern'];
        yield 'malformed type list (TypeError)' => ['/type-error'];
    }

    /** @return iterable<string, array{string}> */
    public static function provideA_property_a_full_object_has_no_room_for_is_judged_once_a_smaller_object_arrivesCases(): iterable
    {
        yield 'bound on the schema' => ['/max-properties'];
        yield 'tighter bound next to a $ref' => ['/ref-max-properties'];
    }

    #[Test]
    #[DataProvider('provideA_nullable_property_only_returned_as_a_string_is_listed_until_a_null_arrivesCases')]
    public function a_nullable_property_only_returned_as_a_string_is_listed_until_a_null_arrives(string $spec, string $pointer): void
    {
        $string = ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']];
        $absent = ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 2]];
        $null = ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 3, 'nickname' => null]];
        $row = [
            'endpoint' => 'GET /pet',
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'schema_pointer' => $pointer,
            'kind' => 'nullable',
            'seen' => ['non_null'],
            'unseen' => ['null'],
        ];
        $property = self::row('/pet', '/properties/nickname', 'property', ['present'], ['absent']);

        foreach (['sequential', 'merge'] as $mode) {
            [$console, $json] = $this->{$mode}($spec, [$string]);
            $this->assertSame(self::block(2, 2, [$property, $row]), $json[$spec]['schema_branches'], $mode);
            $this->assertStringContainsString(
                "Schema branches: 2 of 2 observed location(s) have an outcome no response showed\n"
                . "  GET /pet  200  application/json\n"
                . "    /properties/nickname  property: never absent\n"
                . "    {$pointer}  nullable: never null\n",
                $console,
                $mode,
            );

            [, $json] = $this->{$mode}($spec, [$string, $absent]);
            $this->assertSame(self::block(2, 1, [$row]), $json[$spec]['schema_branches'], "{$mode}: an absent property is not a null");

            [$console, $json] = $this->{$mode}($spec, [$string, $absent, $null]);
            $this->assertSame(self::block(2, 0, []), $json[$spec]['schema_branches'], $mode);
            $this->assertStringContainsString("Schema branches: all 2 observed location(s) showed every outcome\n", $console, $mode);
        }
    }

    #[Test]
    public function responses_the_validator_did_not_accept_as_json_never_clear_the_row(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']],
            // fails: `id` is required
            ['spec' => $spec, 'path' => '/pet', 'body' => ['nickname' => null]],
            // skipped by the default 5\d\d skip pattern
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => null], 'status' => 503],
            // media type without a schema
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => null], 'contentType' => 'application/vnd.untyped+json'],
            // form body
            ['spec' => $spec, 'path' => '/pet', 'body' => 'id=1&nickname=', 'contentType' => 'application/x-www-form-urlencoded'],
            // itemSchema stream
            ['spec' => $spec, 'path' => '/pet', 'body' => "{\"id\":1,\"nickname\":null}\n", 'contentType' => 'application/jsonl'],
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [, $json] = $this->{$mode}($spec, $exchanges);
            $block = $json[$spec]['schema_branches'];
            $this->assertIsArray($block);
            // `nickname`: never absent, never null
            $this->assertSame(2, $block['locations_observed'], $mode);
            $this->assertSame(2, $block['locations_one_sided'], $mode);
        }
    }

    #[Test]
    public function the_root_is_observed_for_a_literal_null_body_but_not_for_an_absent_one(): void
    {
        $spec = 'schema-branches-3.2';
        $rootRow = static fn(array $seen, array $unseen): array => [
            'endpoint' => 'GET /maybe',
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'schema_pointer' => '/type',
            'kind' => 'nullable',
            'seen' => $seen,
            'unseen' => $unseen,
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [$console, $json] = $this->{$mode}($spec, [['spec' => $spec, 'path' => '/maybe', 'body' => null]]);
            $this->assertSame(self::block(0, 0, []), $json[$spec]['schema_branches'], "{$mode}: an absent body fails");
            $this->assertStringContainsString("Schema branches: no schema location observed\n", $console, $mode);

            [, $json] = $this->{$mode}($spec, [['spec' => $spec, 'path' => '/maybe', 'body' => DecodedBody::present(null)]]);
            $this->assertSame(self::block(1, 1, [$rootRow(['null'], ['non_null'])]), $json[$spec]['schema_branches'], $mode);

            // a legacy `[]` is validated as `{}`, which is a non-null root
            [, $json] = $this->{$mode}($spec, [['spec' => $spec, 'path' => '/maybe', 'body' => []]]);
            $this->assertSame(self::block(2, 2, [
                self::row('/maybe', '/properties/nickname', 'property', ['absent'], ['present']),
                $rootRow(['non_null'], ['null']),
            ]), $json[$spec]['schema_branches'], $mode);
        }
    }

    #[Test]
    public function a_default_the_validator_fills_in_is_not_an_observed_null(): void
    {
        $spec = 'schema-branches-3.2';
        $row = [
            'endpoint' => 'GET /defaulted',
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'schema_pointer' => '/properties/nickname/type',
            'kind' => 'nullable',
            'seen' => ['non_null'],
            'unseen' => ['null'],
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [, $json] = $this->{$mode}($spec, [
                // `default: null` must not turn an absent `nickname` into a null one
                ['spec' => $spec, 'path' => '/defaulted', 'body' => DecodedBody::decodeJson('{}')],
                ['spec' => $spec, 'path' => '/defaulted', 'body' => DecodedBody::decodeJson('{"nickname":"Rex"}')],
            ]);
            // `nickname` was both absent and present
            $this->assertSame(self::block(2, 1, [$row]), $json[$spec]['schema_branches'], $mode);
        }
    }

    #[Test]
    public function a_spec_with_sdk_results_but_no_http_result_still_carries_the_block(): void
    {
        $spec = 'schema-branches-3.2';
        [, $json] = $this->sequential($spec, []);

        $this->assertIsArray($json[$spec]);
        $this->assertSame([], $json[$spec]['endpoints'], 'no HTTP figures are invented');
        $this->assertSame(0, $json[$spec]['aggregates']['endpoint_total']);
        $this->assertSame(self::block(0, 0, []), $json[$spec]['schema_branches']);
    }

    #[Test]
    public function control_characters_are_escaped_in_the_console_but_exact_in_json(): void
    {
        $pointer = "/properties/a\nb\e[31m/type";
        $branches = new SchemaBranchTracker();
        $branches->recordOn('schema-branches-3.2', 'GET', "/pet\r", '200', 'application/json', [
            $pointer => ['kind' => 'nullable', 'outcomes' => ['non_null' => true, 'null' => false]],
        ]);
        $results = $branches->attachTo(['schema-branches-3.2' => (new OpenApiCoverageTracker())->computeCoverageOn('schema-branches-3.2')], 0);

        $console = ConsoleCoverageRenderer::render($results);
        $this->assertStringContainsString("  GET /pet\\x0D  200  application/json\n    /properties/a\\x0Ab\\x1B[31m/type  nullable: never null\n", $console);
        $this->assertStringNotContainsString("\e", $console);

        $json = self::assertMatchesPublishedSchema('coverage', JsonCoverageRenderer::render($results));
        $this->assertSame($pointer, $json['specs']['schema-branches-3.2']['schema_branches']['one_sided'][0]['schema_pointer']);
    }

    #[Test]
    public function list_items_are_observed_at_the_items_pointer(): void
    {
        $spec = 'schema-branches-3.2';
        [, $json] = $this->sequential($spec, [
            ['spec' => $spec, 'path' => '/pets', 'body' => [['id' => 1, 'nickname' => 'Rex'], ['id' => 2, 'nickname' => 'Fido']]],
        ]);
        $block = $json[$spec]['schema_branches'];
        $this->assertIsArray($block);
        $this->assertSame(['/items', '/items/properties/nickname', '/items/properties/nickname/type'], array_column($block['one_sided'], 'schema_pointer'));

        [, $json] = $this->sequential($spec, [
            ['spec' => $spec, 'path' => '/pets', 'body' => [['id' => 1, 'nickname' => 'Rex'], ['id' => 2, 'nickname' => null]]],
        ]);
        $this->assertSame(self::block(3, 2, [
            self::row('/pets', '/items', 'array', ['non_empty'], ['empty']),
            self::row('/pets', '/items/properties/nickname', 'property', ['present'], ['absent']),
        ]), $json[$spec]['schema_branches'], 'one body can show both sides');
    }

    #[Test]
    public function workers_that_each_saw_one_side_merge_into_no_row_in_either_sidecar_order(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']],
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 2, 'nickname' => null]],
            ['spec' => $spec, 'path' => '/maybe', 'body' => ['nickname' => 'Rex']],
        ];

        [, $forward] = $this->merge($spec, $exchanges);
        [, $reversed] = $this->merge($spec, array_reverse($exchanges));

        $this->assertSame($forward[$spec]['schema_branches'], $reversed[$spec]['schema_branches']);
        $block = $forward[$spec]['schema_branches'];
        $this->assertIsArray($block);
        $this->assertSame(5, $block['locations_observed']);
        $this->assertSame(
            [['GET /maybe', '/properties/nickname'], ['GET /maybe', '/properties/nickname/type'], ['GET /maybe', '/type'], ['GET /pet', '/properties/nickname']],
            array_map(static fn(array $row): array => [$row['endpoint'], $row['schema_pointer']], $block['one_sided']),
        );
    }

    #[Test]
    public function a_worker_without_observations_is_counted_and_named(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']],
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 2, 'nickname' => null]],
        ];

        [, $json, $stderr] = $this->merge($spec, $exchanges, recordingWorkers: [0]);

        $block = $json[$spec]['schema_branches'];
        $this->assertIsArray($block);
        $this->assertSame(1, $block['workers_missing']);
        $this->assertSame(2, $block['locations_one_sided']);
        $this->assertStringContainsString(
            "[Gesso] NOTE: 1 worker sidecar(s) carry no schema-branch observations; the schema-branch report covers the other workers only.\n",
            $stderr,
        );
    }

    #[Test]
    public function the_report_is_off_by_default(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']]];

        foreach (['sequential', 'merge'] as $mode) {
            [$console, $json, $stderr, $sidecars] = $this->{$mode}($spec, $exchanges, recordingWorkers: []);
            $this->assertIsArray($json[$spec]);
            $this->assertArrayNotHasKey('schema_branches', $json[$spec], $mode);
            $this->assertStringNotContainsString('Schema branches', $console . $stderr, $mode);
            foreach ($sidecars as $sidecar) {
                $this->assertArrayNotHasKey('schemaBranches', $sidecar);
            }
        }
    }

    #[Test]
    public function the_summary_console_mode_leaves_the_block_out(): void
    {
        $spec = 'schema-branches-3.2';
        [$console] = $this->sequential($spec, [['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']]], mode: ConsoleOutput::SUMMARY);

        $this->assertStringNotContainsString('Schema branches', $console);
    }

    #[Test]
    public function the_console_block_stops_after_twenty_sorted_rows(): void
    {
        $branches = new SchemaBranchTracker();
        $rows = [];
        for ($i = 0; $i < 22; $i++) {
            $rows[sprintf('/properties/p%02d/type', $i)] = ['kind' => 'nullable', 'outcomes' => ['non_null' => true, 'null' => false]];
        }
        $branches->recordOn('schema-branches-3.2', 'GET', '/pet', '200', 'application/json', $rows);
        $results = $branches->attachTo(['schema-branches-3.2' => (new OpenApiCoverageTracker())->computeCoverageOn('schema-branches-3.2')], 0);

        $console = ConsoleCoverageRenderer::render($results);

        $this->assertStringContainsString("Schema branches: 22 of 22 observed location(s) have an outcome no response showed\n  GET /pet  200  application/json\n    /properties/p00/type  nullable: never null\n", $console);
        $this->assertStringContainsString("    /properties/p19/type  nullable: never null\n  ... 2 more (see `schema_branches.one_sided` in the JSON report)\n", $console);
        $this->assertStringNotContainsString('/properties/p20/', $console);
    }

    #[Test]
    public function an_array_whose_items_accept_nothing_is_never_listed_as_never_non_empty(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/dead-items', 'json' => '{"dead":[],"tags":[]}']], self::block(1, 1, [
            self::row('/dead-items', '/properties/tags/items', 'array', ['empty'], ['non_empty']),
        ], unproven: 1));
    }

    #[Test]
    public function a_property_whose_schema_accepts_nothing_is_never_listed_as_never_present(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/dead-prop', 'json' => '{}']], self::block(1, 1, [
            self::row('/dead-prop', '/properties/q', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    #[DataProvider('provideNothing_below_a_node_whose_keywords_add_rules_is_recordedCases')]
    public function nothing_below_a_node_whose_keywords_add_rules_is_recorded(string $path, string $json, string $node): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => $path, 'json' => $json]], self::block(2, 2, [
            self::row($path, '/properties/c', 'property', ['present'], ['absent']),
            self::row($path, '/properties/' . $node, 'property', ['present'], ['absent']),
        ]));
    }

    #[Test]
    public function a_write_only_property_is_never_listed_as_never_present(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/write-only', 'json' => '{}']], self::block(1, 1, [
            self::row('/write-only', '/properties/note', 'property', ['absent'], ['present']),
        ], unproven: 2));
    }

    #[Test]
    public function a_dependent_property_is_listed_only_once_its_other_side_is_proven(): void
    {
        $spec = 'schema-branches-3.2';
        $both = ['spec' => $spec, 'path' => '/dependent', 'json' => '{"a":1,"b":1}'];

        // without `b`, `a` fails dependentRequired: `b` is reached but not judged
        $this->assertBlockInEveryMode($spec, [$both], self::block(1, 1, [
            self::row('/dependent', '/properties/a', 'property', ['present'], ['absent']),
        ], unproven: 1));

        $this->assertBlockInEveryMode($spec, [$both, ['spec' => $spec, 'path' => '/dependent', 'json' => '{"b":1}']], self::block(2, 1, [
            self::row('/dependent', '/properties/b', 'property', ['present'], ['absent']),
        ]));
    }

    #[Test]
    public function a_later_list_item_with_other_keys_proves_what_the_first_could_not(): void
    {
        $spec = 'schema-branches-3.2';
        $exchange = static fn(string $json): array => ['spec' => $spec, 'path' => '/dependent-list', 'json' => $json];
        $b = self::row('/dependent-list', '/items/properties/b', 'property', ['present'], ['absent']);

        // `b` cannot leave the first item, which has `a`, but can leave the second
        $this->assertBlockInEveryMode($spec, [$exchange('[{"a":1,"b":1},{"b":2}]')], self::block(2, 1, [$b]));
        $this->assertBlockInEveryMode($spec, [$exchange('[{"a":1,"b":1},{"a":1,"b":1},{"b":2}]')], self::block(2, 1, [$b]));
        // the same items from two workers
        $this->assertBlockInEveryMode($spec, [$exchange('[{"a":1,"b":1}]'), $exchange('[{"b":2}]')], self::block(2, 1, [$b]));

        // items of one shape have nothing to retry: `a` is the control
        $this->assertBlockInEveryMode($spec, [$exchange('[{"a":1,"b":1},{"a":2,"b":2}]')], self::block(1, 1, [
            self::row('/dependent-list', '/items/properties/a', 'property', ['present'], ['absent']),
        ], unproven: 1));
    }

    #[Test]
    public function a_side_one_worker_could_not_prove_is_still_cleared_by_another_worker(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [
            ['spec' => $spec, 'path' => '/dependent', 'json' => '{"a":1,"b":1}'],
            ['spec' => $spec, 'path' => '/dependent', 'json' => '{}'],
        ], self::block(2, 0, []));
    }

    #[Test]
    public function a_property_min_properties_keeps_present_is_not_judged(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/min-properties', 'json' => '{"p":"x"}']], self::block(1, 1, [
            self::row('/min-properties', '/properties/q', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    #[DataProvider('provideAn_optional_property_with_a_format_is_listed_as_never_presentCases')]
    public function an_optional_property_with_a_format_is_listed_as_never_present(string $spec): void
    {
        // every sample value passes the real validator, including the 3.0 pipeline
        $rows = [];
        foreach (SchemaBranchObserver::FORMAT_SAMPLES as $format => $_) {
            $rows[] = self::row('/formats', '/properties/' . $format, 'property', ['absent'], ['present']);
        }
        $rows[] = self::row('/formats', '/properties/int64', 'property', ['absent'], ['present']);
        usort($rows, static fn(array $a, array $b): int => strcmp($a['schema_pointer'], $b['schema_pointer']));

        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/formats', 'json' => '{}']], self::block(15, 15, $rows));
    }

    #[Test]
    public function a_format_sample_a_sibling_keyword_rules_out_leaves_the_property_unjudged(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/format-unprovable', 'json' => '{}']], self::block(1, 1, [
            self::row('/format-unprovable', '/properties/c', 'property', ['absent'], ['present']),
        ], unproven: 2));
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/format-pinned', 'json' => '{"u":"00000000-0000-4000-8000-000000000000"}']], self::block(1, 1, [
            self::row('/format-pinned', '/properties/v', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    public function locations_past_the_structure_proof_budget_stay_unjudged_in_every_mode(): void
    {
        $spec = 'schema-branches-budget-3.2';
        $rows = [];
        for ($i = 0; $i < SchemaBranchObserver::STRUCTURE_PROOF_BUDGET; $i++) {
            $rows[] = self::row('/wide', sprintf('/properties/p%03d', $i), 'property', ['absent'], ['present']);
        }
        $body = ['spec' => $spec, 'path' => '/wide', 'json' => '{}'];

        $this->assertBlockInEveryMode($spec, [$body], self::block(100, 100, $rows, unproven: 20));
        // the second body is charged for the first 100 although they are known, so it never reaches the rest
        $this->assertBlockInEveryMode($spec, [$body, $body], self::block(100, 100, $rows, unproven: 20));
    }

    #[Test]
    #[DataProvider('provideA_property_a_full_object_has_no_room_for_is_judged_once_a_smaller_object_arrivesCases')]
    public function a_property_a_full_object_has_no_room_for_is_judged_once_a_smaller_object_arrives(string $path): void
    {
        $spec = 'schema-branches-3.2';
        $full = ['spec' => $spec, 'path' => $path, 'json' => '{"p":"x","q":"y"}'];
        $p = self::row($path, '/properties/p', 'property', ['present'], ['absent']);
        $q = self::row($path, '/properties/q', 'property', ['present'], ['absent']);
        $r = self::row($path, '/properties/r', 'property', ['absent'], ['present']);

        $this->assertBlockInEveryMode($spec, [$full], self::block(2, 2, [$p, $q], unproven: 1));
        $this->assertBlockInEveryMode($spec, [$full, $full], self::block(2, 2, [$p, $q], unproven: 1));
        // a failed insertion is a fact about that body, not about the location
        $this->assertBlockInEveryMode($spec, [$full, ['spec' => $spec, 'path' => $path, 'json' => '{"p":"x"}']], self::block(3, 2, [$p, $r]));
    }

    #[Test]
    public function a_max_properties_openapi_30_ignores_next_to_a_ref_keeps_no_property_out(): void
    {
        $spec = 'schema-branches-3.0';
        $path = '/ref-max-properties';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => $path, 'json' => '{"p":"x"}']], self::block(3, 3, [
            self::row($path, '/properties/p', 'property', ['present'], ['absent']),
            self::row($path, '/properties/q', 'property', ['absent'], ['present']),
            self::row($path, '/properties/r', 'property', ['absent'], ['present']),
        ]));
    }

    #[Test]
    public function a_property_with_a_default_is_listed_as_never_present_until_one_arrives(): void
    {
        $spec = 'schema-branches-3.2';
        $absent = ['spec' => $spec, 'path' => '/defaulted-int', 'json' => '{}'];
        $this->assertBlockInEveryMode($spec, [$absent], self::block(1, 1, [
            self::row('/defaulted-int', '/properties/p', 'property', ['absent'], ['present']),
        ]));
        $this->assertBlockInEveryMode($spec, [$absent, ['spec' => $spec, 'path' => '/defaulted-int', 'json' => '{"p":1}']], self::block(1, 0, []));
    }

    #[Test]
    public function a_declared_example_keeps_its_empty_objects(): void
    {
        $spec = 'schema-branches-3.2';
        // the spec loader hands the example's `{"child": {}}` over as `['child' => []]`
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/typed-example', 'json' => '{}']], self::block(1, 1, [
            self::row('/typed-example', '/properties/p', 'property', ['absent'], ['present']),
        ]));
    }

    #[Test]
    public function a_required_property_has_no_row_even_when_it_declares_a_default(): void
    {
        // A `default` does not make a required property optional (issue #921).
        $spec = 'schema-branches-3.2';
        foreach ($this->everyMode($spec, [['spec' => $spec, 'path' => '/required-default', 'json' => '{"p":1}']]) as $mode => [$console, $block]) {
            $this->assertSame(self::block(0, 0, []), $block, $mode);
            $this->assertStringContainsString("Schema branches: no schema location observed\n", $console, $mode);
        }
    }

    #[Test]
    public function arrays_held_to_one_length_side_are_not_listed(): void
    {
        $spec = 'schema-branches-3.2';
        // `least` (minItems 1) has no row; `none` (maxItems 0) is reached but cannot be shown non-empty
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/array-bounds', 'json' => '{"least":["a"],"none":[],"tags":["a"]}']], self::block(1, 1, [
            self::row('/array-bounds', '/properties/tags/items', 'array', ['non_empty'], ['empty']),
        ], unproven: 1));
    }

    #[Test]
    public function boolean_and_empty_schemas_are_recorded_without_being_descended(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/any-items', 'json' => '{"list":[]}']], self::block(2, 2, [
            self::row('/any-items', '/properties/list/items', 'array', ['empty'], ['non_empty']),
            self::row('/any-items', '/properties/p', 'property', ['absent'], ['present']),
        ]));

        $spec = 'schema-branches-3.0';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/any-items', 'json' => '{"list":[]}']], self::block(1, 1, [
            self::row('/any-items', '/properties/list/items', 'array', ['empty'], ['non_empty']),
        ]));
    }

    #[Test]
    public function a_prefix_array_is_judged_by_its_length_with_a_candidate_from_the_first_prefix_schema(): void
    {
        $spec = 'schema-branches-3.2';
        // `[null]` would fail `prefixItems[0]`; `[""]` passes
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/tuple', 'json' => '{"pair":[]}']], self::block(1, 1, [
            self::row('/tuple', '/properties/pair/items', 'array', ['empty'], ['non_empty']),
        ]));
        // nothing below a prefix array is walked, so its nullable `items` has no row
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/tuple-nullable', 'json' => '{"pair":["a"]}']], self::block(1, 1, [
            self::row('/tuple-nullable', '/properties/pair/items', 'array', ['non_empty'], ['empty']),
        ]));
    }

    #[Test]
    public function an_array_with_contains_has_no_row(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/contains', 'json' => '{"list":["a"],"tags":["a"]}']], self::block(1, 1, [
            self::row('/contains', '/properties/tags/items', 'array', ['non_empty'], ['empty']),
        ]));
    }

    #[Test]
    public function a_declared_property_under_unevaluated_properties_false_is_listed(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/unevaluated', 'json' => '{}']], self::block(1, 1, [
            self::row('/unevaluated', '/properties/p', 'property', ['absent'], ['present']),
        ]));
    }

    #[Test]
    #[DataProvider('provideA_proof_that_throws_proves_nothing_and_the_response_still_passesCases')]
    public function a_proof_that_throws_proves_nothing_and_the_response_still_passes(string $path): void
    {
        $spec = 'schema-branches-3.2';
        $body = ['spec' => $spec, 'path' => $path, 'json' => '{}'];
        $this->assertBlockInEveryMode($spec, [$body, $body], self::block(1, 1, [
            self::row($path, '/properties/q', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    public function a_root_array_is_recorded_at_items(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/root-list', 'json' => '["a"]']], self::block(1, 1, [
            self::row('/root-list', '/items', 'array', ['non_empty'], ['empty']),
        ]));
    }

    #[Test]
    public function a_root_that_is_an_object_or_an_array_is_recorded_as_the_type_it_was_validated_as(): void
    {
        $spec = 'schema-branches-3.2';
        // an adapter keeps a JSON `[]` an array
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/root-either', 'json' => '[]']], self::block(1, 1, [
            self::row('/root-either', '/items', 'array', ['empty'], ['non_empty']),
        ]));
        // a legacy `[]` is validated as `{}`
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/root-either', 'body' => []]], self::block(1, 1, [
            self::row('/root-either', '/properties/o', 'property', ['absent'], ['present']),
        ]));
    }

    #[Test]
    public function the_console_names_locations_reached_but_not_judged(): void
    {
        $spec = 'schema-branches-3.2';
        foreach ($this->everyMode($spec, [['spec' => $spec, 'path' => '/never', 'json' => '{}']]) as $mode => [$console, $block]) {
            $this->assertSame(self::block(0, 0, [], unproven: 1), $block, $mode);
            $this->assertStringContainsString(
                "Schema branches: no observed location could be judged\n"
                . "  1 reached location(s) not judged: no response or counterfactual showed their other outcome\n",
                $console,
                $mode,
            );
        }

        foreach ($this->everyMode($spec, [['spec' => $spec, 'path' => '/dead-prop', 'json' => '{"q":"x"}'], ['spec' => $spec, 'path' => '/dead-prop', 'json' => '{}']]) as $mode => [$console]) {
            $this->assertStringContainsString(
                "Schema branches: all 1 observed location(s) showed every outcome\n"
                . "  1 reached location(s) not judged: no response or counterfactual showed their other outcome\n",
                $console,
                $mode,
            );
        }
    }

    #[Test]
    public function an_enum_value_the_type_rules_out_is_not_listed(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/enum-typed', 'json' => '{"v":1}']], self::block(2, 2, [
            self::row('/enum-typed', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/enum-typed', '/properties/v/enum', 'enum', ['1'], ['2']),
        ]));
    }

    #[Test]
    public function enum_values_opis_holds_equal_share_the_token_of_the_first_declared(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/enum-zero', 'json' => '{"v":0}']], self::block(2, 2, [
            self::row('/enum-zero', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/enum-zero', '/properties/v/enum', 'enum', ['-0.0'], ['2']),
        ]));
    }

    #[Test]
    public function an_integer_and_the_float_of_the_same_value_are_one_enum_value(): void
    {
        $spec = 'schema-branches-3.2';
        // `enum: [1, 1.0, 2.5, true, null]`, and a body that sends `1.0`
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/enum-numbers', 'json' => '{"v":1.0}']], self::block(2, 2, [
            self::row('/enum-numbers', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/enum-numbers', '/properties/v/enum', 'enum', ['1'], ['2.5', 'null', 'true']),
        ]));
    }

    #[Test]
    public function a_declared_null_is_an_enum_value_in_openapi_30(): void
    {
        $spec = 'schema-branches-3.0';
        $string = ['spec' => $spec, 'path' => '/enum-null', 'json' => '{"v":"x"}'];
        $this->assertBlockInEveryMode($spec, [$string], self::block(2, 2, [
            self::row('/enum-null', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/enum-null', '/properties/v/enum', 'enum', ['"x"'], ['null']),
        ]));
        $this->assertBlockInEveryMode($spec, [$string, ['spec' => $spec, 'path' => '/enum-null', 'json' => '{"v":null}']], self::block(2, 1, [
            self::row('/enum-null', '/properties/c', 'property', ['absent'], ['present']),
        ]));
    }

    #[Test]
    public function the_null_openapi_30_adds_for_nullable_is_not_an_enum_value(): void
    {
        $spec = 'schema-branches-3.0';
        $null = ['spec' => $spec, 'path' => '/enum-converter-null', 'json' => '{"v":null}'];
        $this->assertBlockInEveryMode($spec, [$null], self::block(1, 1, [
            self::row('/enum-converter-null', '/properties/c', 'property', ['absent'], ['present']),
        ]));
        $this->assertBlockInEveryMode($spec, [$null, ['spec' => $spec, 'path' => '/enum-converter-null', 'json' => '{"v":"x"}']], self::block(2, 2, [
            self::row('/enum-converter-null', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/enum-converter-null', '/properties/v/enum', 'enum', ['"x"'], ['"y"']),
        ]));
    }

    #[Test]
    public function an_enum_value_a_sibling_keyword_rules_out_is_not_listed(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/enum-sibling', 'json' => '{"v":"a"}']], self::block(1, 1, [
            self::row('/enum-sibling', '/properties/c', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    public function an_enum_the_proof_budget_cuts_short_is_incomplete_and_never_listed_as_never(): void
    {
        $spec = 'schema-branches-3.2';
        // the second body never reaches the enum, so in a merge one worker alone holds the row
        $exchanges = [['spec' => $spec, 'path' => '/enum-wide', 'json' => '{"v":"m00"}'], ['spec' => $spec, 'path' => '/enum-wide', 'json' => '{"c":"x"}']];
        foreach ($this->everyMode($spec, $exchanges) as $mode => [$console, $block]) {
            $this->assertSame(self::block(2, 0, [], incomplete: [
                self::incomplete('/enum-wide', '/properties/v/enum', 'enum', ['"m00"']),
            ]), $block, $mode);
            $this->assertStringContainsString(
                "Schema branches: all 2 observed location(s) showed every outcome\n"
                . "  1 location(s) incomplete: the proof budget ran out, a probe failed, or a worker does not record the kind\n",
                $console,
                $mode,
            );
            $this->assertStringNotContainsString('enum: never', $console, $mode);
        }
    }

    #[Test]
    public function an_enum_whose_proof_throws_is_incomplete(): void
    {
        $spec = 'schema-branches-3.2';
        // only the object value reaches `x`, whose `pattern` opis parses on first use
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/enum-throws', 'json' => '{"v":1}']], self::block(1, 1, [
            self::row('/enum-throws', '/properties/c', 'property', ['absent'], ['present']),
        ], incomplete: [
            self::incomplete('/enum-throws', '/properties/v/enum', 'enum', ['1']),
        ]));
    }

    #[Test]
    public function enum_values_of_every_list_item_are_seen(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/enum-items', 'json' => '[{"status":"a"},{"status":"b"}]']], self::block(2, 2, [
            self::row('/enum-items', '/items', 'array', ['non_empty'], ['empty']),
            self::row('/enum-items', '/items/properties/status/enum', 'enum', ['"a"', '"b"'], ['"c"']),
        ]));
    }

    #[Test]
    public function the_console_shows_enum_values_as_declared_and_caps_each_row(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [['spec' => $spec, 'path' => '/enum-console', 'json' => '{"status":"done","level":"l1","note":null}']];
        foreach ($this->everyMode($spec, $exchanges) as $mode => [$console]) {
            $this->assertStringContainsString(
                "    /properties/level/enum  enum: never \"l2\", \"l3\", \"l4\", \"l5\", \"l6\" (+1 more)\n"
                . "    /properties/note/type  nullable: never non-null\n"
                . "    /properties/status/enum  enum: never \"archived\", \"draft\", \"in_progress\"\n",
                $console,
                $mode,
            );
        }
    }

    #[Test]
    public function a_merge_with_a_sidecar_that_does_not_record_enum_reports_enum_rows_as_incomplete(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [['spec' => $spec, 'path' => '/enum-typed', 'json' => '{"v":1}'], ['spec' => $spec, 'path' => '/enum-typed', 'json' => '{"v":2,"c":"x"}']];
        // worker 1 as an older Gesso writes it: version 1, without enum rows
        $downgrade = static function (array $sidecar, string $file): array {
            if (str_contains($file, 'w1')) {
                $state = json_decode((string) json_encode($sidecar['schemaBranches']), false, flags: JSON_THROW_ON_ERROR);
                foreach ($state->observations->{'schema-branches-3.2'}->{'GET /enum-typed'}->{'200:application/json'} as $pointer => $row) {
                    if ($row->kind === 'enum') {
                        unset($state->observations->{'schema-branches-3.2'}->{'GET /enum-typed'}->{'200:application/json'}->{$pointer});
                    }
                }
                $sidecar['schemaBranches'] = ['version' => 1, 'observations' => $state->observations];
            }

            return $sidecar;
        };
        foreach ([[$exchanges, '1'], [array_reverse($exchanges), '2']] as [$list, $seen]) {
            [, $json, $stderr] = $this->merge($spec, $list, edit: $downgrade);

            $this->assertSame(self::block(1, 0, [], incomplete: [
                self::incomplete('/enum-typed', '/properties/v/enum', 'enum', [$seen]),
            ]), $json[$spec]['schema_branches']);
            $this->assertStringContainsString(
                "[Gesso] NOTE: 1 worker sidecar(s) do not record the schema-branch kind(s) anyOf, enum, oneOf; those locations are reported as incomplete.\n",
                $stderr,
            );
        }
    }

    #[Test]
    public function a_union_lists_each_branch_matched_alone_and_each_one_a_value_proved(): void
    {
        $spec = 'schema-branches-3.2';
        // the integer branch is proven by its zero value, the boolean one by its `example`
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-one', 'json' => '{"v":"a"}']], self::block(2, 2, [
            self::row('/union-one', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/union-one', '/properties/v/oneOf', 'oneOf', ['0'], ['1', '2']),
        ]));
    }

    #[Test]
    public function a_branch_no_value_can_match_alone_is_never_listed(): void
    {
        $spec = 'schema-branches-3.2';
        // `oneOf: [number, integer]`: every integer matches both branches
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-unreachable', 'json' => '{"v":1.5}']], self::block(1, 1, [
            self::row('/union-unreachable', '/properties/c', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    public function an_instance_several_branches_match_records_none_of_them(): void
    {
        $spec = 'schema-branches-3.2';
        // `anyOf: [number, integer]`: `1` matches both, and so does the zero value tried for `1`
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-overlap', 'json' => '{"v":1}'], ['spec' => $spec, 'path' => '/union-overlap', 'json' => '{"v":1.5}']], self::block(1, 1, [
            self::row('/union-overlap', '/properties/c', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    public function boolean_branches_are_decided_without_a_probe(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-boolean', 'json' => '{"v":"a"}']], self::block(2, 2, [
            self::row('/union-boolean', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/union-boolean', '/properties/v/anyOf', 'anyOf', ['1'], ['2']),
        ]));
    }

    #[Test]
    public function an_openapi_30_empty_branch_matches_everything(): void
    {
        $spec = 'schema-branches-3.0';
        // `oneOf: [{type: string}, {}]`: a string matches both, so `0` is never proven
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-empty-branch', 'json' => '{"v":1}']], self::block(1, 1, [
            self::row('/union-empty-branch', '/properties/c', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    public function a_branch_is_probed_in_the_dialect_declared_above_it(): void
    {
        $spec = 'schema-branches-3.2';
        // Draft 07 ignores `prefixItems`, so `[1]` matches the array branch
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-dialect', 'json' => '{"v":[1]}']], self::block(2, 2, [
            self::row('/union-dialect', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/union-dialect', '/properties/v/oneOf', 'oneOf', ['0'], ['1']),
        ]));
    }

    #[Test]
    public function unions_a_branch_probe_cannot_decide_record_nothing(): void
    {
        $spec = 'schema-branches-3.2';
        foreach (['/union-anchor' => '{"v":"a"}', '/union-discriminated' => '{"v":{"kind":"cat"}}'] as $path => $json) {
            $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => $path, 'json' => $json]], self::block(1, 1, [
                self::row($path, '/properties/c', 'property', ['absent'], ['present']),
            ]));
        }
    }

    #[Test]
    public function the_null_openapi_30_adds_for_nullable_is_not_a_union_branch(): void
    {
        $spec = 'schema-branches-3.0';
        $null = ['spec' => $spec, 'path' => '/union-nullable', 'json' => '{"v":null}'];
        $this->assertBlockInEveryMode($spec, [$null], self::block(1, 1, [
            self::row('/union-nullable', '/properties/c', 'property', ['absent'], ['present']),
        ]));
        // the string branch also allows null, but null is no candidate for proving it
        $this->assertBlockInEveryMode($spec, [$null, ['spec' => $spec, 'path' => '/union-nullable', 'json' => '{"v":1}']], self::block(2, 2, [
            self::row('/union-nullable', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/union-nullable', '/properties/v/anyOf', 'anyOf', ['1'], ['0']),
        ]));
    }

    #[Test]
    public function an_openapi_30_null_a_typed_nullable_union_lets_through_is_a_branch_match(): void
    {
        $spec = 'schema-branches-3.0';
        // next to `type: string`, `nullable` widens the type and adds no branch
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-typed-nullable', 'json' => '{"v":null}']], self::block(2, 2, [
            self::row('/union-typed-nullable', '/properties/c', 'property', ['absent'], ['present']),
            self::row('/union-typed-nullable', '/properties/v/anyOf', 'anyOf', ['0'], ['1']),
        ]));
    }

    #[Test]
    public function the_null_openapi_30_adds_for_nullable_proves_no_union_branch(): void
    {
        $spec = 'schema-branches-3.0';
        // the string branch's only candidate is its `example: null`
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-null-example', 'json' => '{"v":1}']], self::block(1, 1, [
            self::row('/union-null-example', '/properties/c', 'property', ['absent'], ['present']),
        ], unproven: 1));
    }

    #[Test]
    public function a_union_whose_probe_throws_is_incomplete(): void
    {
        $spec = 'schema-branches-3.2';
        // only the `example` of the object branch reaches `x`, whose `pattern` opis parses on first use
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-throws', 'json' => '{"v":1}']], self::block(1, 1, [
            self::row('/union-throws', '/properties/c', 'property', ['absent'], ['present']),
        ], incomplete: [
            self::incomplete('/union-throws', '/properties/v/oneOf', 'oneOf', ['0']),
        ]));
    }

    #[Test]
    public function union_branches_of_every_list_item_are_seen(): void
    {
        $spec = 'schema-branches-3.2';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-items', 'json' => '["a",1]']], self::block(2, 2, [
            self::row('/union-items', '/items', 'array', ['non_empty'], ['empty']),
            self::row('/union-items', '/items/anyOf', 'anyOf', ['0', '1'], ['2']),
        ]));
    }

    #[Test]
    public function a_union_the_probe_budget_cuts_short_is_incomplete_and_never_listed_as_never(): void
    {
        $spec = 'schema-branches-3.2';
        // two probes per item: the 257th item finds the budget spent
        $items = '[' . implode(',', array_fill(0, SchemaBranchObserver::PROBE_BUDGET / 2, '"a"')) . ',"a"]';
        $exchanges = [['spec' => $spec, 'path' => '/union-wide', 'json' => $items], ['spec' => $spec, 'path' => '/union-wide', 'json' => '[]']];
        foreach ($this->everyMode($spec, $exchanges) as $mode => [$console, $block]) {
            $this->assertSame(self::block(1, 0, [], incomplete: [
                self::incomplete('/union-wide', '/items/oneOf', 'oneOf', ['0']),
            ]), $block, $mode);
            $this->assertStringNotContainsString('oneOf: never', $console, $mode);
        }
    }

    #[Test]
    public function the_probe_budget_a_body_spends_does_not_depend_on_earlier_bodies(): void
    {
        $spec = 'schema-branches-3.2';
        // 254 items spend 508 probes; proving the list's integer branch takes the
        // last two, whether or not an earlier body already showed that branch
        $wide = '{"list":[' . implode(',', array_fill(0, 254, '"a"')) . '],"w":"a"}';
        $this->assertBlockInEveryMode($spec, [['spec' => $spec, 'path' => '/union-budget', 'json' => '{"list":[1],"w":"a"}'], ['spec' => $spec, 'path' => '/union-budget', 'json' => $wide]], self::block(2, 1, [
            self::row('/union-budget', '/properties/list/items', 'array', ['non_empty'], ['empty']),
        ], incomplete: [
            self::incomplete('/union-budget', '/properties/w/oneOf', 'oneOf', ['0']),
        ]));
    }

    #[Test]
    public function the_console_names_never_matched_branches_by_index(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [['spec' => $spec, 'path' => '/union-console', 'json' => '{"v":"a"}']];
        foreach ($this->everyMode($spec, $exchanges) as $mode => [$console]) {
            $this->assertStringContainsString("    /properties/v/oneOf  oneOf: never 1, 2\n", $console, $mode);
        }
    }

    #[Test]
    public function a_merge_with_a_sidecar_that_does_not_record_unions_reports_union_rows_as_incomplete(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [['spec' => $spec, 'path' => '/union-one', 'json' => '{"v":"a"}'], ['spec' => $spec, 'path' => '/union-one', 'json' => '{"v":1,"c":"x"}']];
        // worker 1 as the first Gesso with `kinds` writes it: no union kinds, no union rows
        $downgrade = static function (array $sidecar, string $file): array {
            if (str_contains($file, 'w1')) {
                $state = json_decode((string) json_encode($sidecar['schemaBranches']), false, flags: JSON_THROW_ON_ERROR);
                unset($state->observations->{'schema-branches-3.2'}->{'GET /union-one'}->{'200:application/json'}->{'/properties/v/oneOf'});
                $state->kinds = ['array', 'enum', 'nullable', 'property'];
                $sidecar['schemaBranches'] = $state;
            }

            return $sidecar;
        };
        foreach ([[$exchanges, '0'], [array_reverse($exchanges), '1']] as [$list, $seen]) {
            [, $json, $stderr] = $this->merge($spec, $list, edit: $downgrade);

            $this->assertSame(self::block(1, 0, [], incomplete: [
                self::incomplete('/union-one', '/properties/v/oneOf', 'oneOf', [$seen]),
            ]), $json[$spec]['schema_branches']);
            $this->assertStringContainsString(
                "[Gesso] NOTE: 1 worker sidecar(s) do not record the schema-branch kind(s) anyOf, oneOf; those locations are reported as incomplete.\n",
                $stderr,
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $oneSided
     * @param list<array<string, mixed>> $incomplete
     *
     * @return array<string, mixed>
     */
    private static function block(int $observed, int $oneSidedCount, array $oneSided, int $unproven = 0, array $incomplete = []): array
    {
        return [
            'locations_observed' => $observed,
            'locations_one_sided' => $oneSidedCount,
            'locations_unproven' => $unproven,
            'locations_incomplete' => count($incomplete),
            'workers_missing' => 0,
            'one_sided' => $oneSided,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * @param list<string> $seen
     * @param list<string> $unseen
     *
     * @return array<string, mixed>
     */
    private static function row(string $path, string $pointer, string $kind, array $seen, array $unseen): array
    {
        return [
            'endpoint' => 'GET ' . $path,
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'schema_pointer' => $pointer,
            'kind' => $kind,
            'seen' => $seen,
            'unseen' => $unseen,
        ];
    }

    /**
     * @param list<string> $seen
     *
     * @return array<string, mixed>
     */
    private static function incomplete(string $path, string $pointer, string $kind, array $seen): array
    {
        return [
            'endpoint' => 'GET ' . $path,
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'schema_pointer' => $pointer,
            'kind' => $kind,
            'seen' => $seen,
        ];
    }

    /**
     * Run the exchanges sequentially, one per merged worker, and one per
     * merged worker in reverse order; every exchange must be accepted.
     *
     * @param list<Exchange> $exchanges
     *
     * @return array<string, array{string, mixed}> mode => [console, schema_branches block]
     */
    private function everyMode(string $spec, array $exchanges): array
    {
        $runs = [];
        foreach (['sequential' => $exchanges, 'merge' => $exchanges, 'merge reversed' => array_reverse($exchanges)] as $mode => $list) {
            $this->outcomes = [];
            [$console, $json] = $mode === 'sequential' ? $this->sequential($spec, $list) : $this->merge($spec, $list);
            $this->assertSame(array_fill(0, count($list), OpenApiValidationOutcome::Success), $this->outcomes, "{$mode}: every exchange is accepted");
            $this->assertIsArray($json[$spec]);
            $runs[$mode] = [$console, $json[$spec]['schema_branches'] ?? null];
        }

        return $runs;
    }

    /**
     * @param list<Exchange> $exchanges
     * @param array<string, mixed> $block
     */
    private function assertBlockInEveryMode(string $spec, array $exchanges, array $block): void
    {
        foreach ($this->everyMode($spec, $exchanges) as $mode => [, $actual]) {
            $this->assertSame($block, $actual, $mode);
        }
    }

    /**
     * @param list<Exchange> $exchanges
     */
    private function validate(array $exchanges, bool $recording): void
    {
        SchemaBranchTracker::current()->setRecording($recording);
        $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
        foreach ($exchanges as $exchange) {
            $this->outcomes[] = $validator->validate(
                $exchange['spec'],
                'GET',
                $exchange['path'],
                $exchange['status'] ?? 200,
                // decoded afresh for every run: opis writes `default` values into the body it validates
                DecodedBody::fromLegacy(isset($exchange['json']) ? DecodedBody::decodeJson($exchange['json']) : $exchange['body'] ?? null),
                $exchange['contentType'] ?? 'application/json',
            )->outcome();
        }
    }

    /**
     * @param list<Exchange> $exchanges
     * @param null|list<int> $recordingWorkers null records everything; `[]` leaves the feature off
     *
     * @return array{string, array<string, mixed>, string, list<array<string, mixed>>}
     */
    private function sequential(string $spec, array $exchanges, ?array $recordingWorkers = null, ConsoleOutput $mode = ConsoleOutput::DEFAULT): array
    {
        $this->cleanOutputs();
        $this->startProcess();
        $this->validate($exchanges, $recordingWorkers === null);
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: [$spec],
            outputFile: null,
            consoleOutput: $mode,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            exitHandler: static function (): void {},
            jsonOutput: $this->dir . '/coverage.json',
        );
        ob_start();
        $subscriber->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
        $console = (string) ob_get_clean();

        return [$console, $this->specsOf($this->dir . '/coverage.json'), $stderr, []];
    }

    /**
     * One exchange per worker, each written through the subscriber's worker path.
     *
     * @param list<Exchange> $exchanges
     * @param null|list<int> $recordingWorkers indexes of the workers with the feature on; null = all
     * @param null|Closure(array<string, mixed>, string): array<string, mixed> $edit rewrites each decoded sidecar, given its file name, before the merge
     *
     * @return array{string, array<string, mixed>, string, list<array<string, mixed>>}
     */
    private function merge(string $spec, array $exchanges, ?array $recordingWorkers = null, ?Closure $edit = null): array
    {
        $this->cleanOutputs();
        $sidecars = [];
        foreach ($exchanges as $i => $exchange) {
            $this->startProcess();
            $recording = $recordingWorkers === null || in_array($i, $recordingWorkers, true);
            $this->validate([$exchange], $recording);
            putenv('GESSO_SIDECAR_TOKEN=w' . $i);
            (new CoverageReportSubscriber(
                specs: [$spec],
                outputFile: null,
                consoleOutput: ConsoleOutput::DEFAULT,
                githubSummaryPath: null,
                stderrWriter: static function (): void {},
                sidecarDir: $this->dir . '/sidecars',
            ))->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
            putenv('GESSO_SIDECAR_TOKEN');
        }
        foreach (glob($this->dir . '/sidecars/*.json') ?: [] as $file) {
            $decoded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            if ($edit !== null) {
                $decoded = $edit($decoded, $file);
                file_put_contents($file, json_encode($decoded, JSON_THROW_ON_ERROR));
            }
            $sidecars[] = $decoded;
        }
        $this->assertCount(count($exchanges), $sidecars);

        $this->startProcess();
        $stdout = '';
        $stderr = '';
        (new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
        ))->run([
            'sidecar_dir' => $this->dir . '/sidecars',
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => [$spec],
            'json_output' => $this->dir . '/coverage.json',
            'console_output' => ConsoleOutput::DEFAULT->value,
            'github_step_summary' => '',
            'cleanup' => false,
        ]);

        return [$stdout, $this->specsOf($this->dir . '/coverage.json'), $stderr, $sidecars];
    }

    /** @return array<string, mixed> */
    private function specsOf(string $file): array
    {
        $this->assertFileExists($file);
        $decoded = self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($file));
        $this->assertTrue(array_key_exists('specs', $decoded) && is_array($decoded['specs']));

        /** @var array<string, mixed> */
        return $decoded['specs'];
    }

    private function cleanOutputs(): void
    {
        foreach ([$this->dir . '/coverage.json', ...(glob($this->dir . '/sidecars/*.json') ?: [])] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    /** A fresh process, as a sequential run or one worker starts it. */
    private function startProcess(): void
    {
        $this->resetProcessState();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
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
