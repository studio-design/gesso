<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

use DateTimeImmutable;
use RuntimeException;
use Studio\Gesso\Internal\CoverageTotals;
use Studio\Gesso\Internal\SpecDigest;
use Studio\Gesso\Internal\ToolVersion;

use function array_keys;
use function array_unique;
use function array_values;
use function json_encode;
use function json_last_error_msg;
use function ksort;
use function sprintf;

/**
 * Render coverage results as a JSON document for downstream consumers
 * (custom dashboards, contract-coverage analytics, scripted gating).
 *
 * Shape mirrors the computed {@see CoverageResult} array (not the paratest
 * sidecar wire format) — fields are snake_case, enum values surface as
 * strings, and the two state enums get distinct namespaced field names
 * (`endpoint_state` / `response_state`) to avoid value-string collisions
 * (e.g. `"uncovered"` exists in both enums).
 *
 * Top-level shape:
 *  - `schema_version`: int, bumped on incompatible structural changes
 *  - `generated_at`: ISO-8601 timestamp
 *  - `tool`: `{ name, version }` for downstream consumers diagnosing drift
 *  - `aggregate`: rollup across all specs (lets consumers read one "total"
 *    without re-summing)
 *  - `specs`: per-spec `{ aggregates, endpoints }`
 *
 * See `docs/coverage-json-schema.md` for the full field reference.
 *
 * @internal Output is exposed through the PHPUnit extension and merge CLI.
 *           The versioned JSON document remains a compatibility surface.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type EndpointSummary from OpenApiCoverageTracker
 * @phpstan-import-type ResponseRow from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 * @phpstan-import-type SchemaBranchReport from SchemaBranchTracker
 * @phpstan-import-type SpecDigestBlock from SpecDigest
 * @phpstan-import-type TestIndexReport from TestIndexTracker
 *
 * @phpstan-type JsonAggregate array{
 *     endpoint_total: int,
 *     endpoint_fully_covered: int,
 *     endpoint_partial: int,
 *     endpoint_uncovered: int,
 *     endpoint_request_only: int,
 *     response_total: int,
 *     response_covered: int,
 *     response_skipped: int,
 *     response_violated: int,
 *     response_uncovered: int,
 *     response_unconstrained: int,
 *     attribute_skipped_requests: int,
 * }
 * @phpstan-type JsonAttributeSkip array{reason: ?string, requests: int}
 * @phpstan-type JsonResponseRow array{
 *     status_key: string,
 *     content_type_key: string,
 *     response_state: string,
 *     hits: int,
 *     skip_reason: ?string,
 *     unconstrained: bool,
 *     directly_validated: bool,
 * }
 * @phpstan-type JsonUnexpected array{
 *     status_key: string,
 *     content_type_key: string,
 * }
 * @phpstan-type JsonEndpoint array{
 *     endpoint: string,
 *     method: string,
 *     path: string,
 *     operation_id: ?string,
 *     endpoint_state: string,
 *     request_reached: bool,
 *     responses: list<JsonResponseRow>,
 *     covered_response_count: int,
 *     skipped_response_count: int,
 *     violated_response_count: int,
 *     unconstrained_response_count: int,
 *     total_response_count: int,
 *     unexpected_observations: list<JsonUnexpected>,
 *     attribute_skipped_requests: int,
 *     attribute_skips: list<JsonAttributeSkip>,
 *     spec_error?: string,
 * }
 * @phpstan-type JsonSpec array{
 *     aggregates: JsonAggregate,
 *     endpoints: list<JsonEndpoint>,
 *     unmatched_attribute_skips: list<JsonAttributeSkip>,
 *     sdk_exercise: array<string, mixed>,
 *     schema_branches?: JsonSchemaBranches,
 *     spec_digest?: SpecDigestBlock,
 *     strict_required?: array{findings: list<array{endpoint: string, status_key: string, content_type_key: string, schema_pointer: string, missing_from_required: list<string>, hits: int}>},
 *     strict_additional_properties?: array{findings: list<array{endpoint: string, status_key: string, content_type_key: string, instance_pointer: string, property: string, hits: int}>},
 *     test_index?: JsonTestIndex,
 * }
 * @phpstan-type JsonSchemaBranches array{
 *     locations_observed: int,
 *     locations_one_sided: int,
 *     locations_unproven: int,
 *     locations_incomplete: int,
 *     workers_missing: int,
 *     one_sided: list<array{endpoint: string, status_key: string, content_type_key: string, schema_pointer: string, kind: string, seen: list<string>, unseen: list<string>}>,
 *     incomplete: list<array{endpoint: string, status_key: string, content_type_key: string, schema_pointer: string, kind: string, seen: list<string>}>,
 * }
 * @phpstan-type JsonTestIndex array{
 *     truncated: bool,
 *     workers_missing: int,
 *     observations_without_test: int,
 *     entries: list<array{endpoint: string, status_key: string, content_type_key: string, truncated: bool, tests: list<array{class: string, method: string, data_provider: bool}>}>,
 * }
 */
