<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use const STR_PAD_RIGHT;

use Studio\Gesso\Internal\AgentEnvironment;
use Studio\Gesso\Internal\CoverageTotals;
use Studio\Gesso\PHPUnit\ConsoleOutput;

use function array_column;
use function array_keys;
use function array_map;
use function array_slice;
use function array_sum;
use function array_unique;
use function count;
use function implode;
use function ord;
use function preg_replace;
use function preg_replace_callback;
use function sprintf;
use function str_pad;
use function str_repeat;
use function str_replace;
use function str_split;

/**
 * @internal Output is exposed through the PHPUnit extension and merge CLI.
 *           This renderer is not part of the public PHP API.
 *
 * @phpstan-import-type AttributeSkipRow from OpenApiCoverageTracker
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type EndpointSummary from OpenApiCoverageTracker
 * @phpstan-import-type ResponseRow from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 * @phpstan-import-type SchemaBranchReport from SchemaBranchTracker
 */
final class ConsoleCoverageRenderer
{
    /** Rows the schema-branch block prints before pointing at the JSON report. */
    private const SCHEMA_BRANCH_ROWS = 20;

    /** Unseen outcomes one schema-branch row names before `(+N more)`. */
    private const SCHEMA_BRANCH_TOKENS = 5;

    /** @see CoverageTotals::marker() */
    private const MARKERS = [
        'allCovered' => '✓',
        'partial' => '◐',
        'violated' => '!',
        'skipped' => '⚠',
        'uncovered' => '✗',
        'requestOnly' => '·',
    ];

    /**
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     * @param 'failed'|'off'|'passed'|'skipped' $gate threshold gate status, read only by the summary mode
     * @param int $baselineHits distinct violation baseline entries hit (demoted, on a generation run), read only by the summary mode under a coding agent
     */
    public static function render(
        array $results,
        ConsoleOutput $consoleOutput = ConsoleOutput::DEFAULT,
        array $sdkResults = [],
        string $gate = 'off',
        int $baselineHits = 0,
    ): string {
        if ($results === [] && $sdkResults === []) {
            return '';
        }

        if ($consoleOutput === ConsoleOutput::SUMMARY) {
            return self::renderSummary($results, $sdkResults, $gate, $baselineHits) . "\n";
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
                    "\n[%s] endpoints: %d/%d fully covered (%s%%), %d partial, %d uncovered%s\n",
                    $spec,
                    $result['endpointFullyCovered'],
                    $result['endpointTotal'],
                    $endpointPct,
                    $result['endpointPartial'],
                    $result['endpointUncovered'],
                    CoverageTotals::unreadableSuffix([$result]),
                );
                $output .= sprintf(
                    "        responses: %d/%d covered (%s%%), %d skipped, %d uncovered%s%s\n",
                    $result['responseCovered'],
                    $result['responseTotal'],
                    $responsePct,
                    $result['responseSkipped'],
                    $result['responseUncovered'],
                    self::violatedSuffix($result['responseViolated']),
                    self::unconstrainedSuffix($result['responseUnconstrained']),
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
            $output .= 'Legend: ✓=validated  ⚠=skipped  ✗=uncovered  ◐=partial  ·=request-only  *=any/no content-type'
                . (($result['responseViolated'] ?? 0) > 0 ? '  !=violated' : '') . "\n";

            if ($result !== null) {
                $output .= self::renderEndpoints($result['endpoints'], $consoleOutput);
                if ($result['attributeSkippedRequests'] > 0) {
                    $output .= self::attributeSkipBlock(CoverageTotals::attributeSkipRows($result));
                }
                if (isset($result['schemaBranches'])) {
                    $output .= self::schemaBranchBlock($result['schemaBranches']);
                }
            }
            if ($sdkResult !== null && ($consoleOutput === ConsoleOutput::ALL || $consoleOutput === ConsoleOutput::UNCOVERED_ONLY)) {
                $output .= self::renderSdkResponses($sdkResult, $consoleOutput);
            }
        }

        $output .= "\n";

        return $output;
    }

    /**
     * Issue #741: the skip listing for a run in which no validation ran, so
     * no coverage result carries the skips. Rows come straight from the
     * tracker; `''` when there are none.
     *
     * @param array<string, list<AttributeSkipRow>> $rowsBySpec
     */
    public static function renderSkipOnlyNote(array $rowsBySpec): string
    {
        $total = 0;
        $blocks = '';
        foreach ($rowsBySpec as $spec => $rows) {
            if ($rows === []) {
                continue;
            }
            $total += array_sum(array_column($rows, 'requests'));
            $blocks .= sprintf('[%s] ', $spec) . self::attributeSkipBlock($rows);
        }
        if ($total === 0) {
            return '';
        }

        return sprintf("[Gesso] NOTE: no contract validation ran, but %d request(s) were skipped by #[SkipOpenApi]:\n", $total) . $blocks;
    }

