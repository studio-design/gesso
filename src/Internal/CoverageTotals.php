<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;

use function array_column;
use function count;
use function min;
use function round;
use function sprintf;

/**
 * Arithmetic shared by the coverage renderers.
 *
 * @internal Renderer implementation detail; the rendered formats are the contract.
 *
 * @phpstan-import-type AttributeSkipRow from OpenApiCoverageTracker
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 *
 * @phpstan-type MarkerPalette array{
 *     allCovered: string,
 *     partial: string,
 *     violated: string,
 *     skipped: string,
 *     uncovered: string,
 *     requestOnly: string,
 * }
 * @phpstan-type CoverageSums array{
 *     endpointTotal: int,
 *     endpointFullyCovered: int,
 *     endpointPartial: int,
 *     endpointUncovered: int,
 *     endpointRequestOnly: int,
 *     responseTotal: int,
 *     responseCovered: int,
 *     responseSkipped: int,
 *     responseViolated: int,
 *     responseUncovered: int,
 *     responseUnconstrained: int,
 *     attributeSkippedRequests: int,
 * }
 */
final class CoverageTotals
{
    /**
     * Percentage with one decimal, rendered the way every report prints it
     * ("0" when nothing was measured, "50" rather than "50.0").
     */
    public static function percentage(int $covered, int $total): string
    {
        return (string) self::percent($covered, $total);
    }

    /** 1,999 of 2,000 is 99.9: rounded to 100 it would meet a threshold of 100. */
    public static function percent(int $covered, int $total): float
    {
        return match (true) {
            $total === 0 => 0.0,
            $covered < $total => min(99.9, round($covered / $total * 100, 1)),
            default => 100.0,
        };
    }

    /**
     * The row marker for a coverage state, in the renderer's own palette.
     *
     * @param MarkerPalette $palette
     */
    public static function marker(EndpointCoverageState|ResponseCoverageState $state, array $palette): string
    {
        return match ($state) {
            EndpointCoverageState::AllCovered, ResponseCoverageState::Validated => $palette['allCovered'],
            EndpointCoverageState::Partial => $palette['partial'],
            EndpointCoverageState::RequestOnly => $palette['requestOnly'],
            ResponseCoverageState::Violated => $palette['violated'],
            ResponseCoverageState::Skipped => $palette['skipped'],
            EndpointCoverageState::Uncovered, ResponseCoverageState::Uncovered => $palette['uncovered'],
        };
    }

    /**
     * @param array<string, CoverageResult> $results
     *
     * @return CoverageSums
     */
    public static function sum(array $results): array
    {
        $totals = [
            'endpointTotal' => 0,
            'endpointFullyCovered' => 0,
            'endpointPartial' => 0,
            'endpointUncovered' => 0,
            'endpointRequestOnly' => 0,
            'responseTotal' => 0,
            'responseCovered' => 0,
            'responseSkipped' => 0,
            'responseViolated' => 0,
            'responseUncovered' => 0,
            'responseUnconstrained' => 0,
            'attributeSkippedRequests' => 0,
        ];

        foreach ($results as $result) {
            foreach ($totals as $key => $_) {
                $totals[$key] += $result[$key];
            }
        }

        return $totals;
    }

    /**
     * Issue #1210: `, N cannot be validated` for the operations that reach a
     * broken `$ref`, or `''`, so the report of a sound document reads as before.
     *
     * @param array<array-key, CoverageResult> $results
     */
    public static function unreadableSuffix(array $results): string
    {
        $count = 0;
        foreach ($results as $result) {
            $count += count(array_column($result['endpoints'], 'specError'));
        }

        return $count > 0 ? sprintf(', %d cannot be validated', $count) : '';
    }

    /**
     * Issue #741: a result's `#[SkipOpenApi]` skips as rows, operations in
     * spec order, then the unmatched bucket (`operation: null`).
     *
     * @param CoverageResult $result
     *
     * @return list<AttributeSkipRow>
     */
    public static function attributeSkipRows(array $result): array
    {
        $rows = [];
        foreach ($result['endpoints'] as $endpoint) {
            foreach ($endpoint['attributeSkips'] as $entry) {
                $rows[] = ['operation' => $endpoint['endpoint'], 'reason' => $entry['reason'], 'requests' => $entry['requests']];
            }
        }
        foreach ($result['unmatchedAttributeSkips'] as $entry) {
            $rows[] = ['operation' => null, 'reason' => $entry['reason'], 'requests' => $entry['requests']];
        }

        return $rows;
    }
}