final class JsonCoverageRenderer
{
    public const SCHEMA_VERSION = 3;

    /**
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     * @param null|DateTimeImmutable $generatedAt Override the document timestamp.
     *                                            Defaults to the current time.
     *
     * @return string Empty string when `$results` is empty so callers can
     *                short-circuit a no-coverage run; otherwise a pretty-printed
     *                JSON document terminated by a single `"\n"`.
     */
    public static function render(
        array $results,
        ?DateTimeImmutable $generatedAt = null,
        array $sdkResults = [],
    ): string {
        if ($results === [] && $sdkResults === []) {
            return '';
        }

        $payload = [
            'schema_version' => self::SCHEMA_VERSION,
            'generated_at' => ($generatedAt ?? new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
            'tool' => [
                'name' => ToolVersion::PACKAGE,
                'version' => ToolVersion::resolve(),
            ],
            'aggregate' => [
                ...self::aggregate($results),
                'sdk_exercise' => self::aggregateSdk($sdkResults),
            ],
            // An object, not an array: spec names "0", "1", … are PHP list
            // keys and would otherwise encode as a JSON array (#871).
            'specs' => (object) self::serialiseSpecs($results, $sdkResults),
        ];

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            // Unreachable for the tracker's output (no resources, no NAN, no
            // unsupported types) but surface a clear error instead of an
            // empty file if the upstream shape changes unexpectedly.
            throw new RuntimeException(sprintf(
                'Failed to encode coverage results as JSON: %s',
                json_last_error_msg(),
            ));
        }

        return $encoded . "\n";
    }

    /**
     * @param array<string, CoverageResult> $results
     *
     * @return JsonAggregate
     */
    private static function aggregate(array $results): array
    {
        $sums = CoverageTotals::sum($results);

        return [
            'endpoint_total' => $sums['endpointTotal'],
            'endpoint_fully_covered' => $sums['endpointFullyCovered'],
            'endpoint_partial' => $sums['endpointPartial'],
            'endpoint_uncovered' => $sums['endpointUncovered'],
            'endpoint_request_only' => $sums['endpointRequestOnly'],
            'response_total' => $sums['responseTotal'],
            'response_covered' => $sums['responseCovered'],
            'response_skipped' => $sums['responseSkipped'],
            'response_violated' => $sums['responseViolated'],
            'response_uncovered' => $sums['responseUncovered'],
            'response_unconstrained' => $sums['responseUnconstrained'],
            'attribute_skipped_requests' => $sums['attributeSkippedRequests'],
        ];
    }

    /**
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     *
     * @return array{response_total: int, response_exercised: int, response_unexercised: int}
     */
    private static function aggregateSdk(array $sdkResults): array
    {
        $totals = [
            'response_total' => 0,
            'response_exercised' => 0,
            'response_unexercised' => 0,
        ];
        foreach ($sdkResults as $result) {
            $totals['response_total'] += $result['responseTotal'];
            $totals['response_exercised'] += $result['responseExercised'];
            $totals['response_unexercised'] += $result['responseUnexercised'];
        }

        return $totals;
    }

