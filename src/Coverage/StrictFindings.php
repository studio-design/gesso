<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesReport;
use Studio\Gesso\Validation\Strict\StrictRequiredReport;

/**
 * Issue #783: carries the strict gates' findings into the coverage results
 * so the JSON report can list them. A null list means the gate did not
 * evaluate this run, which keeps its key out of the report; an empty list
 * means it evaluated and found nothing.
 *
 * @internal Shared by the PHPUnit subscriber and the merge CLI.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 */
final class StrictFindings
{
    private function __construct() {}

    /**
     * Like {@see SchemaBranchTracker::attachToSdk()}, a spec without an HTTP
     * result carries the findings on its SDK result.
     *
     * @template K of array-key
     * @template S of array-key
     *
     * @param array<K, CoverageResult> $results
     * @param array<S, SdkExerciseCoverageResult> $sdkResults
     * @param null|list<StrictRequiredReport> $required
     * @param null|list<StrictAdditionalPropertiesReport> $additional
     *
     * @return array{array<K, CoverageResult>, array<S, SdkExerciseCoverageResult>}
     */
    public static function attach(array $results, array $sdkResults, ?array $required, ?array $additional): array
    {
        if ($required === null && $additional === null) {
            return [$results, $sdkResults];
        }

        $requiredBySpec = [];
        foreach ($required ?? [] as $report) {
            $requiredBySpec[$report->specName][] = $report;
        }
        $additionalBySpec = [];
        foreach ($additional ?? [] as $report) {
            $additionalBySpec[$report->specName][] = $report;
        }

        foreach ($results as $spec => $result) {
            if ($required !== null) {
                $result['strictRequired'] = $requiredBySpec[(string) $spec] ?? [];
            }
            if ($additional !== null) {
                $result['strictAdditionalProperties'] = $additionalBySpec[(string) $spec] ?? [];
            }
            $results[$spec] = $result;
        }
        foreach ($sdkResults as $spec => $result) {
            if (isset($results[$spec])) {
                continue;
            }
            if ($required !== null) {
                $result['strictRequired'] = $requiredBySpec[(string) $spec] ?? [];
            }
            if ($additional !== null) {
                $result['strictAdditionalProperties'] = $additionalBySpec[(string) $spec] ?? [];
            }
            $sdkResults[$spec] = $result;
        }

        return [$results, $sdkResults];
    }
}