    /**
     * Issue #742: the locations with an outcome no validated response showed,
     * grouped by response, then how many reached locations were not judged
     * (issue #857) and how many were not evaluated in full (issue #867).
     * Rows arrive sorted; the cap applies after sorting.
     *
     * @param SchemaBranchReport $report
     */
    private static function schemaBranchBlock(array $report): string
    {
        $observed = $report['locationsObserved'];
        $unproven = $report['locationsUnproven'];
        $unjudged = $unproven === 0
            ? ''
            : sprintf("  %d reached location(s) not judged: no response or counterfactual showed their other outcome\n", $unproven);
        if ($report['locationsIncomplete'] > 0) {
            $unjudged .= sprintf(
                "  %d location(s) incomplete: the proof budget ran out, a probe failed, or a worker does not record the kind\n",
                $report['locationsIncomplete'],
            );
        }
        if ($observed === 0) {
            return $unjudged === ''
                ? "Schema branches: no schema location observed\n"
                : "Schema branches: no observed location could be judged\n" . $unjudged;
        }
        if ($report['oneSided'] === []) {
            return sprintf("Schema branches: all %d observed location(s) showed every outcome\n", $observed) . $unjudged;
        }

        $output = sprintf(
            "Schema branches: %d of %d observed location(s) have an outcome no response showed\n",
            $report['locationsOneSided'],
            $observed,
        );
        $group = null;
        foreach (array_slice($report['oneSided'], 0, self::SCHEMA_BRANCH_ROWS) as $row) {
            $heading = sprintf("  %s  %s  %s\n", self::visible($row['endpoint']), self::visible($row['statusKey']), self::visible($row['contentTypeKey']));
            if ($heading !== $group) {
                $output .= $heading;
                $group = $heading;
            }
            // enum tokens are declared values, shown as written
            $unseen = $row['kind'] === SchemaBranchObserver::KIND_ENUM ? $row['unseen'] : str_replace('_', '-', $row['unseen']);
            $more = count($unseen) - self::SCHEMA_BRANCH_TOKENS;
            $output .= sprintf(
                "    %s  %s: never %s%s\n",
                self::visible($row['schemaPointer']),
                self::visible($row['kind']),
                self::visible(implode(', ', array_slice($unseen, 0, self::SCHEMA_BRANCH_TOKENS))),
                $more > 0 ? sprintf(' (+%d more)', $more) : '',
            );
        }
        $hidden = count($report['oneSided']) - self::SCHEMA_BRANCH_ROWS;
        if ($hidden > 0) {
            $output .= sprintf("  ... %d more (see `schema_branches.one_sided` in the JSON report)\n", $hidden);
        }

        return $output . $unjudged;
    }

    /**
     * Spec-controlled text (property names in pointers, paths) with each
     * control character shown as `\xHH`, so it cannot break or restyle the
     * terminal line. The JSON report keeps the exact text.
     */
    private static function visible(string $text): string
    {
        return preg_replace_callback(
            '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/',
            static fn(array $m): string => implode('', array_map(static fn(string $byte): string => sprintf('\\x%02X', ord($byte)), str_split($m[0]))),
            $text,
        ) ?? $text;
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
     * after a mid-run spec edit) are dropped by `computeCoverageOn` and so do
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
            $result['responseViolated'] > 0 ||
            $result['endpointRequestOnly'] > 0 ||
            $result['attributeSkippedRequests'] > 0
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
    private static function renderSummary(array $results, array $sdkResults, string $gate, int $baselineHits): string
    {
        $t = CoverageTotals::sum($results);
        $line = $results === [] ? 'Gesso coverage: HTTP not recorded' : sprintf(
            'Gesso coverage: endpoints %d/%d (%s%%, %d uncovered%s), responses %d/%d (%s%%, %d uncovered, %d skipped%s%s)',
            $t['endpointFullyCovered'],
            $t['endpointTotal'],
            CoverageTotals::percentage($t['endpointFullyCovered'], $t['endpointTotal']),
            $t['endpointUncovered'],
            CoverageTotals::unreadableSuffix($results),
            $t['responseCovered'],
            $t['responseTotal'],
            CoverageTotals::percentage($t['responseCovered'], $t['responseTotal']),
            $t['responseUncovered'],
            $t['responseSkipped'],
            self::violatedSuffix($t['responseViolated']),
            self::unconstrainedSuffix($t['responseUnconstrained']),
        );
        if ($sdkResults !== []) {
            $exercised = array_sum(array_column($sdkResults, 'responseExercised'));
            $total = array_sum(array_column($sdkResults, 'responseTotal'));
            $line .= sprintf(', SDK %d/%d (%s%%)', $exercised, $total, CoverageTotals::percentage($exercised, $total));
        }
        // Issue #741: distinct from `N skipped`, which counts responses.
        if ($t['attributeSkippedRequests'] > 0) {
            $line .= sprintf(', %d requests skipped by #[SkipOpenApi]', $t['attributeSkippedRequests']);
        }
        // Issue #791: an agent reading only this line must see how many
        // failures the baseline turned into passes. Without an agent an
        // explicit `summary` stays as it was. Issue #890: a forced pao reads
        // this line from its `raw` field like an agent.
        if ($baselineHits > 0 && AgentEnvironment::detectedForConsole()) {
            $line .= $baselineHits === 1 ? ', 1 violation baseline entry hit' : sprintf(', %d violation baseline entries hit', $baselineHits);
        }

        return $line . ', gate ' . $gate;
    }