    /**
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     *
     * @return array<string, JsonSpec>
     */
    private static function serialiseSpecs(array $results, array $sdkResults): array
    {
        $specs = [];
        $specNames = array_unique([...array_keys($results), ...array_keys($sdkResults)]);
        foreach ($specNames as $specName) {
            $result = $results[$specName] ?? null;
            $specs[$specName] = [
                'aggregates' => $result === null ? self::aggregate([]) : self::aggregate([$specName => $result]),
                'endpoints' => $result === null ? [] : self::serialiseEndpoints($result['endpoints']),
                'unmatched_attribute_skips' => $result['unmatchedAttributeSkips'] ?? [],
                'sdk_exercise' => self::serialiseSdkExercise($sdkResults[$specName] ?? null),
            ];
            // Issue #742: present only when the run recorded schema branches;
            // a spec with SDK results alone carries it on the SDK result.
            $schemaBranches = $result['schemaBranches'] ?? $sdkResults[$specName]['schemaBranches'] ?? null;
            if ($schemaBranches !== null) {
                $specs[$specName]['schema_branches'] = self::serialiseSchemaBranches($schemaBranches);
            }
            // Issue #1014: present only when the run recorded spec digests.
            $specDigest = $result['specDigest'] ?? $sdkResults[$specName]['specDigest'] ?? null;
            if ($specDigest !== null) {
                $specs[$specName]['spec_digest'] = $specDigest;
            }
            // Issue #783: present only when the gate evaluated this run.
            $strictRequired = $result['strictRequired'] ?? $sdkResults[$specName]['strictRequired'] ?? null;
            if ($strictRequired !== null) {
                $rows = [];
                foreach ($strictRequired as $report) {
                    $rows[$report->method . ' ' . $report->path . "\0" . $report->statusKey . "\0" . $report->contentTypeKey . "\0" . $report->schemaPointer] = [
                        'endpoint' => $report->method . ' ' . $report->path,
                        'status_key' => $report->statusKey,
                        'content_type_key' => $report->contentTypeKey,
                        'schema_pointer' => $report->schemaPointer,
                        'missing_from_required' => $report->missingFromRequired,
                        'hits' => $report->hits,
                    ];
                }
                // The tracker keeps recording order; the tuple is unique per finding.
                ksort($rows, SORT_STRING);
                $specs[$specName]['strict_required'] = ['findings' => array_values($rows)];
            }
            $strictAdditional = $result['strictAdditionalProperties'] ?? $sdkResults[$specName]['strictAdditionalProperties'] ?? null;
            if ($strictAdditional !== null) {
                $rows = [];
                foreach ($strictAdditional as $report) {
                    $rows[] = [
                        'endpoint' => $report->method . ' ' . $report->path,
                        'status_key' => $report->statusKey,
                        'content_type_key' => $report->contentTypeKey,
                        'instance_pointer' => $report->instancePointer,
                        'property' => $report->propertyName,
                        'hits' => $report->hits,
                    ];
                }
                // detectAll() already sorts by method, path, response, then pointer.
                $specs[$specName]['strict_additional_properties'] = ['findings' => $rows];
            }
            // Issue #1015: present only when the run recorded the test index.
            $testIndex = $result['testIndex'] ?? $sdkResults[$specName]['testIndex'] ?? null;
            if ($testIndex !== null) {
                $specs[$specName]['test_index'] = self::serialiseTestIndex($testIndex);
            }
        }

        return $specs;
    }

