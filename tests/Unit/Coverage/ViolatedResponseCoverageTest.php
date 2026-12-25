<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\CoverageBaselineEntry;
use Studio\Gesso\Baseline\CoverageBaselineEvaluator;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\CoverageThresholdEvaluator;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\HtmlCoverageRenderer;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\JUnitCoverageRenderer;
use Studio\Gesso\Coverage\MarkdownCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_column;
use function json_decode;
use function json_encode;

/**
 * Issue #1141: a response every observation of which failed validation is
 * `violated`, not covered.
 */
class ViolatedResponseCoverageTest extends TestCase
{
    private const SPEC = 'petstore-3.0';
    private OpenApiCoverageTracker $tracker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tracker = new OpenApiCoverageTracker();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function a_row_with_only_failing_observations_is_violated(): void
    {
        $this->record('200', violated: true);
        $this->record('200', violated: true);

        $result = $this->tracker->computeCoverageOn(self::SPEC);
        $row = $this->row($result, 'GET /v1/pets', '200');

        $this->assertSame(ResponseCoverageState::Violated, $row['state']);
        $this->assertSame(2, $row['hits']);
        $this->assertFalse($row['directlyValidated']);
        $this->assertSame(0, $result['responseCovered']);
        $this->assertSame(1, $result['responseViolated']);
        $this->assertSame($result['responseTotal'] - 1, $result['responseUncovered']);
    }

    #[Test]
    public function one_passing_observation_covers_a_violated_row(): void
    {
        foreach ([[true, false], [false, true]] as $order) {
            $this->tracker->resetOn();
            foreach ($order as $violated) {
                $this->record('200', violated: $violated);
            }
            $result = $this->tracker->computeCoverageOn(self::SPEC);
            $row = $this->row($result, 'GET /v1/pets', '200');

            $this->assertSame(ResponseCoverageState::Validated, $row['state']);
            $this->assertSame(2, $row['hits']);
            $this->assertSame(0, $result['responseViolated']);
        }
    }

    #[Test]
    public function a_failure_under_the_wildcard_key_keeps_the_hits_of_a_validated_row(): void
    {
        $this->record('200', violated: false);
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/v1/pets', '200', null, schemaValidated: true, violated: true);

        $row = $this->row($this->tracker->computeCoverageOn(self::SPEC), 'GET /v1/pets', '200');

        $this->assertSame(ResponseCoverageState::Validated, $row['state']);
        $this->assertSame(2, $row['hits']);
    }

    #[Test]
    public function violated_outranks_skipped(): void
    {
        foreach ([[true, false], [false, true]] as $order) {
            $this->tracker->resetOn();
            foreach ($order as $violated) {
                $this->tracker->recordResponseOn(self::SPEC, 'GET', '/v1/pets', '200', 'application/json', schemaValidated: false, skipReason: $violated ? null : 'skip', violated: $violated);
            }
            // The same through two recorded keys that reach one row.
            $this->tracker->recordResponseOn(self::SPEC, 'GET', '/v1/pets', '422', null, schemaValidated: $order[0], violated: $order[0]);
            $this->tracker->recordResponseOn(self::SPEC, 'GET', '/v1/pets', '422', 'application/problem+json', schemaValidated: $order[1], violated: $order[1]);
            $result = $this->tracker->computeCoverageOn(self::SPEC);

            foreach (['200', '422'] as $status) {
                $row = $this->row($result, 'GET /v1/pets', $status);
                $this->assertSame(ResponseCoverageState::Violated, $row['state']);
                $this->assertNull($row['skipReason']);
            }
            $this->assertSame(1, $this->row($result, 'GET /v1/pets', '422')['hits']);
        }
    }

    #[Test]
    public function a_violation_only_endpoint_is_partial(): void
    {
        $this->record('200', violated: true);

        $endpoint = $this->endpoint($this->tracker->computeCoverageOn(self::SPEC), 'GET /v1/pets');

        $this->assertSame(EndpointCoverageState::Partial, $endpoint['state']);
        $this->assertSame(1, $endpoint['violatedResponseCount']);
        $this->assertSame(0, $endpoint['coveredResponseCount']);
    }

    #[Test]
    public function violated_state_round_trips_through_export_and_import(): void
    {
        $this->record('200', violated: true);
        $state = json_decode((string) json_encode($this->tracker->exportStateOn()), true);
        $merged = new OpenApiCoverageTracker();
        $merged->importStateOn($state);

        $row = $this->row($merged->computeCoverageOn(self::SPEC), 'GET /v1/pets', '200');

        $this->assertSame(ResponseCoverageState::Violated, $row['state']);
    }

    #[Test]
    public function violated_rows_do_not_count_and_the_threshold_line_names_them(): void
    {
        $this->record('200', violated: true);
        $this->record('422', violated: false);

        $gate = CoverageThresholdEvaluator::evaluate(
            [self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)],
            [],
            minEndpointPct: null,
            minResponsePct: 100.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertFalse($gate['passed']);
        $this->assertStringContainsString('threshold 100%; 1 violated response(s) do not count.', $gate['message']);
    }

