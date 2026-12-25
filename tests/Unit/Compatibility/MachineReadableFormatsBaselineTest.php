<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Compatibility;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesReport;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredReport;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function dirname;
use function file_get_contents;
use function json_decode;
use function json_encode;

/**
 * Consumer-style golden tests for the versioned machine-readable payloads.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 */
final class MachineReadableFormatsBaselineTest extends TestCase
{
    #[Test]
    public function coverage_json_matches_the_v3_fixture(): void
    {
        $this->assertSame($this->fixture('v3-coverage-report.json'), self::renderPinned(self::v3Results()));
    }

    /** Issue #1015: the opt-in `test_index` block. */
    #[Test]
    public function coverage_json_with_a_test_index_matches_the_v3_fixture(): void
    {
        $this->assertSame(
            $this->fixture('v3-coverage-report-test-index.json'),
            self::renderPinned(self::indexedRun()->attachTo(self::v3Results(), 1)),
        );
    }

    /** Issue #1015: the `testIndex` half, and what a merge reads back from it. */
    #[Test]
    public function sidecar_envelope_with_a_test_index_matches_the_v3_fixture(): void
    {
        $envelope = CoverageSidecarEnvelope::build(
            (new OpenApiCoverageTracker())->exportStateOn(),
            null,
            testIndexState: self::indexedRun()->exportStateOn(),
        );
        $fixture = $this->fixture('v3-coverage-sidecar-envelope-test-index.json');

        $this->assertSame($fixture, json_encode($envelope, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($fixture, true, flags: JSON_THROW_ON_ERROR);
        $half = CoverageSidecarEnvelope::parse($decoded)['testIndex'];
        $this->assertNotNull($half);
        $merged = new TestIndexTracker();
        $merged->importStateOn($half);
        $this->assertSame(self::indexedRun()->reportOn('front'), $merged->reportOn('front'));
    }

    #[Test]
    public function sidecar_envelope_matches_the_v2_fixture(): void
    {
        $envelope = $this->buildSidecarEnvelope();

        $this->assertSame(
            $this->fixture('v2-coverage-sidecar-envelope.json'),
            json_encode(
                $envelope,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ) . "\n",
        );
    }

    /**
     * Issue #741: a sidecar from a worker that predates `attributeSkips` (the
     * frozen copy of the earlier writer shape) still imports, and is counted
     * so the merge can call the skip counts a lower bound.
     */
    #[Test]
    public function a_pre_741_sidecar_imports_and_is_counted_as_carrying_no_skip_record(): void
    {
        /** @var array<string, mixed> $fixture */
        $fixture = json_decode(
            $this->fixture('v2-coverage-sidecar-envelope-pre-741.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $tracker = new OpenApiCoverageTracker();

        $tracker->importStateOn(CoverageSidecarEnvelope::parse($fixture)['coverage']);

        $this->assertSame(1, $tracker->importedStatesWithoutAttributeSkips());
        $this->assertArrayHasKey('GET /v1/pets', $tracker->getCoveredOn()['front']);
    }

    #[Test]
    public function v1_9_sidecar_fixture_and_its_bare_coverage_state_are_rejected(): void
    {
        // Issue #505: the v3 wire floor is envelope 10. The 1.9 envelope and
        // the bare coverage state it embeds were 2.x-only inputs.
        /** @var array{coverage: array<string, mixed>} $fixture */
        $fixture = json_decode(
            $this->fixture('v1.9-coverage-sidecar-envelope.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach ([$fixture, $fixture['coverage']] as $payload) {
            try {
                CoverageSidecarEnvelope::parse($payload);
                $this->fail('expected the v1.9 sidecar to be rejected');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Gesso 3 reads envelopeVersion 10 only.', $e->getMessage());
            }
        }
    }

    /** @return array<string, CoverageResult> */
    private static function v3Results(): array
    {
        return [
            'front' => [
                'endpoints' => [
                    [
                        'endpoint' => 'GET /v1/pets',
                        'method' => 'GET',
                        'path' => '/v1/pets',
                        'operationId' => 'listPets',
                        'state' => EndpointCoverageState::Partial,
                        'requestReached' => true,
                        'responses' => [
                            [
                                'statusKey' => '200',
                                'contentTypeKey' => 'application/json',
                                'state' => ResponseCoverageState::Validated,
                                'hits' => 2,
                                'skipReason' => null,
                                'unconstrained' => true,
                                'directlyValidated' => true,
                            ],
                            [
                                'statusKey' => '503',
                                'contentTypeKey' => '*',
                                'state' => ResponseCoverageState::Skipped,
                                'hits' => 1,
                                'skipReason' => 'status 503 matched skip pattern 5\\d\\d',
                                'unconstrained' => false,
                                'directlyValidated' => false,
                            ],
                        ],
                        'coveredResponseCount' => 1,
                        'skippedResponseCount' => 1,
                        'violatedResponseCount' => 0,
                        'unconstrainedResponseCount' => 1,
                        'totalResponseCount' => 2,
                        'unexpectedObservations' => [
                            ['statusKey' => '418', 'contentTypeKey' => 'application/json'],
                        ],
                        'attributeSkips' => [
                            ['reason' => null, 'requests' => 1],
                            ['reason' => 'legacy shape', 'requests' => 2],
                        ],
                        'attributeSkippedRequestCount' => 3,
                    ],
                    [
                        'endpoint' => 'POST /v1/pets',
                        'method' => 'POST',
                        'path' => '/v1/pets',
                        'operationId' => null,
                        'state' => EndpointCoverageState::RequestOnly,
                        'requestReached' => true,
                        'responses' => [
                            [
                                'statusKey' => '201',
                                'contentTypeKey' => 'application/json',
                                'state' => ResponseCoverageState::Uncovered,
                                'hits' => 0,
                                'skipReason' => null,
                                'unconstrained' => false,
                                'directlyValidated' => false,
                            ],
                        ],
                        'coveredResponseCount' => 0,
                        'skippedResponseCount' => 0,
                        'violatedResponseCount' => 0,
                        'unconstrainedResponseCount' => 0,
                        'totalResponseCount' => 1,
                        'unexpectedObservations' => [],
                        'attributeSkips' => [],
                        'attributeSkippedRequestCount' => 0,
                    ],
                ],
                'endpointTotal' => 2,
                'endpointFullyCovered' => 0,
                'endpointPartial' => 1,
                'endpointUncovered' => 0,
                'endpointRequestOnly' => 1,
                'responseTotal' => 3,
                'responseCovered' => 1,
                'responseSkipped' => 1,
                'responseViolated' => 0,
                'responseUncovered' => 1,
                'responseUnconstrained' => 1,
                'unmatchedAttributeSkips' => [['reason' => 'OAuth callback', 'requests' => 1]],
                'attributeSkippedRequests' => 4,
                'strictRequired' => [
                    new StrictRequiredReport('front', 'GET', '/v1/pets', '200', 'application/json', ['id', 'name'], 2, '[*]'),
                ],
                'strictAdditionalProperties' => [
                    new StrictAdditionalPropertiesReport('front', 'GET', '/v1/pets', '200', 'application/json', '[*]/nickname', 'nickname', 2),
                ],
            ],
        ];
    }

    private static function indexedRun(): TestIndexTracker
    {
        $tracker = new TestIndexTracker();
        $tracker->enterTest('App\\Tests\\PetTest', 'test_lists_pets', true);
        $tracker->recordOn('front', 'GET', '/v1/pets', '200', 'application/json');
        $tracker->enterTest('App\\Tests\\AdminTest', 'test_lists_pets_as_admin', false);
        $tracker->recordOn('front', 'GET', '/v1/pets', '200', 'application/json');
        $tracker->leaveTest();
        $tracker->recordOn('front', 'GET', '/v1/pets', '200', 'application/json');

        return $tracker;
    }

    /** @param array<string, CoverageResult> $results */
    private static function renderPinned(array $results): string
    {
        $rendered = JsonCoverageRenderer::render(
            $results,
            new DateTimeImmutable('2026-07-14T00:00:00+00:00'),
        );
        /** @var array<string, mixed> $payload */
        $payload = json_decode($rendered, true, flags: JSON_THROW_ON_ERROR);
        /** @var array{name: string, version: string} $tool */
        $tool = $payload['tool'];
        $tool['version'] = '<runtime-version>';
        $payload['tool'] = $tool;

        return json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n";
    }

    /** @return array<string, mixed> */
    private function buildSidecarEnvelope(): array
    {
        $coverage = new OpenApiCoverageTracker();
        $coverage->recordRequestOn('front', 'GET', '/v1/pets');
        $coverage->recordResponseOn(
            'front',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        $coverage->recordResponseOn(
            'front',
            'GET',
            '/v1/pets',
            '503',
            null,
            schemaValidated: false,
            skipReason: 'status 503 matched skip pattern 5\\d\\d',
        );
        $coverage->recordAttributeSkipOn('front', 'GET', '/v1/pets', '');
        $coverage->recordAttributeSkipOn('front', 'GET', '/v1/pets', 'legacy shape');
        $coverage->recordAttributeSkipOn('front', null, null, 'OAuth callback');

        $strictRequired = new StrictRequiredTracker();
        $strictRequired->recordOn('front', 'GET', '/v1/pets', '200', 'application/json', [
            '/' => ['data', 'meta'],
            '/data' => ['id', 'name'],
        ]);
        $strictRequired->recordOn('front', 'GET', '/v1/pets', '200', 'application/json', [
            '/' => ['data'],
            '/data' => ['extra', 'id', 'name'],
        ]);

        // Every half the production worker writes outside a baseline
        // generation run, so the fixture pins the full current writer shape.
        return CoverageSidecarEnvelope::build(
            $coverage->exportStateOn(),
            $strictRequired->exportStateOn(),
            strictAdditionalPropertiesState: (new StrictAdditionalPropertiesTracker())->exportStateOn(),
            sdkExerciseState: (new SdkExerciseCoverageTracker())->exportStateOn(),
            deprecationsState: ['version' => 1, 'deprecations' => []],
        );
    }

    private function fixture(string $name): string
    {
        $path = dirname(__DIR__, 2) . '/fixtures/compatibility/' . $name;
        $contents = file_get_contents($path);

        $this->assertIsString($contents, "Unable to read {$path}");

        return $contents;
    }
}
