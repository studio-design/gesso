<?php

declare(strict_types=1);

namespace Studio\Gesso\Baseline;

use Studio\Gesso\Coverage\CoverageThresholdEvaluator;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\Internal\FailureCatalogue;

use function array_filter;
use function array_values;
use function count;
use function implode;
use function sprintf;

/**
 * Pure evaluator for the coverage baseline gate (issue #481).
 *
 * Where {@see CoverageThresholdEvaluator} compares a rounded percentage
 * against a hand-maintained float, this compares two **sets** of responses:
 * the ones the run did not cover, and the ones the committed baseline says
 * are known-uncovered. That makes the gate independent of the denominator —
 * documenting a new response cannot fail an unrelated PR by moving a
 * percentage — and lets a failure name the offending rows instead of
 * reporting a number.
 *
 * A response counts as covered only when it is
 * {@see ResponseCoverageState::Validated}; `Violated` and `Skipped` rows are
 * baselined like uncovered ones, matching the numerator the percentage gate uses, so
 * switching to the baseline never silently weakens the gate.
 *
 * Decoupled from I/O so the PHPUnit subscriber (in-process) and the merge
 * CLI (paratest post-step) share one implementation.
 *
 * @internal Used by the PHPUnit extension and merge CLI. The
 *           `coverage_baseline_file` configuration and the committed file
 *           format are the supported surfaces.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 *
 * @phpstan-type CoverageBaselineVerdict array{
 *     regressions: list<CoverageBaselineEntry>,
 *     stale: list<CoverageBaselineEntry>,
 *     uncovered: int,
 * }
 */
final class CoverageBaselineEvaluator
{
    /** Static-only utility — no instances. */
    private function __construct() {}

    /**
     * Every response the run did not validate, as a baseline.
     *
     * @param array<string, CoverageResult> $results
     */
    public static function collect(array $results): CoverageBaseline
    {
        $baseline = new CoverageBaseline();

        foreach ($results as $specName => $result) {
            foreach ($result['endpoints'] as $endpoint) {
                foreach ($endpoint['responses'] as $response) {
                    if ($response['state'] === ResponseCoverageState::Validated) {
                        continue;
                    }

                    $baseline->add(CoverageBaselineEntry::create(
                        // PHP stores a numeric spec name such as "0" as an int key.
                        (string) $specName,
                        $endpoint['method'],
                        $endpoint['path'],
                        $response['statusKey'],
                        $response['contentTypeKey'],
                    ));
                }
            }
        }

        return $baseline;
    }

    /**
     * Compare the run against the committed baseline.
     *
     * `regressions` are uncovered responses the baseline does not list — the
     * gate failure. `stale` are baseline entries that are covered now (or no
     * longer declared at all): the ratchet-down signal, removable from the
     * file. An entry of an operation that cannot be validated (issue #1210) is
     * neither: whether it is covered shows once the reference is fixed.
     *
     * @param array<string, CoverageResult> $results
     *
     * @return CoverageBaselineVerdict
     */
    public static function evaluate(CoverageBaseline $baseline, array $results): array
    {
        $current = self::collect($results);
        $unreadable = [];
        foreach ($results as $specName => $result) {
            foreach ($result['endpoints'] as $endpoint) {
                if (isset($endpoint['specError'])) {
                    $unreadable[$specName][$endpoint['method']][$endpoint['path']] = true;
                }
            }
        }

        return [
            'regressions' => array_values(array_filter(
                $current->sorted(),
                static fn(CoverageBaselineEntry $entry): bool => !$baseline->contains($entry),
            )),
            'stale' => array_values(array_filter(
                $baseline->sorted(),
                static fn(CoverageBaselineEntry $entry): bool => !$current->contains($entry) &&
                    !isset($unreadable[$entry->spec][$entry->method][$entry->path]),
            )),
            'uncovered' => $current->count(),
        ];
    }

    /**
     * The summary line and, below it, the regressions or the stale entries.
     * Regressions fail the gate by themselves, so stale entries are listed
     * only when there are none.
     *
     * @param array<string, CoverageResult> $results
     * @param string $generateHint command that regenerates the baseline from the calling shell
     *
     * @return array{message: string, failed: bool}
     */
    public static function renderVerdict(
        CoverageBaseline $baseline,
        array $results,
        BaselineStaleMode $staleMode,
        string $generateHint,
    ): array {
        $verdict = self::evaluate($baseline, $results);
        $message = sprintf(
            "[Gesso] coverage baseline: %d entries, %d uncovered response(s) in this run, %d covered now.\n",
            $baseline->count(),
            $verdict['uncovered'],
            count($verdict['stale']),
        );

        if ($verdict['regressions'] !== []) {
            return [
                'message' => $message . self::renderRegressionMessage($verdict['regressions'], $generateHint),
                'failed' => true,
            ];
        }

        if ($verdict['stale'] === [] || $staleMode === BaselineStaleMode::Off) {
            return ['message' => $message, 'failed' => false];
        }

        $isFatal = $staleMode === BaselineStaleMode::Fail;

        return [
            'message' => $message . self::renderStaleMessage($verdict['stale'], $isFatal),
            'failed' => $isFatal,
        ];
    }

    /**
     * @param list<CoverageBaselineEntry> $regressions
     */
    public static function renderRegressionMessage(array $regressions, string $generateHint): string
    {
        return sprintf(
            "[Gesso] FATAL: %s %d response(s) are not covered and are not listed in the coverage baseline:\n%s\n  Action: cover them with a test, or accept them by regenerating the baseline with `%s`.\n",
            FailureCatalogue::tag('GSO403'),
            count($regressions),
            self::renderListing($regressions),
            $generateHint,
        );
    }

    /**
     * @param list<CoverageBaselineEntry> $stale
     */
    public static function renderStaleMessage(array $stale, bool $isFatal): string
    {
        return sprintf(
            "[Gesso] %s: %s %d coverage baseline entry(ies) are covered now and can be removed from the baseline file:\n%s\n",
            $isFatal ? 'FATAL' : 'NOTE',
            FailureCatalogue::tag('GSO404'),
            count($stale),
            self::renderListing($stale),
        );
    }

    /**
     * @param list<CoverageBaselineEntry> $entries
     */
    private static function renderListing(array $entries): string
    {
        $lines = [];
        foreach ($entries as $entry) {
            $lines[] = '  - ' . $entry->describe();
        }

        return implode("\n", $lines);
    }
}