    /**
     * A count line, then one line per (operation, reason), each reason
     * collapsed to one line.
     *
     * @param list<AttributeSkipRow> $rows
     */
    private static function attributeSkipBlock(array $rows): string
    {
        $output = sprintf("Skipped by #[SkipOpenApi]: %d request(s)\n", array_sum(array_column($rows, 'requests')));
        foreach ($rows as $row) {
            $output .= sprintf(
                "  %s  x%d  %s\n",
                $row['operation'] ?? '(no matching operation)',
                $row['requests'],
                $row['reason'] === null ? '(no reason)' : (preg_replace('/[\r\n\t]+/', ' ', $row['reason']) ?? $row['reason']),
            );
        }

        return $output;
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
                    self::responseTail($row, $endpoint['state'] === EndpointCoverageState::Uncovered && $endpoint['attributeSkippedRequestCount'] > 0),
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
        $skips = $endpoint['attributeSkippedRequestCount'] > 0
            ? sprintf('%d requests skipped by #[SkipOpenApi]', $endpoint['attributeSkippedRequestCount'])
            : null;
        if ($endpoint['totalResponseCount'] === 0) {
            $parts = match (true) {
                isset($endpoint['specError']) => ['cannot be validated: ' . self::visible($endpoint['specError'])],
                $endpoint['requestReached'] => ['request only'],
                default => [],
            };
            if ($skips !== null) {
                $parts[] = $skips;
            }

            return $parts === [] ? '' : '  (' . implode(', ', $parts) . ')';
        }

        $tail = sprintf('  (%d/%d responses', $endpoint['coveredResponseCount'], $endpoint['totalResponseCount']);
        if ($endpoint['skippedResponseCount'] > 0) {
            $tail .= sprintf(', %d skipped', $endpoint['skippedResponseCount']);
        }
        $tail .= self::violatedSuffix($endpoint['violatedResponseCount']);
        $tail .= self::unconstrainedSuffix($endpoint['unconstrainedResponseCount']);
        if ($skips !== null) {
            $tail .= ', ' . $skips;
        }

        return $tail . ')';
    }

    /** Printed only when a row is violated, so a clean report reads as before. */
    private static function violatedSuffix(int $count): string
    {
        return $count > 0 ? sprintf(', %d violated', $count) : '';
    }

    /**
     * Issue #776: `, N unconstrained`, printed only when a validated row checked
     * its body against an empty schema, so a clean report reads as before.
     */
    private static function unconstrainedSuffix(int $count): string
    {
        return $count > 0 ? sprintf(', %d unconstrained', $count) : '';
    }

    /**
     * @param ResponseRow $row
     * @param bool $onlyAttributeSkipped the operation has no observation, only `#[SkipOpenApi]` skips
     */
    private static function responseTail(array $row, bool $onlyAttributeSkipped): string
    {
        return match ($row['state']) {
            ResponseCoverageState::Validated => sprintf($row['unconstrained'] ? '[%d] unconstrained' : '[%d]', $row['hits']),
            ResponseCoverageState::Violated => sprintf('violated [%d]', $row['hits']),
            ResponseCoverageState::Skipped => $row['skipReason'] !== null
                ? sprintf('skipped: %s', $row['skipReason'])
                : 'skipped',
            ResponseCoverageState::Uncovered => $onlyAttributeSkipped
                ? 'uncovered (operation only reached by #[SkipOpenApi] tests)'
                : 'uncovered',
        };
    }
}
