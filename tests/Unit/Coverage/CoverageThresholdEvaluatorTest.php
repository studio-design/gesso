<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\CoverageThresholdEvaluator;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageReportBuilder;

use function explode;
use function str_repeat;
use function substr;
use function trim;

/**
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 */
class CoverageThresholdEvaluatorTest extends TestCase
{
    #[Test]
    public function status_names_the_gate_outcome_for_the_summary_line(): void
    {
        $results = ['front' => self::counts(endpointFullyCovered: 8, endpointTotal: 10, responseCovered: 7, responseTotal: 10)];

        $this->assertSame('off', CoverageThresholdEvaluator::status($results, [], null, null, null, null));
        $this->assertSame('passed', CoverageThresholdEvaluator::status($results, [], 80.0, 70.0, null, null));
        $this->assertSame('failed', CoverageThresholdEvaluator::status($results, [], 80.1, null, null, null));
        $this->assertSame('failed', CoverageThresholdEvaluator::status([], ['front' => self::sdkCounts(1, 1)], null, 0.0, null, null));
        $this->assertSame('passed', CoverageThresholdEvaluator::status([], ['front' => self::sdkCounts(1, 1)], null, null, 100.0, null));
    }

    #[Test]
    public function passes_when_both_thresholds_met(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 8, endpointTotal: 10, responseCovered: 7, responseTotal: 10),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: 70.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertTrue($result['passed']);
        $this->assertSame('', $result['message']);
        $this->assertNotNull($result['endpoint']);
        $this->assertSame(80.0, $result['endpoint']['percent']);
        $this->assertSame(80.0, $result['endpoint']['threshold']);
        $this->assertTrue($result['endpoint']['ok']);
        $this->assertNotNull($result['response']);
        $this->assertSame(70.0, $result['response']['percent']);
        $this->assertTrue($result['response']['ok']);
    }

    #[Test]
    public function one_uncovered_response_in_two_thousand_fails_a_threshold_of_100(): void
    {
        $evaluate = static fn(int $covered): array => CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: $covered, endpointTotal: 2000, responseCovered: $covered, responseTotal: 2000),
            ],
            sdkResults: [],
            minEndpointPct: 100.0,
            minResponsePct: 100.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertTrue($evaluate(2000)['passed']);
        $result = $evaluate(1999);
        $this->assertFalse($result['passed']);
        $this->assertSame([99.9, 99.9], [$result['endpoint']['percent'] ?? null, $result['response']['percent'] ?? null]);
    }

    #[Test]
    public function fails_when_endpoint_threshold_unmet_and_strict(): void
    {
        // endpointFullyCovered/endpointTotal = 67/99 → 67.7%
        // responseCovered/responseTotal = 80/100 → 80% (>= 70%)
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 67, endpointTotal: 99, responseCovered: 80, responseTotal: 100),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: 70.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertFalse($result['passed']);
        $this->assertStringContainsString('[OpenAPI Coverage] FAIL:', $result['message']);
        $this->assertStringContainsString('endpoint coverage 67.7% < threshold 80%', $result['message']);
        $this->assertStringContainsString('response coverage 80% (>= 70%, ok)', $result['message']);
        $this->assertNotNull($result['endpoint']);
        $this->assertFalse($result['endpoint']['ok']);
        $this->assertNotNull($result['response']);
        $this->assertTrue($result['response']['ok']);
    }

    #[Test]
    public function fails_when_response_threshold_unmet(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 9, endpointTotal: 10, responseCovered: 5, responseTotal: 10),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: 70.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertFalse($result['passed']);
        $this->assertStringContainsString('endpoint coverage 90% (>= 80%, ok)', $result['message']);
        $this->assertStringContainsString('response coverage 50% < threshold 70%', $result['message']);
    }

    #[Test]
    public function fails_when_both_thresholds_unmet(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 5, endpointTotal: 10, responseCovered: 5, responseTotal: 10),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: 70.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertFalse($result['passed']);
        $this->assertStringContainsString('endpoint coverage 50% < threshold 80%', $result['message']);
        $this->assertStringContainsString('response coverage 50% < threshold 70%', $result['message']);
    }

    #[Test]
    public function uses_warn_prefix_when_not_strict(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 5, endpointTotal: 10, responseCovered: 5, responseTotal: 10),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: null,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: false,
        );

        $this->assertFalse($result['passed']);
        $this->assertStringContainsString('[OpenAPI Coverage] WARN:', $result['message']);
        $this->assertStringNotContainsString('FAIL:', $result['message']);
    }

    #[Test]
    public function omits_unset_threshold_from_message(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 5, endpointTotal: 10, responseCovered: 5, responseTotal: 10),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: null, // not configured
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertFalse($result['passed']);
        $this->assertStringContainsString('endpoint coverage 50% < threshold 80%', $result['message']);
        $this->assertStringNotContainsString('response coverage', $result['message']);
        $this->assertNotNull($result['endpoint']);
        $this->assertNull($result['response']);
    }

    #[Test]
    public function returns_passed_with_empty_message_when_no_thresholds_configured(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 0, endpointTotal: 100, responseCovered: 0, responseTotal: 100),
            ],
            sdkResults: [],
            minEndpointPct: null,
            minResponsePct: null,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertTrue($result['passed']);
        $this->assertSame('', $result['message']);
        $this->assertNull($result['endpoint']);
        $this->assertNull($result['response']);
    }

    #[Test]
    public function treats_zero_total_as_passing(): void
    {
        // endpointTotal = 0 → vacuously meets any threshold (no endpoints to fail).
        // The "no coverage recorded" edge case is handled upstream by hasAnyCoverageOn().
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 0, endpointTotal: 0, responseCovered: 0, responseTotal: 0),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: 70.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertTrue($result['passed']);
        $this->assertSame('', $result['message']);
    }

    #[Test]
    public function aggregates_counts_across_specs(): void
    {
        // front: 10/20 endpoints, 30/40 responses
        // admin: 5/30 endpoints, 10/60 responses
        // total: endpoint 15/50 = 30%, response 40/100 = 40%
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 10, endpointTotal: 20, responseCovered: 30, responseTotal: 40),
                'admin' => self::counts(endpointFullyCovered: 5, endpointTotal: 30, responseCovered: 10, responseTotal: 60),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: 50.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertFalse($result['passed']);
        $this->assertNotNull($result['endpoint']);
        $this->assertSame(30.0, $result['endpoint']['percent']);
        $this->assertNotNull($result['response']);
        $this->assertSame(40.0, $result['response']['percent']);
        $this->assertStringContainsString('endpoint coverage 30% < threshold 80%', $result['message']);
        $this->assertStringContainsString('response coverage 40% < threshold 50%', $result['message']);
    }

    #[Test]
    public function passes_when_actual_equals_threshold(): void
    {
        // 8/10 = 80% == threshold 80% → ok (>= is the pass condition).
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 8, endpointTotal: 10, responseCovered: 8, responseTotal: 10),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: 80.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertTrue($result['passed']);
    }

    #[Test]
    public function aligns_second_message_line_to_label_indent(): void
    {
        // Issue's example shows the second metric line indented to the column
        // where the first line's metric starts. Pin so future renaming of the
        // prefix keeps the visual alignment.
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 5, endpointTotal: 10, responseCovered: 7, responseTotal: 10),
            ],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: 60.0,
            minSdkExercisePct: null,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $lines = explode("\n", trim($result['message']));
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('[OpenAPI Coverage] FAIL: [GSO402] endpoint coverage', $lines[0]);
        // Second line must start with whitespace whose length equals
        // "[OpenAPI Coverage] FAIL: " (25 chars), so "response" lands in the
        // same column as "endpoint".
        $this->assertSame(str_repeat(' ', 25), substr($lines[1], 0, 25));
        $this->assertStringStartsWith('response coverage', substr($lines[1], 25));
    }

    #[Test]
    public function evaluates_an_sdk_only_threshold_across_specs(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [],
            sdkResults: [
                'front' => self::sdkCounts(exercised: 3, total: 4),
                'admin' => self::sdkCounts(exercised: 1, total: 1),
            ],
            minEndpointPct: null,
            minResponsePct: null,
            minSdkExercisePct: 80.0,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertTrue($result['passed']);
        $this->assertNull($result['endpoint']);
        $this->assertNull($result['response']);
        $this->assertNotNull($result['sdkExercise']);
        $this->assertSame(80.0, $result['sdkExercise']['percent']);
        $this->assertTrue($result['sdkExercise']['ok']);
    }

    #[Test]
    public function reports_sdk_miss_alongside_passing_http_metrics(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'front' => self::counts(endpointFullyCovered: 10, endpointTotal: 10, responseCovered: 9, responseTotal: 10),
            ],
            sdkResults: ['front' => self::sdkCounts(exercised: 1, total: 2)],
            minEndpointPct: 100.0,
            minResponsePct: 90.0,
            minSdkExercisePct: 100.0,
            minConstrainedResponsePct: null,
            strict: false,
        );

        $this->assertFalse($result['passed']);
        $this->assertStringContainsString('endpoint coverage 100% (>= 100%, ok)', $result['message']);
        $this->assertStringContainsString('response coverage 90% (>= 90%, ok)', $result['message']);
        $this->assertStringContainsString('SDK exercise coverage 50% < threshold 100%', $result['message']);
        $this->assertStringContainsString('[OpenAPI Coverage] WARN:', $result['message']);
    }

    #[Test]
    public function sdk_zero_percent_meets_a_zero_threshold(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [],
            sdkResults: ['front' => self::sdkCounts(exercised: 0, total: 2)],
            minEndpointPct: null,
            minResponsePct: null,
            minSdkExercisePct: 0.0,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertTrue($result['passed']);
    }

    #[Test]
    public function empty_sdk_denominator_is_an_unevaluable_miss(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [],
            sdkResults: ['front' => self::sdkCounts(exercised: 0, total: 0)],
            minEndpointPct: null,
            minResponsePct: null,
            minSdkExercisePct: 0.0,
            minConstrainedResponsePct: null,
            strict: true,
        );

        $this->assertFalse($result['passed']);
        $this->assertNotNull($result['sdkExercise']);
        $this->assertFalse($result['sdkExercise']['ok']);
        $this->assertStringContainsString('SDK exercise coverage cannot be evaluated (no eligible response schemas)', $result['message']);
    }

    #[Test]
    public function constrained_response_gate_fails_on_an_unconstrained_validated_row(): void
    {
        $result = self::constrained(covered: 6, unconstrained: 1, threshold: 100.0);

        $this->assertFalse($result['passed']);
        $this->assertSame(
            "[OpenAPI Coverage] FAIL: [GSO410] constrained response coverage 83.3% < threshold 100%.\n",
            $result['message'],
        );
    }

    #[Test]
    public function constrained_response_gate_truncates_so_one_row_in_two_thousand_still_fails_100(): void
    {
        $result = self::constrained(covered: 2000, unconstrained: 1, threshold: 100.0);

        $this->assertFalse($result['passed']);
        $this->assertNotNull($result['constrainedResponse']);
        $this->assertSame(99.9, $result['constrainedResponse']['percent']);
        $this->assertStringContainsString('constrained response coverage 99.9% < threshold 100%.', $result['message']);
    }

    #[Test]
    public function constrained_response_gate_passes_without_validated_rows(): void
    {
        $this->assertTrue(self::constrained(covered: 0, unconstrained: 0, threshold: 100.0)['passed']);
    }

    #[Test]
    public function constrained_response_gate_reports_ok_next_to_a_failing_member(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: ['front' => self::counts(endpointFullyCovered: 1, endpointTotal: 10, responseCovered: 6, responseTotal: 10)],
            sdkResults: [],
            minEndpointPct: 80.0,
            minResponsePct: null,
            minSdkExercisePct: null,
            minConstrainedResponsePct: 100.0,
            strict: false,
        );

        $this->assertFalse($result['passed']);
        $this->assertStringStartsWith('[OpenAPI Coverage] WARN: ', $result['message']);
        $this->assertStringContainsString('constrained response coverage 100% (>= 100%, ok).', $result['message']);
    }

    #[Test]
    public function constrained_response_gate_passes_at_or_above_a_lower_threshold(): void
    {
        $this->assertTrue(self::constrained(covered: 6, unconstrained: 1, threshold: 80.0)['passed']);
    }

    #[Test]
    public function constrained_response_gate_sums_counts_across_specs(): void
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: [
                'a' => self::counts(endpointFullyCovered: 0, endpointTotal: 1, responseCovered: 1, responseTotal: 1, responseUnconstrained: 1),
                'b' => self::counts(endpointFullyCovered: 0, endpointTotal: 1, responseCovered: 3, responseTotal: 3),
            ],
            sdkResults: [],
            minEndpointPct: null,
            minResponsePct: null,
            minSdkExercisePct: null,
            minConstrainedResponsePct: 100.0,
            strict: true,
        );

        $this->assertNotNull($result['constrainedResponse']);
        $this->assertSame(75.0, $result['constrainedResponse']['percent']);
    }

    #[Test]
    public function status_fails_a_constrained_response_gate_without_http_coverage(): void
    {
        $this->assertSame('failed', CoverageThresholdEvaluator::status([], [], null, null, null, 100.0));
    }

    /**
     * @return array{passed: bool, constrainedResponse: ?array{percent: float, threshold: float, ok: bool, evaluable: bool}, message: string}
     */
    private static function constrained(int $covered, int $unconstrained, float $threshold): array
    {
        $result = CoverageThresholdEvaluator::evaluate(
            results: ['front' => self::counts(endpointFullyCovered: 0, endpointTotal: 1, responseCovered: $covered, responseTotal: $covered + 1, responseUnconstrained: $unconstrained)],
            sdkResults: [],
            minEndpointPct: null,
            minResponsePct: null,
            minSdkExercisePct: null,
            minConstrainedResponsePct: $threshold,
            strict: true,
        );

        return ['passed' => $result['passed'], 'constrainedResponse' => $result['constrainedResponse'], 'message' => $result['message']];
    }

    /**
     * Build a minimal CoverageResult-shaped array carrying only the counts the
     * evaluator reads. The other fields are not relevant to threshold gating;
     * defaults match the empty/zero shape so a typo can't accidentally inflate
     * a metric.
     *
     * @return CoverageResult
     */
    private static function counts(
        int $endpointFullyCovered,
        int $endpointTotal,
        int $responseCovered,
        int $responseTotal,
        int $responseUnconstrained = 0,
    ): array {
        return [
            'endpoints' => [],
            'endpointTotal' => $endpointTotal,
            'endpointFullyCovered' => $endpointFullyCovered,
            'endpointPartial' => 0,
            'endpointUncovered' => 0,
            'endpointRequestOnly' => 0,
            'responseTotal' => $responseTotal,
            'responseCovered' => $responseCovered,
            'responseSkipped' => 0,
            'responseViolated' => 0,
            'responseUncovered' => 0,
            'responseUnconstrained' => $responseUnconstrained,
            'unmatchedAttributeSkips' => [],
            'attributeSkippedRequests' => 0,
        ];
    }

    /** @return SdkExerciseCoverageResult */
    private static function sdkCounts(int $exercised, int $total): array
    {
        return [
            'responses' => [],
            'responseTotal' => $total,
            'responseExercised' => $exercised,
            'responseUnexercised' => $total - $exercised,
            'unexpectedObservations' => [],
        ];
    }
}
