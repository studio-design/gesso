<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use const STR_PAD_RIGHT;

use Studio\Gesso\Internal\CoverageTotals;
use Studio\Gesso\PHPUnit\ConsoleOutput;

use function array_column;
use function array_keys;
use function array_sum;
use function array_unique;
use function sprintf;
use function str_pad;
use function str_repeat;

/**
 * @internal Output is exposed through the PHPUnit extension and merge CLI.
 *           This renderer is not part of the public PHP API.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type EndpointSummary from OpenApiCoverageTracker
 * @phpstan-import-type ResponseRow from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 */
final class ConsoleCoverageRenderer
{
    /** @see CoverageTotals::marker() */
    private const MARKERS = [
        'allCovered' => '✓',
        'partial' => '◐',
        'skipped' => '⚠',
        'uncovered' => '✗',
        'requestOnly' => '·',
    ];

    /**
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     * @param 'failed'|'off'|'passed'|'skipped' $gate threshold gate status, read only by the summary mode
     */
    public static function render(
        array $results,
        ConsoleOutput $consoleOutput = ConsoleOutput::DEFAULT,
        array $sdkResults = [],
        string $gate = 'off',
    ): string {
        if ($results === [] && $sdkResults === []) {
            return '';
        }

        if ($consoleOutput === ConsoleOutput::SUMMARY) {
            return self::renderSummary($results, $sdkResults, $gate) . "\n";
        }

        $output = "\n\n";
        $output .= "OpenAPI Contract Test Coverage\n";
        $output .= str_repeat('=', 50) . "\n";

        $specNames = array_unique([...array_keys($results), ...array_keys($sdkResults)]);
        foreach ($specNames as $spec) {
            $result = $results[$spec] ?? null;
            $sdkResult = $sdkResults[$spec] ?? null;
            if ($consoleOutput === ConsoleOutput::ACTIVE_ONLY && !self::specHasActivity($result, $sdkResult)) {
                if ($result === null) {
                    $output .= sprintf("\n[%s] no SDK exercise activity (%d responses in spec)\n", $spec, $sdkResult['responseTotal'] ?? 0);

                    continue;
                }
                $output .= sprintf(
                    "\n[%s] no test activity (%d endpoints, %d responses in spec)\n",
                    $spec,
                    $result['endpointTotal'],
                    $result['responseTotal'],
                );

                continue;
            }

            if ($result !== null) {
                $endpointPct = CoverageTotals::percentage($result['endpointFullyCovered'], $result['endpointTotal']);
                $responsePct = CoverageTotals::percentage($result['responseCovered'], $result['responseTotal']);

                $output .= sprintf(
                    "\n[%s] endpoints: %d/%d fully covered (%s%%), %d partial, %d uncovered\n",
                    $spec,
                    $result['endpointFullyCovered'],
                    $result['endpointTotal'],
                    $endpointPct,
                    $result['endpointPartial'],
                    $result['endpointUncovered'],
                );
                $output .= sprintf(
                    "        responses: %d/%d covered (%s%%), %d skipped, %d uncovered\n",
                    $result['responseCovered'],
                    $result['responseTotal'],
                    $responsePct,
                    $result['responseSkipped'],
                    $result['responseUncovered'],
                );
            }

            if ($sdkResult !== null) {
                $prefix = $result === null ? sprintf("\n[%s] ", $spec) : '        ';
                $output .= $prefix . sprintf(
                    'SDK responses: %d/%d exercised (%s%%), %d unexercised' . "\n",
                    $sdkResult['responseExercised'],
                    $sdkResult['responseTotal'],
                    CoverageTotals::percentage($sdkResult['responseExercised'], $sdkResult['responseTotal']),
                    $sdkResult['responseUnexercised'],
                );
            }
            $output .= str_repeat('-', 50) . "\n";
            $output .= "Legend: ✓=validated  ⚠=skipped  ✗=uncovered  ◐=partial  ·=request-only  *=any/no content-type\n";

            if ($result !== null) {
                $output .= self::renderEndpoints($result['endpoints'], $consoleOutput);
            }
            if ($sdkResult !== null && ($consoleOutput === ConsoleOutput::ALL || $consoleOutput === ConsoleOutput::UNCOVERED_ONLY)) {
                $output .= self::renderSdkResponses($sdkResult, $consoleOutput);
            }
        }

        $output .= "\n";

        return $output;
    }

    /**
     * A spec is "active" when at least one validated/skipped response was
     * recorded, or any endpoint resolved to the `RequestOnly` bucket — see
     * {@see OpenApiCoverageTracker::deriveEndpointState()}
     * for the full definition (request hook fired, or only unexpected
     * observations recorded). Used by ACTIVE_ONLY mode to collapse specs
     * that no test in this run touched.
     *
     * Counts only declared-endpoint activity. Recordings whose endpoint key
     * is absent from the live spec (e.g. an orphan in a paratest sidecar
     * after a mid-run spec edit) are dropped by `computeCoverage` and so do
     * not flip a spec to active here either.
     *
     * @param null|CoverageResult $result
     * @param null|SdkExerciseCoverageResult $sdkResult
     */
    private static function specHasActivity(?array $result, ?array $sdkResult): bool
    {
        return ($result !== null && (
            $result['responseCovered'] > 0 ||
            $result['responseSkipped'] > 0 ||
            $result['endpointRequestOnly'] > 0
        )) || ($sdkResult !== null && (
            $sdkResult['responseExercised'] > 0 ||
            $sdkResult['unexpectedObservations'] !== []
        ));
    }

