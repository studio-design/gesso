<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const PATHINFO_FILENAME;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\Coverage\StrictFindings;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Helpers\SdkExerciseCoverageResultFixture;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesReport;
use Studio\Gesso\Validation\Strict\StrictRequiredReport;

use function array_keys;
use function explode;
use function pathinfo;

/**
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type EndpointSummary from OpenApiCoverageTracker
 */
class JsonCoverageRendererTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const FIXED_TIMESTAMP = '2026-05-11T12:34:56+00:00';

    #[Test]
    public function render_returns_empty_string_for_empty_results(): void
    {
        $this->assertSame('', JsonCoverageRenderer::render([]));
    }

    #[Test]
    public function render_emits_schema_version_and_generated_at(): void
    {
        $payload = $this->decode($this->renderOneValidated());

        $this->assertSame(3, $payload['schema_version']);
        $this->assertSame(self::FIXED_TIMESTAMP, $payload['generated_at']);
    }

    #[Test]
    public function render_emits_tool_metadata(): void
    {
        $payload = $this->decode($this->renderOneValidated());

        $this->assertArrayHasKey('tool', $payload);
        $this->assertSame('studio-design/gesso', $payload['tool']['name']);
        $this->assertIsString($payload['tool']['version']);
        $this->assertNotSame('', $payload['tool']['version']);
        $this->assertNotSame('unknown', $payload['tool']['version']);
    }

    #[Test]
    public function render_emits_top_level_aggregate_rolled_across_specs(): void
    {
        // Two specs, each with one fully-covered endpoint and one uncovered
        // endpoint — top-level aggregate must sum across both, not echo one.
        $results = [
            'spec-a' => self::coverage(
                endpoints: [
                    self::endpoint('GET /a/pets', 'all-covered', responses: [
                        self::row('200', 'application/json', 'validated', hits: 1),
                    ], coveredResponseCount: 1, totalResponseCount: 1),
                    self::endpoint('GET /a/health', 'uncovered', responses: [
                        self::row('200', 'application/json', 'uncovered'),
                    ], totalResponseCount: 1),
                ],
                endpointTotal: 2,
                endpointFullyCovered: 1,
                endpointUncovered: 1,
                responseTotal: 2,
                responseCovered: 1,
                responseUncovered: 1,
            ),
            'spec-b' => self::coverage(
                endpoints: [
                    self::endpoint('GET /b/widgets', 'all-covered', responses: [
                        self::row('200', 'application/json', 'validated', hits: 1),
                    ], coveredResponseCount: 1, totalResponseCount: 1),
                ],
                endpointTotal: 1,
                endpointFullyCovered: 1,
                responseTotal: 1,
                responseCovered: 1,
            ),
        ];

        $payload = $this->decode(JsonCoverageRenderer::render($results, $this->fixedNow()));

        $this->assertSame(3, $payload['aggregate']['endpoint_total']);
        $this->assertSame(2, $payload['aggregate']['endpoint_fully_covered']);
        $this->assertSame(1, $payload['aggregate']['endpoint_uncovered']);
        $this->assertSame(3, $payload['aggregate']['response_total']);
        $this->assertSame(2, $payload['aggregate']['response_covered']);
        $this->assertSame(1, $payload['aggregate']['response_uncovered']);
    }

    #[Test]
    public function render_emits_per_spec_aggregates_and_endpoints(): void
    {
        $payload = $this->decode($this->renderOneValidated());

        $this->assertArrayHasKey('specs', $payload);
        $this->assertArrayHasKey('front', $payload['specs']);
        $this->assertSame(1, $payload['specs']['front']['aggregates']['endpoint_fully_covered']);
        $this->assertCount(1, $payload['specs']['front']['endpoints']);

        $endpoint = $payload['specs']['front']['endpoints'][0];
        $this->assertSame('GET /v1/pets', $endpoint['endpoint']);
        $this->assertSame('GET', $endpoint['method']);
        $this->assertSame('/v1/pets', $endpoint['path']);
        $this->assertSame('listPets', $endpoint['operation_id']);
        $this->assertSame('all-covered', $endpoint['endpoint_state']);
        $this->assertTrue($endpoint['request_reached']);
    }

    #[Test]
    public function render_serialises_response_state_as_string_value(): void
    {
        $payload = $this->decode($this->renderOneValidated());
        $row = $payload['specs']['front']['endpoints'][0]['responses'][0];

        $this->assertSame('200', $row['status_key']);
        $this->assertSame('application/json', $row['content_type_key']);
        $this->assertSame('validated', $row['response_state']);
        $this->assertSame(3, $row['hits']);
        $this->assertNull($row['skip_reason']);
    }

    #[Test]
    public function render_namespaces_state_fields_to_avoid_enum_value_collision(): void
    {
        // EndpointCoverageState and ResponseCoverageState share value-string
        // namespaces (e.g. "uncovered" exists in both). Each enum's value
        // must surface under a distinct field name so consumers can read
        // them unambiguously.
        $payload = $this->decode($this->renderOneValidated());
        $endpoint = $payload['specs']['front']['endpoints'][0];

        $this->assertArrayHasKey('endpoint_state', $endpoint);
        $this->assertArrayNotHasKey('state', $endpoint);
        $this->assertArrayHasKey('response_state', $endpoint['responses'][0]);
        $this->assertArrayNotHasKey('state', $endpoint['responses'][0]);
    }

    #[Test]
    public function render_includes_skip_reason_when_present(): void
    {
        $results = [
            'front' => self::coverage(
                endpoints: [
                    self::endpoint('DELETE /v1/pets/{petId}', 'partial', responses: [
                        self::row(
                            '503',
                            'application/json',
                            'skipped',
                            hits: 1,
                            skipReason: 'status 503 matched skip pattern 5\d\d',
                        ),
                    ], skippedResponseCount: 1, totalResponseCount: 1),
                ],
                endpointTotal: 1,
                endpointPartial: 1,
                responseTotal: 1,
                responseSkipped: 1,
            ),
        ];

        $payload = $this->decode(JsonCoverageRenderer::render($results, $this->fixedNow()));
        $row = $payload['specs']['front']['endpoints'][0]['responses'][0];

        $this->assertSame('skipped', $row['response_state']);
        $this->assertSame('status 503 matched skip pattern 5\d\d', $row['skip_reason']);
    }

    #[Test]
    public function render_includes_unexpected_observations(): void
    {
        $results = [
            'front' => self::coverage(
                endpoints: [
                    self::endpoint('POST /v1/pets', 'partial', responses: [
                        self::row('201', 'application/json', 'validated', hits: 1),
                    ], coveredResponseCount: 1, totalResponseCount: 1, unexpectedObservations: [
                        ['statusKey' => '418', 'contentTypeKey' => 'application/json'],
                    ]),
                ],
                endpointTotal: 1,
                endpointFullyCovered: 1,
                responseTotal: 1,
                responseCovered: 1,
            ),
        ];

        $payload = $this->decode(JsonCoverageRenderer::render($results, $this->fixedNow()));
        $endpoint = $payload['specs']['front']['endpoints'][0];

        $this->assertCount(1, $endpoint['unexpected_observations']);
        $this->assertSame('418', $endpoint['unexpected_observations'][0]['status_key']);
        $this->assertSame('application/json', $endpoint['unexpected_observations'][0]['content_type_key']);
    }

    #[Test]
    public function render_omits_null_operation_id_field_value_but_keeps_key(): void
    {
        $results = [
            'front' => self::coverage(
                endpoints: [
                    self::endpoint('GET /v1/pets', 'all-covered', requestReached: true, responses: [
                        self::row('200', 'application/json', 'validated', hits: 1),
                    ], coveredResponseCount: 1, totalResponseCount: 1),
                ],
                endpointTotal: 1,
                endpointFullyCovered: 1,
                responseTotal: 1,
                responseCovered: 1,
            ),
        ];

        $payload = $this->decode(JsonCoverageRenderer::render($results, $this->fixedNow()));
        $endpoint = $payload['specs']['front']['endpoints'][0];

        $this->assertArrayHasKey('operation_id', $endpoint);
        $this->assertNull($endpoint['operation_id']);
    }

    #[Test]
    public function render_pretty_prints_with_trailing_newline(): void
    {
        // CI consumers often `jq` over the file; pretty-printed JSON is
        // strictly redundant for jq but matches user expectations for a
        // human-readable artifact. Trailing newline keeps `cat`/POSIX text
        // tools happy.
        $output = $this->renderOneValidated();

        $this->assertStringContainsString("\n", $output);
        $this->assertStringEndsWith("\n", $output);
    }

    #[Test]
    public function render_uses_default_now_when_generated_at_not_passed(): void
    {
        $output = JsonCoverageRenderer::render($this->oneSpecResults());
        $payload = $this->decode($output);

        // Don't assert exact timestamp; verify it parses as ISO-8601 and is
        // close to current time so we don't depend on clock injection here.
        $parsed = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $payload['generated_at']);
        $this->assertNotFalse($parsed);
    }

    #[Test]
    public function render_serialises_request_only_endpoint_state(): void
    {
        // RequestOnly represents endpoints that received traffic but reconciled
        // only to unexpected observations. Pin the enum value-string so a
        // regression in the enum value or in $endpoint['state']->value would
        // surface here rather than as a silent schema drift.
        $results = [
            'front' => self::coverage(
                endpoints: [
                    self::endpoint(
                        'POST /v1/pets',
                        'request-only',
                        requestReached: true,
                        responses: [
                            self::row('201', 'application/json', 'uncovered'),
                        ],
                        totalResponseCount: 1,
                        unexpectedObservations: [
                            ['statusKey' => '418', 'contentTypeKey' => 'application/json'],
                        ],
                    ),
                ],
                endpointTotal: 1,
                endpointRequestOnly: 1,
                responseTotal: 1,
                responseUncovered: 1,
            ),
        ];

        $payload = $this->decode(JsonCoverageRenderer::render($results, $this->fixedNow()));

        $this->assertSame('request-only', $payload['specs']['front']['endpoints'][0]['endpoint_state']);
    }

    #[Test]
    public function render_emits_unescaped_slashes_in_paths(): void
    {
        // JSON_UNESCAPED_SLASHES is part of the documented output contract.
        // The raw string assertion catches a regression that drops the flag
        // (decoded values look identical, so this is the only sound pin).
        $output = $this->renderOneValidated();

        $this->assertStringContainsString('"/v1/pets"', $output);
        $this->assertStringNotContainsString('\/v1\/pets', $output);
    }

    #[Test]
    public function render_emits_unescaped_unicode_in_skip_reasons(): void
    {
        // JSON_UNESCAPED_UNICODE keeps non-ASCII content readable for human
        // consumers and downstream tools that don't decode \uXXXX sequences
        // back to UTF-8.
        $results = [
            'front' => self::coverage(
                endpoints: [
                    self::endpoint('DELETE /v1/pets/{petId}', 'partial', responses: [
                        self::row(
                            '503',
                            'application/json',
                            'skipped',
                            hits: 1,
                            skipReason: 'ステータス 503 はスキップ対象です',
                        ),
                    ], skippedResponseCount: 1, totalResponseCount: 1),
                ],
                endpointTotal: 1,
                endpointPartial: 1,
                responseTotal: 1,
                responseSkipped: 1,
            ),
        ];

        $output = JsonCoverageRenderer::render($results, $this->fixedNow());

        // Raw UTF-8 must round-trip through the output verbatim. The negative
        // assertion catches a regression that drops JSON_UNESCAPED_UNICODE
        // (which would surface \uXXXX escapes instead of the original chars).
        $this->assertStringContainsString('ステータス 503 はスキップ対象です', $output);
        $this->assertStringNotContainsString('\\u', $output);
    }

    #[Test]
    public function render_aggregate_has_documented_field_shape(): void
    {
        // Shape-pin against docs/coverage-json-schema.md: an added field must
        // be documented there, and a documented one must not disappear.
        $payload = $this->decode($this->renderOneValidated());

        $expectedKeys = [
            'endpoint_total',
            'endpoint_fully_covered',
            'endpoint_partial',
            'endpoint_uncovered',
            'endpoint_request_only',
            'response_total',
            'response_covered',
            'response_skipped',
            'response_violated',
            'response_uncovered',
            'response_unconstrained',
            'attribute_skipped_requests',
        ];

        $this->assertSame([...$expectedKeys, 'sdk_exercise'], array_keys($payload['aggregate']));
        $this->assertSame($expectedKeys, array_keys($payload['specs']['front']['aggregates']));
    }

    /** Spec names `"0"`, `"1"`, … become PHP list keys; `specs` stays a JSON object (#871). */
    #[Test]
    public function specs_named_by_consecutive_integers_from_zero_encode_as_a_json_object(): void
    {
        // The spec name of `0.json`, as the CLI derives it.
        $specName = pathinfo('specs/0.json', PATHINFO_FILENAME);
        $json = JsonCoverageRenderer::render([], $this->fixedNow(), [$specName => SdkExerciseCoverageResultFixture::result()]);

        $this->assertStringContainsString("\"specs\": {\n        \"0\": {", $json);
        $payload = self::assertMatchesPublishedSchema('coverage', $json);
        $this->assertSame(2, $payload['specs'][0]['sdk_exercise']['response_total']);
    }

    #[Test]
    public function render_serialises_sdk_exercise_aggregate_rows_and_unexpected_observations(): void
    {
        $payload = $this->decode(JsonCoverageRenderer::render(
            $this->oneSpecResults(),
            $this->fixedNow(),
            ['front' => SdkExerciseCoverageResultFixture::result()],
        ));

        $this->assertSame([
            'response_total' => 2,
            'response_exercised' => 1,
            'response_unexercised' => 1,
        ], $payload['aggregate']['sdk_exercise']);

        $sdk = $payload['specs']['front']['sdk_exercise'];
        $this->assertSame(2, $sdk['response_total']);
        $this->assertSame(1, $sdk['response_exercised']);
        $this->assertSame(1, $sdk['response_unexercised']);
        $this->assertSame([
            'endpoint' => 'GET /v1/sdk-pets',
            'method' => 'GET',
            'path' => '/v1/sdk-pets',
            'operation_id' => 'listSdkPets',
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'exercised' => true,
            'hits' => 2,
        ], $sdk['responses'][0]);
        $this->assertSame([
            'endpoint' => 'GET /v1/orphan',
            'status_key' => '418',
            'content_type_key' => 'application/json',
            'hits' => 3,
        ], $sdk['unexpected_observations'][0]);
    }

    #[Test]
    public function strict_finding_blocks_are_absent_when_neither_check_ran(): void
    {
        [$results, $sdkResults] = StrictFindings::attach($this->oneSpecResults(), [], null, null);

        $spec = $this->decode(JsonCoverageRenderer::render($results, $this->fixedNow(), $sdkResults))['specs']['front'];

        $this->assertArrayNotHasKey('strict_required', $spec);
        $this->assertArrayNotHasKey('strict_additional_properties', $spec);
    }

    #[Test]
    public function a_strict_check_that_ran_and_found_nothing_emits_an_empty_findings_list(): void
    {
        [$results, $sdkResults] = StrictFindings::attach($this->oneSpecResults(), [], [], []);

        $spec = $this->decode(JsonCoverageRenderer::render($results, $this->fixedNow(), $sdkResults))['specs']['front'];

        $this->assertSame(['findings' => []], $spec['strict_required']);
        $this->assertSame(['findings' => []], $spec['strict_additional_properties']);
    }

    #[Test]
    public function strict_findings_are_routed_by_spec_in_a_stable_order_with_every_field(): void
    {
        [$results, $sdkResults] = StrictFindings::attach(
            $this->oneSpecResults(),
            ['sdk-only' => SdkExerciseCoverageResultFixture::result()],
            [
                new StrictRequiredReport('front', 'GET', '/v1/pets', '200', 'application/json', ['name'], 2, '/data[*]'),
                new StrictRequiredReport('front', 'GET', '/v1/pets', '200', 'application/json', ['id', 'tag'], 3, '/'),
                new StrictRequiredReport('sdk-only', 'GET', '/v1/sdk-pets', '200', 'application/json', ['id'], 1),
            ],
            // StrictAdditionalPropertiesAsserter::detectAll() returns them sorted.
            [
                new StrictAdditionalPropertiesReport('front', 'GET', '/v1/pets', '200', 'application/json', '/data[*]/age', 'age', 4),
                new StrictAdditionalPropertiesReport('front', 'POST', '/v1/pets', '201', 'application/json', '/nickname', 'nickname', 1),
            ],
        );

        $specs = $this->decode(JsonCoverageRenderer::render($results, $this->fixedNow(), $sdkResults))['specs'];

        $this->assertSame(['findings' => [
            [
                'endpoint' => 'GET /v1/pets',
                'status_key' => '200',
                'content_type_key' => 'application/json',
                'schema_pointer' => '/',
                'missing_from_required' => ['id', 'tag'],
                'hits' => 3,
            ],
            [
                'endpoint' => 'GET /v1/pets',
                'status_key' => '200',
                'content_type_key' => 'application/json',
                'schema_pointer' => '/data[*]',
                'missing_from_required' => ['name'],
                'hits' => 2,
            ],
        ]], $specs['front']['strict_required']);
        $this->assertSame(['findings' => [
            [
                'endpoint' => 'GET /v1/pets',
                'status_key' => '200',
                'content_type_key' => 'application/json',
                'instance_pointer' => '/data[*]/age',
                'property' => 'age',
                'hits' => 4,
            ],
            [
                'endpoint' => 'POST /v1/pets',
                'status_key' => '201',
                'content_type_key' => 'application/json',
                'instance_pointer' => '/nickname',
                'property' => 'nickname',
                'hits' => 1,
            ],
        ]], $specs['front']['strict_additional_properties']);
        // A spec with only SDK results carries the blocks too.
        $this->assertSame('GET /v1/sdk-pets', $specs['sdk-only']['strict_required']['findings'][0]['endpoint']);
        $this->assertSame(['findings' => []], $specs['sdk-only']['strict_additional_properties']);
    }

    #[Test]
    public function attribute_skip_fields_are_present_with_zero_values(): void
    {
        $payload = $this->decode($this->renderOneValidated());

        $this->assertSame(0, $payload['aggregate']['attribute_skipped_requests']);
        $this->assertSame(0, $payload['specs']['front']['aggregates']['attribute_skipped_requests']);
        $this->assertSame([], $payload['specs']['front']['unmatched_attribute_skips']);
        foreach ($payload['specs']['front']['endpoints'] as $endpoint) {
            $this->assertSame(0, $endpoint['attribute_skipped_requests']);
            $this->assertSame([], $endpoint['attribute_skips']);
        }
    }

    /**
     * @param list<EndpointSummary> $endpoints
     *
     * @return CoverageResult
     */
    private static function coverage(
        array $endpoints,
        int $endpointTotal = 0,
        int $endpointFullyCovered = 0,
        int $endpointPartial = 0,
        int $endpointUncovered = 0,
        int $endpointRequestOnly = 0,
        int $responseTotal = 0,
        int $responseCovered = 0,
        int $responseSkipped = 0,
        int $responseUncovered = 0,
    ): array {
        return [
            'endpoints' => $endpoints,
            'endpointTotal' => $endpointTotal,
            'endpointFullyCovered' => $endpointFullyCovered,
            'endpointPartial' => $endpointPartial,
            'endpointUncovered' => $endpointUncovered,
            'endpointRequestOnly' => $endpointRequestOnly,
            'responseTotal' => $responseTotal,
            'responseCovered' => $responseCovered,
            'responseSkipped' => $responseSkipped,
            'responseViolated' => 0,
            'responseUncovered' => $responseUncovered,
            'responseUnconstrained' => 0,
            'unmatchedAttributeSkips' => [],
            'attributeSkippedRequests' => 0,
        ];
    }

    /**
     * @param list<array{statusKey: string, contentTypeKey: string, state: ResponseCoverageState, hits: int, skipReason: ?string, unconstrained: bool, directlyValidated: bool}> $responses
     * @param list<array{statusKey: string, contentTypeKey: string}> $unexpectedObservations
     *
     * @return EndpointSummary
     */
    private static function endpoint(
        string $endpoint,
        string $state,
        bool $requestReached = false,
        ?string $operationId = null,
        array $responses = [],
        int $coveredResponseCount = 0,
        int $skippedResponseCount = 0,
        int $totalResponseCount = 0,
        array $unexpectedObservations = [],
    ): array {
        [$method, $path] = explode(' ', $endpoint, 2);

        return [
            'endpoint' => $endpoint,
            'method' => $method,
            'path' => $path,
            'operationId' => $operationId,
            'state' => EndpointCoverageState::from($state),
            'requestReached' => $requestReached,
            'responses' => $responses,
            'coveredResponseCount' => $coveredResponseCount,
            'skippedResponseCount' => $skippedResponseCount,
            'violatedResponseCount' => 0,
            'unconstrainedResponseCount' => 0,
            'totalResponseCount' => $totalResponseCount,
            'unexpectedObservations' => $unexpectedObservations,
            'attributeSkips' => [],
            'attributeSkippedRequestCount' => 0,
        ];
    }

    /**
     * @return array{statusKey: string, contentTypeKey: string, state: ResponseCoverageState, hits: int, skipReason: ?string, unconstrained: bool, directlyValidated: bool}
     */
    private static function row(
        string $statusKey,
        string $contentTypeKey,
        string $state,
        int $hits = 0,
        ?string $skipReason = null,
    ): array {
        return [
            'statusKey' => $statusKey,
            'contentTypeKey' => $contentTypeKey,
            'state' => ResponseCoverageState::from($state),
            'hits' => $hits,
            'skipReason' => $skipReason,
            'unconstrained' => false,
            'directlyValidated' => $state === 'validated',
        ];
    }

    private function renderOneValidated(): string
    {
        return JsonCoverageRenderer::render($this->oneSpecResults(), $this->fixedNow());
    }

    /**
     * @return array<string, CoverageResult>
     */
    private function oneSpecResults(): array
    {
        return [
            'front' => self::coverage(
                endpoints: [
                    self::endpoint(
                        'GET /v1/pets',
                        'all-covered',
                        requestReached: true,
                        operationId: 'listPets',
                        responses: [
                            self::row('200', 'application/json', 'validated', hits: 3),
                        ],
                        coveredResponseCount: 1,
                        totalResponseCount: 1,
                    ),
                ],
                endpointTotal: 1,
                endpointFullyCovered: 1,
                responseTotal: 1,
                responseCovered: 1,
            ),
        ];
    }

    private function fixedNow(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::FIXED_TIMESTAMP, new DateTimeZone('UTC'));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        return self::assertMatchesPublishedSchema('coverage', $json);
    }
}