    /**
     * @param SchemaBranchReport $report
     *
     * @return JsonSchemaBranches
     */
    private static function serialiseSchemaBranches(array $report): array
    {
        $rows = [];
        foreach ($report['oneSided'] as $row) {
            $rows[] = [
                'endpoint' => $row['endpoint'],
                'status_key' => $row['statusKey'],
                'content_type_key' => $row['contentTypeKey'],
                'schema_pointer' => $row['schemaPointer'],
                'kind' => $row['kind'],
                'seen' => $row['seen'],
                'unseen' => $row['unseen'],
            ];
        }

        $incomplete = [];
        foreach ($report['incomplete'] as $row) {
            $incomplete[] = [
                'endpoint' => $row['endpoint'],
                'status_key' => $row['statusKey'],
                'content_type_key' => $row['contentTypeKey'],
                'schema_pointer' => $row['schemaPointer'],
                'kind' => $row['kind'],
                'seen' => $row['seen'],
            ];
        }

        return [
            'locations_observed' => $report['locationsObserved'],
            'locations_one_sided' => $report['locationsOneSided'],
            'locations_unproven' => $report['locationsUnproven'],
            'locations_incomplete' => $report['locationsIncomplete'],
            'workers_missing' => $report['workersMissing'],
            'one_sided' => $rows,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * @param TestIndexReport $report
     *
     * @return JsonTestIndex
     */
    private static function serialiseTestIndex(array $report): array
    {
        $entries = [];
        foreach ($report['entries'] as $entry) {
            $tests = [];
            foreach ($entry['tests'] as $test) {
                $tests[] = ['class' => $test['class'], 'method' => $test['method'], 'data_provider' => $test['dataProvider']];
            }
            $entries[] = [
                'endpoint' => $entry['endpoint'],
                'status_key' => $entry['statusKey'],
                'content_type_key' => $entry['contentTypeKey'],
                'truncated' => $entry['truncated'],
                'tests' => $tests,
            ];
        }

        return [
            'truncated' => $report['truncated'],
            'workers_missing' => $report['workersMissing'],
            'observations_without_test' => $report['observationsWithoutTest'],
            'entries' => $entries,
        ];
    }

    /**
     * @param null|SdkExerciseCoverageResult $result
     *
     * @return array<string, mixed>
     */
    private static function serialiseSdkExercise(?array $result): array
    {
        if ($result === null) {
            return [
                'response_total' => 0,
                'response_exercised' => 0,
                'response_unexercised' => 0,
                'responses' => [],
                'unexpected_observations' => [],
            ];
        }

        $responses = [];
        foreach ($result['responses'] as $row) {
            $responses[] = [
                'endpoint' => $row['endpoint'],
                'method' => $row['method'],
                'path' => $row['path'],
                'operation_id' => $row['operationId'],
                'status_key' => $row['statusKey'],
                'content_type_key' => $row['contentTypeKey'],
                'exercised' => $row['exercised'],
                'hits' => $row['hits'],
            ];
        }
        $unexpected = [];
        foreach ($result['unexpectedObservations'] as $row) {
            $unexpected[] = [
                'endpoint' => $row['endpoint'],
                'status_key' => $row['statusKey'],
                'content_type_key' => $row['contentTypeKey'],
                'hits' => $row['hits'],
            ];
        }

        return [
            'response_total' => $result['responseTotal'],
            'response_exercised' => $result['responseExercised'],
            'response_unexercised' => $result['responseUnexercised'],
            'responses' => $responses,
            'unexpected_observations' => $unexpected,
        ];
    }

    /**
     * @param list<EndpointSummary> $endpoints
     *
     * @return list<JsonEndpoint>
     */
    private static function serialiseEndpoints(array $endpoints): array
    {
        $rows = [];
        foreach ($endpoints as $endpoint) {
            $rows[] = [
                'endpoint' => $endpoint['endpoint'],
                'method' => $endpoint['method'],
                'path' => $endpoint['path'],
                'operation_id' => $endpoint['operationId'],
                'endpoint_state' => $endpoint['state']->value,
                'request_reached' => $endpoint['requestReached'],
                'responses' => self::serialiseResponses($endpoint['responses']),
                'covered_response_count' => $endpoint['coveredResponseCount'],
                'skipped_response_count' => $endpoint['skippedResponseCount'],
                'violated_response_count' => $endpoint['violatedResponseCount'],
                'unconstrained_response_count' => $endpoint['unconstrainedResponseCount'],
                'total_response_count' => $endpoint['totalResponseCount'],
                'unexpected_observations' => self::serialiseUnexpected($endpoint['unexpectedObservations']),
                'attribute_skipped_requests' => $endpoint['attributeSkippedRequestCount'],
                'attribute_skips' => $endpoint['attributeSkips'],
            ] + (isset($endpoint['specError']) ? ['spec_error' => $endpoint['specError']] : []);
        }

        return $rows;
    }

    /**
     * @param list<ResponseRow> $responses
     *
     * @return list<JsonResponseRow>
     */
    private static function serialiseResponses(array $responses): array
    {
        $rows = [];
        foreach ($responses as $row) {
            $rows[] = [
                'status_key' => $row['statusKey'],
                'content_type_key' => $row['contentTypeKey'],
                'response_state' => $row['state']->value,
                'hits' => $row['hits'],
                'skip_reason' => $row['skipReason'],
                'unconstrained' => $row['unconstrained'],
                'directly_validated' => $row['directlyValidated'],
            ];
        }

        return $rows;
    }

    /**
     * @param list<array{statusKey: string, contentTypeKey: string}> $observations
     *
     * @return list<array{status_key: string, content_type_key: string}>
     */
    private static function serialiseUnexpected(array $observations): array
    {
        $rows = [];
        foreach ($observations as $obs) {
            $rows[] = [
                'status_key' => $obs['statusKey'],
                'content_type_key' => $obs['contentTypeKey'],
            ];
        }

        return $rows;
    }
}
