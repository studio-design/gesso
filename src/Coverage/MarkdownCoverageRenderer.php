<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use Studio\Gesso\Internal\CoverageTotals;

use function array_keys;
use function array_unique;
use function implode;
use function preg_replace;
use function sprintf;
use function str_replace;

/**
 * @internal Output is exposed through the PHPUnit extension and merge CLI.
 *           This renderer is not part of the public PHP API.
 *
 * @phpstan-import-type AttributeSkipRow from OpenApiCoverageTracker
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type EndpointSummary from OpenApiCoverageTracker
 * @phpstan-import-type ResponseRow from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 */
final class MarkdownCoverageRenderer
{
    /** @see CoverageTotals::marker() */
    private const MARKERS = [
        'allCovered' => ':white_check_mark:',
        'partial' => ':large_orange_diamond:',
        'violated' => ':exclamation:',
        'skipped' => ':warning:',
        'uncovered' => ':x:',
        'requestOnly' => ':information_source:',
    ];

    /**
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     */
    public static function render(array $results, array $sdkResults = []): string
    {
        if ($results === [] && $sdkResults === []) {
            return '';
        }

        $lines = ['## OpenAPI Contract Test Coverage', ''];

        $specNames = array_unique([...array_keys($results), ...array_keys($sdkResults)]);
        foreach ($specNames as $specName) {
            $result = $results[$specName] ?? null;
            if ($result === null) {
                $lines[] = sprintf('### %s', $specName);
                $lines[] = '';
            } else {
                $endpointPct = CoverageTotals::percentage($result['endpointFullyCovered'], $result['endpointTotal']);
                $responsePct = CoverageTotals::percentage($result['responseCovered'], $result['responseTotal']);

                $lines[] = sprintf(
                    '### %s — endpoints: %d/%d fully covered (%s%%)',
                    $specName,
                    $result['endpointFullyCovered'],
                    $result['endpointTotal'],
                    $endpointPct,
                );
                $lines[] = '';
                $lines[] = sprintf(
                    '_responses: %d/%d covered (%s%%) — %d skipped, %d uncovered, %s%s%d partial endpoints, %d uncovered endpoints%s_',
                    $result['responseCovered'],
                    $result['responseTotal'],
                    $responsePct,
                    $result['responseSkipped'],
                    $result['responseUncovered'],
                    $result['responseViolated'] > 0 ? sprintf('%d violated, ', $result['responseViolated']) : '',
                    // Issue #776: only when a validated row checked nothing.
                    $result['responseUnconstrained'] > 0 ? sprintf('%d unconstrained, ', $result['responseUnconstrained']) : '',
                    $result['endpointPartial'],
                    $result['endpointUncovered'],
                    CoverageTotals::unreadableSuffix([$result]),
                );
                $lines[] = '';

                if ($result['endpoints'] !== []) {
                    $lines[] = '| Status | Endpoint | Responses |';
                    $lines[] = '|--------|----------|-----------|';
                    foreach ($result['endpoints'] as $endpoint) {
                        $lines[] = sprintf(
                            '| %s | `%s` | %s |',
                            CoverageTotals::marker($endpoint['state'], self::MARKERS),
                            self::escapeCell($endpoint['endpoint']),
                            self::endpointResponsesSummary($endpoint),
                        );
                    }
                    $lines[] = '';

                    $lines[] = '<details>';
                    $lines[] = '<summary>Per-response detail</summary>';
                    $lines[] = '';

                    foreach ($result['endpoints'] as $endpoint) {
                        $lines = [...$lines, ...self::renderEndpointDetail($endpoint)];
                    }

                    $lines[] = '</details>';
                    $lines[] = '';
                }

                if ($result['attributeSkippedRequests'] > 0) {
                    $lines = [...$lines, ...self::renderAttributeSkips(CoverageTotals::attributeSkipRows($result))];
                }
            }

            if (isset($sdkResults[$specName])) {
                $lines = [...$lines, ...self::renderSdkExercise($sdkResults[$specName])];
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param SdkExerciseCoverageResult $result
     *
     * @return list<string>
     */
    private static function renderSdkExercise(array $result): array
    {
        $lines = [
            '#### SDK response schema exercise',
            '',
            sprintf(
                '_SDK responses: %d/%d exercised (%s%%) — %d unexercised_',
                $result['responseExercised'],
                $result['responseTotal'],
                CoverageTotals::percentage($result['responseExercised'], $result['responseTotal']),
                $result['responseUnexercised'],
            ),
            '',
            '| Status | Endpoint | Response | Content-Type | State |',
            '|--------|----------|----------|--------------|-------|',
        ];
        foreach ($result['responses'] as $row) {
            $lines[] = sprintf(
                '| %s | `%s` | %s | %s | %s |',
                $row['exercised'] ? self::MARKERS['allCovered'] : self::MARKERS['uncovered'],
                self::escapeCell($row['endpoint']),
                self::escapeCell($row['statusKey']),
                self::escapeCell($row['contentTypeKey']),
                $row['exercised'] ? sprintf('exercised (%d hits)', $row['hits']) : 'unexercised',
            );
        }
        $lines[] = '';

        if ($result['unexpectedObservations'] !== []) {
            $lines[] = '_Unexpected SDK exercise observations (not eligible in live spec):_';
            $lines[] = '';
            foreach ($result['unexpectedObservations'] as $row) {
                $lines[] = sprintf(
                    '- `%s` `%s` `%s` (%d hits)',
                    $row['endpoint'],
                    $row['statusKey'],
                    $row['contentTypeKey'],
                    $row['hits'],
                );
            }
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * Issue #741: the calls whose automatic validation `#[SkipOpenApi]`
     * suppressed, per operation and reason. A reason is collapsed to one
     * line, as on the console, rather than given `<br>`.
     *
     * @param list<AttributeSkipRow> $rows
     *
     * @return list<string>
     */
    private static function renderAttributeSkips(array $rows): array
    {
        $lines = [
            '#### Skipped by #[SkipOpenApi]',
            '',
            '| Operation | Requests | Reason |',
            '|-----------|----------|--------|',
        ];
        foreach ($rows as $row) {
            $lines[] = sprintf(
                '| %s | %d | %s |',
                $row['operation'] === null ? '(no matching operation)' : '`' . self::escapeCell($row['operation']) . '`',
                $row['requests'],
                $row['reason'] === null ? '(no reason)' : self::escapeCell(preg_replace('/[\r\n\t]+/', ' ', $row['reason']) ?? $row['reason']),
            );
        }
        $lines[] = '';

        return $lines;
    }

    private static function escapeCell(string $value): string
    {
        return str_replace(['|', "\n", "\r"], ['\\|', '<br>', ''], $value);
    }

    /**
     * @param EndpointSummary $endpoint
     *
     * @return list<string>
     */
    private static function renderEndpointDetail(array $endpoint): array
    {
        $heading = $endpoint['operationId'] !== null
            ? sprintf('#### `%s` (%s)', $endpoint['endpoint'], $endpoint['operationId'])
            : sprintf('#### `%s`', $endpoint['endpoint']);
        $lines = [$heading, ''];

        if ($endpoint['responses'] === []) {
            $lines[] = match (true) {
                isset($endpoint['specError']) => 'Cannot be validated: `' . str_replace(['`', "\r", "\n"], ["'", ' ', ' '], $endpoint['specError']) . '`',
                $endpoint['requestReached'] => '_request reached, no response definitions in spec_',
                default => '_no response definitions in spec_',
            };
            $lines[] = '';

            return $lines;
        }

        $lines[] = '| Status | Content-Type | State |';
        $lines[] = '|--------|--------------|-------|';
        foreach ($endpoint['responses'] as $row) {
            $lines[] = sprintf(
                '| %s %s | %s | %s |',
                CoverageTotals::marker($row['state'], self::MARKERS),
                $row['statusKey'],
                $row['contentTypeKey'],
                self::responseStateLabel($row),
            );
        }

        if ($endpoint['unexpectedObservations'] !== []) {
            $lines[] = '';
            $lines[] = '_Unexpected observations (status / content-type not in spec):_';
            $lines[] = '';
            foreach ($endpoint['unexpectedObservations'] as $obs) {
                $lines[] = sprintf('- `%s` `%s`', $obs['statusKey'], $obs['contentTypeKey']);
            }
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @param EndpointSummary $endpoint
     */
    private static function endpointResponsesSummary(array $endpoint): string
    {
        if (isset($endpoint['specError'])) {
            return 'cannot be validated';
        }
        if ($endpoint['totalResponseCount'] === 0) {
            return $endpoint['requestReached'] ? 'request only' : 'no spec entries';
        }

        $line = sprintf('%d/%d', $endpoint['coveredResponseCount'], $endpoint['totalResponseCount']);
        $extras = [];
        if ($endpoint['skippedResponseCount'] > 0) {
            $extras[] = sprintf('%d skipped', $endpoint['skippedResponseCount']);
        }
        if ($endpoint['violatedResponseCount'] > 0) {
            $extras[] = sprintf('%d violated', $endpoint['violatedResponseCount']);
        }
        $uncovered = $endpoint['totalResponseCount']
            - $endpoint['coveredResponseCount']
            - $endpoint['skippedResponseCount']
            - $endpoint['violatedResponseCount'];
        if ($uncovered > 0) {
            $extras[] = sprintf('%d uncovered', $uncovered);
        }
        if ($endpoint['unconstrainedResponseCount'] > 0) {
            $extras[] = sprintf('%d unconstrained', $endpoint['unconstrainedResponseCount']);
        }

        return $extras === [] ? $line : sprintf('%s (%s)', $line, implode(', ', $extras));
    }

    /**
     * @param ResponseRow $row
     */
    private static function responseStateLabel(array $row): string
    {
        return match ($row['state']) {
            ResponseCoverageState::Validated => sprintf($row['unconstrained'] ? 'validated (%d hits, unconstrained)' : 'validated (%d hits)', $row['hits']),
            ResponseCoverageState::Violated => sprintf('violated (%d hits)', $row['hits']),
            ResponseCoverageState::Skipped => $row['skipReason'] !== null
                ? sprintf('skipped (%s)', $row['skipReason'])
                : 'skipped',
            ResponseCoverageState::Uncovered => 'uncovered',
        };
    }
}