    #[Test]
    public function a_violated_row_is_a_baseline_entry(): void
    {
        $this->record('200', violated: true);

        $baseline = CoverageBaselineEvaluator::collect([self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)]);

        $this->assertTrue($baseline->contains(new CoverageBaselineEntry(self::SPEC, 'GET', '/v1/pets', '200', 'application/json')));
    }

    #[Test]
    public function console_names_violated_rows(): void
    {
        $this->record('200', violated: true);
        $this->record('422', violated: false);
        $results = [self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)];

        $all = ConsoleCoverageRenderer::render($results, ConsoleOutput::ALL);
        $this->assertStringContainsString('covered (', $all);
        $this->assertStringContainsString(' uncovered, 1 violated', $all);
        $this->assertStringContainsString('*=any/no content-type  !=violated', $all);
        $this->assertStringContainsString('GET /v1/pets  (1/4 responses, 1 violated)', $all);
        $this->assertStringContainsString("! 200    application/json                violated [1]\n", $all);
        $this->assertStringContainsString('violated [1]', ConsoleCoverageRenderer::render($results, ConsoleOutput::UNCOVERED_ONLY));
        $this->assertStringContainsString('0 skipped, 1 violated), gate off', ConsoleCoverageRenderer::render($results, ConsoleOutput::SUMMARY));
    }

    #[Test]
    public function console_active_only_counts_a_violated_row_as_activity(): void
    {
        $this->record('200', violated: true);

        $output = ConsoleCoverageRenderer::render([self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)], ConsoleOutput::ACTIVE_ONLY);

        $this->assertStringNotContainsString('no test activity', $output);
    }

    #[Test]
    public function a_report_without_violated_rows_does_not_mention_them(): void
    {
        $this->record('200', violated: false);
        $results = [self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)];

        foreach ([
            ConsoleCoverageRenderer::render($results, ConsoleOutput::ALL),
            ConsoleCoverageRenderer::render($results, ConsoleOutput::SUMMARY),
            MarkdownCoverageRenderer::render($results),
            HtmlCoverageRenderer::render($results),
            JUnitCoverageRenderer::render($results),
        ] as $output) {
            $this->assertStringNotContainsStringIgnoringCase('violated', $output);
        }
    }

    #[Test]
    public function markdown_reports_violated_beside_uncovered(): void
    {
        $this->record('200', violated: true);
        $this->record('422', violated: false);

        $output = MarkdownCoverageRenderer::render([self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)]);

        $this->assertStringContainsString('1/4 (1 violated, 2 uncovered)', $output);
        $this->assertStringContainsString('| :exclamation: 200 | application/json | violated (1 hits) |', $output);
        $this->assertMatchesRegularExpression('/uncovered, 1 violated, /', $output);
    }

    #[Test]
    public function html_marks_violated_rows(): void
    {
        $this->record('200', violated: true);

        $output = HtmlCoverageRenderer::render([self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)]);

        $this->assertStringContainsString('<tr class="state-violated">', $output);
        $this->assertStringContainsString('.state-violated{', $output);
        $this->assertStringContainsString(' uncovered, 1 violated, ', $output);
    }

    #[Test]
    public function junit_fails_a_violated_row(): void
    {
        $this->record('200', violated: true);

        $output = JUnitCoverageRenderer::render([self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)]);

        $this->assertStringContainsString(
            '<failure type="ViolatedResponse" message="Response 200 application/json on GET /v1/pets: no observation passed validation and at least one failed (possibly for a Content-Type the spec does not declare)"/>',
            $output,
        );
    }

    #[Test]
    public function json_reports_the_state_and_the_counts(): void
    {
        $this->record('200', violated: true);

        $document = json_decode(JsonCoverageRenderer::render([self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)]), true);

        $this->assertSame(1, $document['aggregate']['response_violated']);
        $this->assertSame(1, $document['specs'][self::SPEC]['aggregates']['response_violated']);
        $endpoints = array_column($document['specs'][self::SPEC]['endpoints'], null, 'endpoint');
        $this->assertSame(1, $endpoints['GET /v1/pets']['violated_response_count']);
        $this->assertContains('violated', array_column($endpoints['GET /v1/pets']['responses'], 'response_state'));
    }

    private function record(string $status, bool $violated): void
    {
        $contentType = $status === '200' ? 'application/json' : 'Application/Problem+JSON';
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/v1/pets', $status, $contentType, schemaValidated: true, violated: $violated);
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function endpoint(array $result, string $endpointKey): array
    {
        foreach ($result['endpoints'] as $endpoint) {
            if ($endpoint['endpoint'] === $endpointKey) {
                return $endpoint;
            }
        }

        $this->fail("No endpoint {$endpointKey}");
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function row(array $result, string $endpointKey, string $statusKey): array
    {
        foreach ($this->endpoint($result, $endpointKey)['responses'] as $row) {
            if ($row['statusKey'] === $statusKey) {
                return $row;
            }
        }

        $this->fail("No row {$statusKey}");
    }
}
