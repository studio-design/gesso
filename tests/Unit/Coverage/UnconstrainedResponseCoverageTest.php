<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Baseline\CoverageBaselineEntry;
use Studio\Gesso\Baseline\CoverageBaselineEvaluator;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\CoverageSidecarWriter;
use Studio\Gesso\Coverage\HtmlCoverageRenderer;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\MarkdownCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_keys;
use function file_put_contents;
use function glob;
use function json_decode;
use function json_encode;
use function ltrim;
use function mkdir;
use function ob_end_clean;
use function ob_start;
use function rmdir;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Issue #776: a response validated only against a schema that accepts every
 * JSON value is covered, and flagged as unconstrained.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type ResponseRow from OpenApiCoverageTracker
 */
final class UnconstrainedResponseCoverageTest extends TestCase
{
    private const SPEC = 'unconstrained-responses';
    private OpenApiCoverageTracker $tracker;
    private OpenApiResponseValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tracker = new OpenApiCoverageTracker();
        OpenApiCoverageTracker::setCurrent($this->tracker);
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        $this->validator = new OpenApiResponseValidator(strictRequiredTracker: new StrictRequiredTracker());
    }

    protected function tearDown(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideA_schema_of_one_annotation_keyword_accepts_every_body_and_is_reported_unconstrainedCases(): iterable
    {
        yield 'OpenAPI 3.0' => ['3.0.3'];
        yield 'OpenAPI 3.1' => ['3.1.0'];
    }

    #[Test]
    public function validated_empty_schema_responses_are_reported_unconstrained(): void
    {
        $this->validateEveryPlainPath();

        $result = $this->tracker->computeCoverageOn(self::SPEC);

        $this->assertSame([
            'GET /annotated 200 application/json' => true,
            'GET /empty 200 application/json' => true,
            'GET /missing 200 application/json' => true,
            'GET /none 204 *' => false,
            'GET /ref 200 application/json' => true,
            'GET /text 200 text/plain' => false,
            'GET /typed 200 application/json' => false,
            'GET /untyped 200 application/json' => true,
        ], $this->unconstrainedFlags($result, exclude: 'GET /fallback'));
        $this->assertSame(8, $result['responseCovered']);
        $this->assertSame(5, $result['responseUnconstrained']);
        foreach ($result['endpoints'] as $endpoint) {
            if ($endpoint['endpoint'] === 'GET /empty') {
                $this->assertSame(1, $endpoint['unconstrainedResponseCount']);
            }
            if ($endpoint['endpoint'] === 'GET /typed') {
                $this->assertSame(0, $endpoint['unconstrainedResponseCount']);
            }
        }
    }

    #[Test]
    public function a_range_or_default_row_validated_only_through_another_status_is_not_unconstrained(): void
    {
        $this->validator->validate(self::SPEC, 'GET', '/fallback', 200, DecodedBody::present(['id' => 1]), 'application/json');

        $flags = $this->unconstrainedFlags($this->tracker->computeCoverageOn(self::SPEC), only: 'GET /fallback');

        $this->assertSame([
            'GET /fallback 200 application/json' => false,
            'GET /fallback 2XX application/json' => false,
            'GET /fallback default application/json' => false,
        ], $flags);
        $this->assertSame(ResponseCoverageState::Validated, $this->row('GET /fallback', '2XX')['state']);
    }

    #[Test]
    public function a_response_that_selects_the_range_or_default_row_makes_it_unconstrained(): void
    {
        $this->validator->validate(self::SPEC, 'GET', '/fallback', 201, DecodedBody::present('anything'), 'application/json');
        $this->validator->validate(self::SPEC, 'GET', '/fallback', 404, DecodedBody::present('anything'), 'application/json');

        $this->assertSame([
            'GET /fallback 200 application/json' => false,
            'GET /fallback 2XX application/json' => true,
            'GET /fallback default application/json' => true,
        ], $this->unconstrainedFlags($this->tracker->computeCoverageOn(self::SPEC), only: 'GET /fallback'));
    }

    #[Test]
    public function validating_one_key_does_not_flag_an_empty_key_that_differs_only_in_case(): void
    {
        $this->assertTrue($this->validator->validate('unconstrained-case-keys', 'GET', '/case', 200, DecodedBody::present(['id' => 1]), 'application/json')->isValid());

        $this->assertSame(
            ['GET /case 200 application/json' => false, 'GET /case 200 Application/JSON' => false],
            $this->unconstrainedFlags($this->tracker->computeCoverageOn('unconstrained-case-keys')),
        );
    }

    #[Test]
    public function an_observation_without_a_content_type_does_not_make_the_json_row_unconstrained(): void
    {
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/empty', '200', null, schemaValidated: true);

        $row = $this->row('GET /empty', '200');
        $this->assertSame(ResponseCoverageState::Validated, $row['state']);
        $this->assertFalse($row['unconstrained']);
    }

    #[Test]
    public function uncovered_and_skipped_empty_schema_rows_are_not_unconstrained(): void
    {
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: false, skipReason: 'skip');

        $result = $this->tracker->computeCoverageOn(self::SPEC);

        $this->assertSame(0, $result['responseUnconstrained']);
        $this->assertFalse($this->row('GET /empty', '200')['unconstrained']);
        $this->assertFalse($this->row('GET /missing', '200')['unconstrained']);
    }

    #[Test]
    public function a_skip_and_validations_from_two_workers_merge_into_one_unconstrained_row_in_either_order(): void
    {
        $first = new OpenApiCoverageTracker();
        $first->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: true);
        $first->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: true);
        $second = new OpenApiCoverageTracker();
        $second->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: false, skipReason: 'skip');
        $second->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: true);

        foreach ([[$first, $second], [$second, $first]] as [$a, $b]) {
            $merged = new OpenApiCoverageTracker();
            $merged->importStateOn($a->exportStateOn());
            $merged->importStateOn($b->exportStateOn());
            $result = $merged->computeCoverageOn(self::SPEC);

            $this->assertSame(1, $result['responseUnconstrained']);
            $this->assertSame(['GET /empty 200 application/json' => true], $this->unconstrainedFlags($result, only: 'GET /empty'));
        }
    }

    /**
     * Issue #856: the sequential subscriber and `coverage:merge` print the
     * same GSO410 line for the same observations.
     */
    #[Test]
    public function the_constrained_response_gate_reads_the_same_in_sequential_and_merged_runs(): void
    {
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: true);
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/typed', '200', 'application/json', schemaValidated: true);
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/untyped', '200', 'application/json', schemaValidated: true);
        $dir = sys_get_temp_dir() . '/gesso-constrained-gate-' . uniqid('', true);
        mkdir($dir);

        try {
            $sequential = '';
            $subscriber = new CoverageReportSubscriber(
                specs: [self::SPEC],
                outputFile: null,
                consoleOutput: ConsoleOutput::DEFAULT,
                githubSummaryPath: null,
                coverageTracker: $this->tracker,
                stderrWriter: static function (string $msg) use (&$sequential): void {
                    $sequential .= $msg;
                },
                sidecarDir: $dir,
                minCoverageStrict: true,
                exitHandler: static function (int $code): void {},
                minConstrainedResponseCoverage: 100.0,
            );
            ob_start();
            $subscriber->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
            ob_end_clean();

            CoverageSidecarWriter::write($dir, '1', ['envelopeVersion' => CoverageSidecarEnvelope::ENVELOPE_VERSION, 'coverage' => $this->tracker->exportStateOn()]);
            $merged = '';
            $exit = (new CoverageMergeCommand(
                stderrWriter: static function (string $msg) use (&$merged): void {
                    $merged .= $msg;
                },
                stdoutWriter: static fn(string $msg): null => null,
            ))->run([
                'sidecar_dir' => $dir,
                'spec_base_path' => __DIR__ . '/../../fixtures/specs',
                'specs' => [self::SPEC],
                'min_constrained_response_coverage' => 100.0,
                'min_coverage_strict' => true,
            ]);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }

        $line = "[OpenAPI Coverage] FAIL: [GSO410] constrained response coverage 33.3% < threshold 100%.\n";
        $this->assertStringContainsString($line, $sequential);
        $this->assertStringContainsString($line, $merged);
        $this->assertSame(1, $exit);
    }

    #[Test]
    public function the_coverage_baseline_does_not_list_unconstrained_rows(): void
    {
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: true);
        $result = $this->tracker->computeCoverageOn(self::SPEC);

        $this->assertSame(1, $result['responseUnconstrained']);
        $this->assertFalse(CoverageBaselineEvaluator::collect([self::SPEC => $result])->contains(
            CoverageBaselineEntry::create(self::SPEC, 'GET', '/empty', '200', 'application/json'),
        ));
    }

    #[Test]
    public function every_renderer_shows_the_unconstrained_rows(): void
    {
        $this->validateEveryPlainPath();
        $results = [self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)];

        $console = ConsoleCoverageRenderer::render($results, ConsoleOutput::ALL);
        $this->assertStringContainsString("        responses: 8/11 covered (72.7%), 0 skipped, 3 uncovered, 5 unconstrained\n", $console);
        $this->assertStringContainsString("  ✓ GET /empty  (1/1 responses, 1 unconstrained)\n", $console);
        $this->assertStringContainsString("  ✓ GET /typed  (1/1 responses)\n", $console);
        $this->assertStringContainsString("      ✓ 200    application/json                [1] unconstrained\n", $console);
        $this->assertStringContainsString(
            'responses 8/11 (72.7%, 3 uncovered, 0 skipped, 5 unconstrained)',
            ConsoleCoverageRenderer::render($results, ConsoleOutput::SUMMARY),
        );

        $markdown = MarkdownCoverageRenderer::render($results);
        $this->assertStringContainsString('_responses: 8/11 covered (72.7%) — 0 skipped, 3 uncovered, 5 unconstrained, ', $markdown);
        $this->assertStringContainsString('| :white_check_mark: | `GET /empty` | 1/1 (1 unconstrained) |', $markdown);
        $this->assertStringContainsString('| :white_check_mark: | `GET /typed` | 1/1 |', $markdown);
        $this->assertStringContainsString('| :white_check_mark: 200 | application/json | validated (1 hits, unconstrained) |', $markdown);

        $html = HtmlCoverageRenderer::render($results);
        $this->assertStringContainsString('<tr class="state-validated unconstrained"><td>200</td><td>application/json</td><td>validated (unconstrained)</td>', $html);
        $this->assertStringContainsString('<tr class="state-validated"><td>200</td><td>application/json</td><td>validated</td>', $html);
        $this->assertStringContainsString(', 5 unconstrained</p>', $html);

        /** @var array{aggregate: array<string, mixed>, specs: array<string, array{aggregates: array<string, mixed>, endpoints: list<array<string, mixed>>}>} $json */
        $json = json_decode(JsonCoverageRenderer::render($results), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(5, $json['aggregate']['response_unconstrained']);
        $this->assertSame(5, $json['specs'][self::SPEC]['aggregates']['response_unconstrained']);
        $endpoints = [];
        foreach ($json['specs'][self::SPEC]['endpoints'] as $endpoint) {
            $endpoints[$endpoint['endpoint']] = $endpoint;
        }
        $this->assertSame(1, $endpoints['GET /empty']['unconstrained_response_count']);
        $this->assertTrue($endpoints['GET /empty']['responses'][0]['unconstrained']);
        $this->assertSame(0, $endpoints['GET /typed']['unconstrained_response_count']);
        $this->assertFalse($endpoints['GET /typed']['responses'][0]['unconstrained']);
    }

    #[Test]
    public function renderers_print_no_unconstrained_text_when_no_row_is_unconstrained(): void
    {
        $this->validator->validate(self::SPEC, 'GET', '/typed', 200, DecodedBody::present(['id' => 1]), 'application/json');
        $results = [self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)];

        foreach ([
            ConsoleCoverageRenderer::render($results, ConsoleOutput::ALL),
            ConsoleCoverageRenderer::render($results, ConsoleOutput::SUMMARY),
            MarkdownCoverageRenderer::render($results),
        ] as $rendered) {
            // The only mention left is the spec name itself.
            $this->assertSame(substr_count($rendered, self::SPEC), substr_count($rendered, 'unconstrained'));
        }
        $html = HtmlCoverageRenderer::render($results);
        $this->assertStringNotContainsString(' unconstrained"', $html);
        $this->assertStringNotContainsString('(unconstrained)', $html);
        $this->assertStringNotContainsString(' unconstrained</p>', $html);

        /** @var array{aggregate: array<string, mixed>, specs: array<string, array{aggregates: array<string, mixed>}>} $json */
        $json = json_decode(JsonCoverageRenderer::render($results), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $json['aggregate']['response_unconstrained']);
        $this->assertSame(0, $json['specs'][self::SPEC]['aggregates']['response_unconstrained']);
    }

    /**
     * Issue #937: every keyword the predicate skips as annotation-only must
     * let the validator accept any body, and a schema of only that keyword
     * is reported unconstrained.
     */
    #[Test]
    #[DataProvider('provideA_schema_of_one_annotation_keyword_accepts_every_body_and_is_reported_unconstrainedCases')]
    public function a_schema_of_one_annotation_keyword_accepts_every_body_and_is_reported_unconstrained(string $openapi): void
    {
        $keywords = [
            'summary' => 's',
            'description' => 'd',
            'title' => 't',
            '$comment' => 'c',
            'deprecated' => true,
            'example' => ['id' => 1],
            'examples' => [['id' => 1]],
            'externalDocs' => ['url' => 'https://docs.studio.test'],
            'xml' => ['name' => 'x'],
            'default' => ['id' => 1],
            'readOnly' => true,
            'writeOnly' => true,
            'x-internal' => true,
        ];
        $paths = [];
        foreach ($keywords as $keyword => $value) {
            $paths['/' . ltrim($keyword, '$')] = ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => [$keyword => $value]]],
            ]]]];
        }
        $dir = sys_get_temp_dir() . '/gesso-annotation-only-' . uniqid();
        mkdir($dir);
        $spec = 'annotation-only';
        file_put_contents("{$dir}/{$spec}.json", json_encode(
            ['openapi' => $openapi, 'info' => ['title' => 't', 'version' => '1'], 'paths' => $paths],
            JSON_THROW_ON_ERROR,
        ));

        try {
            OpenApiSpecLoader::configure($dir);
            foreach (array_keys($paths) as $path) {
                foreach ([0, 'x', true, [1, 'a'], ['other' => 'shape']] as $body) {
                    $this->assertTrue(
                        $this->validator->validate($spec, 'GET', $path, 200, DecodedBody::fromLegacy($body), 'application/json')->isValid(),
                        $path . ' ' . json_encode($body),
                    );
                }
            }

            $flags = $this->unconstrainedFlags($this->tracker->computeCoverageOn($spec));
        } finally {
            unlink("{$dir}/{$spec}.json");
            rmdir($dir);
        }

        foreach (array_keys($paths) as $path) {
            $this->assertTrue($flags["GET {$path} 200 application/json"], $path);
        }
    }

    private function validateEveryPlainPath(): void
    {
        foreach (['/empty', '/missing', '/ref', '/untyped', '/annotated', '/typed'] as $path) {
            $this->assertTrue(
                $this->validator->validate(self::SPEC, 'GET', $path, 200, DecodedBody::present(['id' => 1]), 'application/json')->isValid(),
                $path,
            );
        }
        $this->assertTrue($this->validator->validate(self::SPEC, 'GET', '/none', 204, DecodedBody::absent())->isValid());
        $this->assertTrue($this->validator->validate(self::SPEC, 'GET', '/text', 200, DecodedBody::present('hello'), 'text/plain')->isValid());
    }

    /**
     * @param CoverageResult $result
     *
     * @return array<string, bool>
     */
    private function unconstrainedFlags(array $result, ?string $only = null, ?string $exclude = null): array
    {
        $flags = [];
        foreach ($result['endpoints'] as $endpoint) {
            if (($only !== null && $endpoint['endpoint'] !== $only) || $endpoint['endpoint'] === $exclude) {
                continue;
            }
            foreach ($endpoint['responses'] as $row) {
                $flags[$endpoint['endpoint'] . ' ' . $row['statusKey'] . ' ' . $row['contentTypeKey']] = $row['unconstrained'];
            }
        }

        return $flags;
    }

    /**
     * @return ResponseRow
     */
    private function row(string $endpointKey, string $statusKey): array
    {
        foreach ($this->tracker->computeCoverageOn(self::SPEC)['endpoints'] as $endpoint) {
            if ($endpoint['endpoint'] !== $endpointKey) {
                continue;
            }
            foreach ($endpoint['responses'] as $row) {
                if ($row['statusKey'] === $statusKey) {
                    return $row;
                }
            }
        }

        $this->fail("No row {$endpointKey} {$statusKey}");
    }
}
