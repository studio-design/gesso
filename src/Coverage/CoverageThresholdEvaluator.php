<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use Studio\Gesso\Internal\CoverageTotals;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;

use function array_column;
use function array_sum;
use function implode;
use function intdiv;
use function is_numeric;
use function sprintf;
use function str_repeat;
use function strlen;
use function substr;

/**
 * Pure evaluator that gates a CI run on coverage thresholds. Mirrors PHPUnit's
 * own `--coverage-threshold`: take the per-spec results from
 * {@see OpenApiCoverageTracker::computeCoverageOn()}, sum the raw covered/total
 * counts across configured specs (NOT an average of per-spec percentages —
 * that would weight uneven specs incorrectly), recompute a single percentage,
 * and compare against optional `min_endpoint_coverage` / `min_response_coverage`
 * percent values.
 *
 * Decoupled from I/O so {@see CoverageReportSubscriber} (in-process) and
 * {@see CoverageMergeCommand} (paratest post-step) can share gating logic
 * without duplicating it. The caller decides whether to print/exit; the
 * evaluator only reports.
 *
 * @internal Used by the PHPUnit extension and merge CLI. Configuration and
 *           diagnostics are the supported public surfaces.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 *
 * @phpstan-type ThresholdLine array{percent: float, threshold: float, ok: bool, evaluable: bool}
 * @phpstan-type ThresholdResult array{
 *     passed: bool,
 *     endpoint: ?ThresholdLine,
 *     response: ?ThresholdLine,
 *     constrainedResponse: ?ThresholdLine,
 *     sdkExercise: ?ThresholdLine,
 *     message: string,
 * }
 */
final class CoverageThresholdEvaluator
{
    /** Static-only utility — no instances. */
    private function __construct() {}

    /**
     * Parse a `min_*_coverage` percentage shared by the extension parameter
     * and the merge CLI flag. Returns the value, or the problem as text
     * (no severity, no suffix) for the caller to grade and report.
     */
    public static function parseThreshold(string $name, string $raw): float|string
    {
        if (!is_numeric($raw)) {
            return sprintf("%s='%s' is not a number", $name, $raw);
        }
        $value = (float) $raw;
        if ($value < 0.0 || $value > 100.0) {
            return sprintf('%s=%s is out of range (expected 0-100)', $name, (string) $value);
        }

        return $value;
    }

    /**
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     *
     * @return ThresholdResult
     */
    public static function evaluate(
        array $results,
        array $sdkResults,
        ?float $minEndpointPct,
        ?float $minResponsePct,
        ?float $minSdkExercisePct,
        ?float $minConstrainedResponsePct,
        bool $strict,
    ): array {
        $endpointCovered = 0;
        $endpointTotal = 0;
        $responseCovered = 0;
        $responseTotal = 0;
        $responseViolated = 0;
        foreach ($results as $result) {
            $endpointCovered += $result['endpointFullyCovered'];
            $endpointTotal += $result['endpointTotal'];
            $responseCovered += $result['responseCovered'];
            $responseTotal += $result['responseTotal'];
            $responseViolated += $result['responseViolated'];
        }

        $sdkExercised = 0;
        $sdkTotal = 0;
        foreach ($sdkResults as $result) {
            $sdkExercised += $result['responseExercised'];
            $sdkTotal += $result['responseTotal'];
        }

        $endpoint = $minEndpointPct === null
            ? null
            : self::buildLine($endpointCovered, $endpointTotal, $minEndpointPct);
        $response = $minResponsePct === null
            ? null
            : self::buildLine($responseCovered, $responseTotal, $minResponsePct);
        // Issue #856: the denominator is the validated rows, not every declared
        // row, so `100` demands zero unconstrained rows on its own instead of
        // overlapping with the `response` member.
        $constrainedResponse = $minConstrainedResponsePct === null
            ? null
            : self::buildLine(
                $responseCovered - (int) array_sum(array_column($results, 'responseUnconstrained')),
                $responseCovered,
                $minConstrainedResponsePct,
                truncate: true,
            );
        $sdkExercise = $minSdkExercisePct === null
            ? null
            : self::buildLine($sdkExercised, $sdkTotal, $minSdkExercisePct, emptyIsFailure: true);

        $passed = ($endpoint['ok'] ?? true) &&
            ($response['ok'] ?? true) &&
            ($constrainedResponse['ok'] ?? true) &&
            ($sdkExercise['ok'] ?? true);

        $message = '';
        if (!$passed) {
            $message = self::renderMessage($endpoint, $response, $constrainedResponse, $sdkExercise, $strict, $responseViolated);
        }

        return [
            'passed' => $passed,
            'endpoint' => $endpoint,
            'response' => $response,
            'constrainedResponse' => $constrainedResponse,
            'sdkExercise' => $sdkExercise,
            'message' => $message,
        ];
    }