    /**
     * Issue #691: the whole report on one line, for coding agents. Totals are
     * summed across specs, the way the threshold gate sums them. No HTTP
     * results means no HTTP observation, not zero declared responses.
     *
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     */
    private static function renderSummary(array $results, array $sdkResults, string $gate): string
    {
        $t = CoverageTotals::sum($results);
        $line = $results === [] ? 'Gesso coverage: HTTP not recorded' : sprintf(
            'Gesso coverage: endpoints %d/%d (%s%%, %d uncovered), responses %d/%d (%s%%, %d uncovered, %d skipped)',
            $t['endpointFullyCovered'],
            $t['endpointTotal'],
            CoverageTotals::percentage($t['endpointFullyCovered'], $t['endpointTotal']),
            $t['endpointUncovered'],
            $t['responseCovered'],
            $t['responseTotal'],
            CoverageTotals::percentage($t['responseCovered'], $t['responseTotal']),
            $t['responseUncovered'],
            $t['responseSkipped'],
        );
        if ($sdkResults !== []) {
            $exercised = array_sum(array_column($sdkResults, 'responseExercised'));
            $total = array_sum(array_column($sdkResults, 'responseTotal'));
            $line .= sprintf(', SDK %d/%d (%s%%)', $exercised, $total, CoverageTotals::percentage($exercised, $total));
        }

        return $line . ', gate ' . $gate;
    }

    /** @param SdkExerciseCoverageResult $result */
    private static function renderSdkResponses(array $result, ConsoleOutput $mode): string
    {
        $output = '';
        foreach ($result['responses'] as $row) {
            if ($mode === ConsoleOutput::UNCOVERED_ONLY && $row['exercised']) {
                continue;
            }
            $output .= sprintf(
                "  %s %s  %s  %s  %s\n",
                $row['exercised'] ? self::MARKERS['allCovered'] : self::MARKERS['uncovered'],
                $row['endpoint'],
                $row['statusKey'],
                $row['contentTypeKey'],
                $row['exercised'] ? sprintf('[%d]', $row['hits']) : 'unexercised',
            );
        }
        foreach ($result['unexpectedObservations'] as $row) {
            $output .= sprintf(
                "  ! %s  %s  %s  unexpected [%d]\n",
                $row['endpoint'],
                $row['statusKey'],
                $row['contentTypeKey'],
                $row['hits'],
            );
        }

        return $output;
    }

    /**
     * @param list<EndpointSummary> $endpoints
     */
    private static function renderEndpoints(array $endpoints, ConsoleOutput $mode): string
    {
        if ($endpoints === []) {
            return '';
        }

        $output = '';
        foreach ($endpoints as $endpoint) {
            // DEFAULT mode renders one line per endpoint with no sub-rows.
            // ALL renders sub-rows for every endpoint. UNCOVERED_ONLY only
            // shows sub-rows when the endpoint isn't all-covered, so a
            // green run stays compact. ACTIVE_ONLY only reaches this branch
            // for active specs, and renders the same one-line-per-endpoint
            // shape as DEFAULT (inactive specs are collapsed upstream).
            $showSubRows = match ($mode) {
                ConsoleOutput::DEFAULT, ConsoleOutput::ACTIVE_ONLY, ConsoleOutput::SUMMARY => false,
                ConsoleOutput::ALL => true,
                ConsoleOutput::UNCOVERED_ONLY => $endpoint['state'] !== EndpointCoverageState::AllCovered,
            };

            $output .= sprintf(
                "  %s %s%s\n",
                CoverageTotals::marker($endpoint['state'], self::MARKERS),
                $endpoint['endpoint'],
                self::endpointSummaryTail($endpoint),
            );

            if (!$showSubRows) {
                continue;
            }

            foreach ($endpoint['responses'] as $row) {
                if ($mode === ConsoleOutput::UNCOVERED_ONLY && $row['state'] === ResponseCoverageState::Validated) {
                    continue;
                }
                $output .= sprintf(
                    "      %s %s  %s%s\n",
                    CoverageTotals::marker($row['state'], self::MARKERS),
                    str_pad($row['statusKey'], 5, ' ', STR_PAD_RIGHT),
                    str_pad($row['contentTypeKey'], 32, ' ', STR_PAD_RIGHT),
                    self::responseTail($row),
                );
            }

            foreach ($endpoint['unexpectedObservations'] as $obs) {
                $output .= sprintf(
                    "      ! %s  %s  unexpected (not in spec)\n",
                    str_pad($obs['statusKey'], 5, ' ', STR_PAD_RIGHT),
                    str_pad($obs['contentTypeKey'], 32, ' ', STR_PAD_RIGHT),
                );
            }
        }

        return $output;
    }

    /**
     * @param EndpointSummary $endpoint
     */
    private static function endpointSummaryTail(array $endpoint): string
    {
        if ($endpoint['totalResponseCount'] === 0) {
            return $endpoint['requestReached'] ? '  (request only)' : '';
        }

        $tail = sprintf('  (%d/%d responses', $endpoint['coveredResponseCount'], $endpoint['totalResponseCount']);
        if ($endpoint['skippedResponseCount'] > 0) {
            $tail .= sprintf(', %d skipped', $endpoint['skippedResponseCount']);
        }

        return $tail . ')';
    }

    /**
     * @param ResponseRow $row
     */
    private static function responseTail(array $row): string
    {
        return match ($row['state']) {
            ResponseCoverageState::Validated => sprintf('[%d]', $row['hits']),
            ResponseCoverageState::Skipped => $row['skipReason'] !== null
                ? sprintf('skipped: %s', $row['skipReason'])
                : 'skipped',
            ResponseCoverageState::Uncovered => 'uncovered',
        };
    }
}