    /**
     * Issue #691: the gate's state in one word for the console summary line.
     * HTTP thresholds over a run that recorded no HTTP coverage fail, as the
     * callers' GSO406 check does.
     *
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     *
     * @return 'failed'|'off'|'passed'
     */
    public static function status(
        array $results,
        array $sdkResults,
        ?float $minEndpointPct,
        ?float $minResponsePct,
        ?float $minSdkExercisePct,
        ?float $minConstrainedResponsePct,
    ): string {
        $http = $minEndpointPct !== null || $minResponsePct !== null || $minConstrainedResponsePct !== null;
        if (!$http && $minSdkExercisePct === null) {
            return 'off';
        }
        if ($http && $results === []) {
            return 'failed';
        }

        return self::evaluate($results, $sdkResults, $minEndpointPct, $minResponsePct, $minSdkExercisePct, $minConstrainedResponsePct, false)['passed']
            ? 'passed'
            : 'failed';
    }

    /**
     * @return ThresholdLine
     */
    private static function buildLine(
        int $covered,
        int $total,
        float $threshold,
        bool $emptyIsFailure = false,
        bool $truncate = false,
    ): array {
        // `total === 0` only happens for a spec with no declared paths /
        // responses — there's no contract API to fail against, so report it
        // as 100% so the gate doesn't punish well-formed empty specs.
        // The "no coverage was recorded" silent-pass case is *not* defended
        // here: callers (`CoverageReportSubscriber`, `CoverageMergeCommand`)
        // detect empty results explicitly and emit FATAL/WARNING before
        // reaching this method (issue #135 review C2).
        // `truncate` keeps 1999/2000 at 99.9% so a threshold of 100 still
        // fails on a single unconstrained row.
        $percent = match (true) {
            $total === 0 => 100.0,
            $truncate => intdiv($covered * 1000, $total) / 10.0,
            default => (float) CoverageTotals::percentage($covered, $total),
        };

        return [
            'percent' => $percent,
            'threshold' => $threshold,
            'ok' => (!$emptyIsFailure || $total > 0) && $percent >= $threshold,
            'evaluable' => !$emptyIsFailure || $total > 0,
        ];
    }

    /**
     * @param null|ThresholdLine $endpoint
     * @param null|ThresholdLine $response
     * @param null|ThresholdLine $constrainedResponse
     * @param null|ThresholdLine $sdkExercise
     */
    private static function renderMessage(
        ?array $endpoint,
        ?array $response,
        ?array $constrainedResponse,
        ?array $sdkExercise,
        bool $strict,
        int $responseViolated,
    ): string {
        $prefix = sprintf('[OpenAPI Coverage] %s: ', $strict ? 'FAIL' : 'WARN');
        $indent = str_repeat(' ', strlen($prefix));
        $lines = [];
        if ($endpoint !== null) {
            $lines[] = $prefix . self::renderLine('endpoint', $endpoint);
        }
        if ($response !== null) {
            $lead = $lines === [] ? $prefix : $indent;
            $line = self::renderLine('response', $response);
            if (!$response['ok'] && $responseViolated > 0) {
                $line = sprintf('%s; %d violated response(s) do not count.', substr($line, 0, -1), $responseViolated);
            }
            $lines[] = $lead . $line;
        }
        if ($constrainedResponse !== null) {
            $lead = $lines === [] ? $prefix : $indent;
            $lines[] = $lead . self::renderLine('constrained response', $constrainedResponse, 'GSO410');
        }
        if ($sdkExercise !== null) {
            $lead = $lines === [] ? $prefix : $indent;
            $lines[] = $lead . self::renderLine('SDK exercise', $sdkExercise);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param ThresholdLine $line
     */
    private static function renderLine(string $label, array $line, string $code = 'GSO402'): string
    {
        if (!$line['evaluable']) {
            return sprintf('%s coverage cannot be evaluated (no eligible response schemas).', $label);
        }

        // `(string)` on a float drops a trailing `.0` (`80.0 → "80"`), the
        // way MarkdownCoverageRenderer prints percentages.
        $actual = (string) $line['percent'];
        $threshold = (string) $line['threshold'];

        return $line['ok']
            ? sprintf('%s coverage %s%% (>= %s%%, ok).', $label, $actual, $threshold)
            : sprintf('%s %s coverage %s%% < threshold %s%%.', FailureCatalogue::tag($code), $label, $actual, $threshold);
    }
}
