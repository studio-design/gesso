<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\HtmlCoverageRenderer;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\MarkdownCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function json_decode;
use function substr_count;

/**
 * Issue #776: a response validated only against a schema that accepts every
 * JSON value is covered, and flagged as vacuous.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type ResponseRow from OpenApiCoverageTracker
 */
final class VacuousResponseCoverageTest extends TestCase
{
    private const SPEC = 'vacuous-responses';
    private OpenApiCoverageTracker $tracker;
    private OpenApiResponseValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tracker = new OpenApiCoverageTracker();
        OpenApiCoverageTracker::setCurrent($this->tracker);
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        $this->validator = new OpenApiResponseValidator(strictRequiredTracker: new StrictRequiredTracker());
    }

    protected function tearDown(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function validated_empty_schema_responses_are_reported_vacuous(): void
    {
        $this->validateEveryPlainPath();

        $result = $this->tracker->computeCoverageOn(self::SPEC);

        $this->assertSame([
            'GET /annotated 200 application/json' => true,
            'GET /empty 200 application/json' => true,
            'GET /missing 200 application/json' => true,
            'GET /none 204 *' => false,
            'GET /ref 200 application/json' => true,
            'GET /text 200 text/plain' => false,
            'GET /typed 200 application/json' => false,
            'GET /untyped 200 application/json' => true,
        ], $this->vacuousFlags($result, exclude: 'GET /fallback'));
        $this->assertSame(8, $result['responseCovered']);
        $this->assertSame(5, $result['responseVacuous']);
        foreach ($result['endpoints'] as $endpoint) {
            if ($endpoint['endpoint'] === 'GET /empty') {
                $this->assertSame(1, $endpoint['vacuousResponseCount']);
            }
            if ($endpoint['endpoint'] === 'GET /typed') {
                $this->assertSame(0, $endpoint['vacuousResponseCount']);
            }
        }
    }

    #[Test]
    public function a_range_or_default_row_validated_only_through_another_status_is_not_vacuous(): void
    {
        $this->validator->validate(self::SPEC, 'GET', '/fallback', 200, ['id' => 1], 'application/json');

        $flags = $this->vacuousFlags($this->tracker->computeCoverageOn(self::SPEC), only: 'GET /fallback');

        $this->assertSame([
            'GET /fallback 200 application/json' => false,
            'GET /fallback 2XX application/json' => false,
            'GET /fallback default application/json' => false,
        ], $flags);
        $this->assertSame(ResponseCoverageState::Validated, $this->row('GET /fallback', '2XX')['state']);
    }

    #[Test]
    public function a_response_that_selects_the_range_or_default_row_makes_it_vacuous(): void
    {
        $this->validator->validate(self::SPEC, 'GET', '/fallback', 201, 'anything', 'application/json');
        $this->validator->validate(self::SPEC, 'GET', '/fallback', 404, 'anything', 'application/json');

        $this->assertSame([
            'GET /fallback 200 application/json' => false,
            'GET /fallback 2XX application/json' => true,
            'GET /fallback default application/json' => true,
        ], $this->vacuousFlags($this->tracker->computeCoverageOn(self::SPEC), only: 'GET /fallback'));
    }

    #[Test]
    public function validating_one_key_does_not_flag_an_empty_key_that_differs_only_in_case(): void
    {
        $this->assertTrue($this->validator->validate('vacuous-case-keys', 'GET', '/case', 200, ['id' => 1], 'application/json')->isValid());

        $this->assertSame(
            ['GET /case 200 application/json' => false, 'GET /case 200 Application/JSON' => false],
            $this->vacuousFlags($this->tracker->computeCoverageOn('vacuous-case-keys')),
        );
    }

    #[Test]
    public function an_observation_without_a_content_type_does_not_make_the_json_row_vacuous(): void
    {
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/empty', '200', null, schemaValidated: true);

        $row = $this->row('GET /empty', '200');
        $this->assertSame(ResponseCoverageState::Validated, $row['state']);
        $this->assertFalse($row['vacuous']);
    }

    #[Test]
    public function uncovered_and_skipped_empty_schema_rows_are_not_vacuous(): void
    {
        $this->tracker->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: false, skipReason: 'skip');

        $result = $this->tracker->computeCoverageOn(self::SPEC);

        $this->assertSame(0, $result['responseVacuous']);
        $this->assertFalse($this->row('GET /empty', '200')['vacuous']);
        $this->assertFalse($this->row('GET /missing', '200')['vacuous']);
    }

    #[Test]
    public function a_skip_and_validations_from_two_workers_merge_into_one_vacuous_row_in_either_order(): void
    {
        $first = new OpenApiCoverageTracker();
        $first->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: true);
        $first->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: true);
        $second = new OpenApiCoverageTracker();
        $second->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: false, skipReason: 'skip');
        $second->recordResponseOn(self::SPEC, 'GET', '/empty', '200', 'application/json', schemaValidated: true);

        foreach ([[$first, $second], [$second, $first]] as [$a, $b]) {
            $merged = new OpenApiCoverageTracker();
            $merged->importStateOn($a->exportStateOn());
            $merged->importStateOn($b->exportStateOn());
            $result = $merged->computeCoverageOn(self::SPEC);

            $this->assertSame(1, $result['responseVacuous']);
            $this->assertSame(['GET /empty 200 application/json' => true], $this->vacuousFlags($result, only: 'GET /empty'));
        }
    }

    #[Test]
    public function every_renderer_shows_the_vacuous_rows(): void
    {
        $this->validateEveryPlainPath();
        $results = [self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)];

        $console = ConsoleCoverageRenderer::render($results, ConsoleOutput::ALL);
        $this->assertStringContainsString("        responses: 8/11 covered (72.7%), 0 skipped, 3 uncovered, 5 vacuous\n", $console);
        $this->assertStringContainsString("  ✓ GET /empty  (1/1 responses, 1 vacuous)\n", $console);
        $this->assertStringContainsString("  ✓ GET /typed  (1/1 responses)\n", $console);
        $this->assertStringContainsString("      ✓ 200    application/json                [1] vacuous\n", $console);
        $this->assertStringContainsString(
            'responses 8/11 (72.7%, 3 uncovered, 0 skipped, 5 vacuous)',
            ConsoleCoverageRenderer::render($results, ConsoleOutput::SUMMARY),
        );

        $markdown = MarkdownCoverageRenderer::render($results);
        $this->assertStringContainsString('_responses: 8/11 covered (72.7%) — 0 skipped, 3 uncovered, 5 vacuous, ', $markdown);
        $this->assertStringContainsString('| :white_check_mark: | `GET /empty` | 1/1 (1 vacuous) |', $markdown);
        $this->assertStringContainsString('| :white_check_mark: | `GET /typed` | 1/1 |', $markdown);
        $this->assertStringContainsString('| :white_check_mark: 200 | application/json | validated (1 hits, vacuous) |', $markdown);

        $html = HtmlCoverageRenderer::render($results);
        $this->assertStringContainsString('<tr class="state-validated vacuous"><td>200</td><td>application/json</td><td>validated (vacuous)</td>', $html);
        $this->assertStringContainsString('<tr class="state-validated"><td>200</td><td>application/json</td><td>validated</td>', $html);
        $this->assertStringContainsString(', 5 vacuous</p>', $html);

        /** @var array{aggregate: array<string, mixed>, specs: array<string, array{aggregates: array<string, mixed>, endpoints: list<array<string, mixed>>}>} $json */
        $json = json_decode(JsonCoverageRenderer::render($results), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(5, $json['aggregate']['response_vacuous']);
        $this->assertSame(5, $json['specs'][self::SPEC]['aggregates']['response_vacuous']);
        $endpoints = [];
        foreach ($json['specs'][self::SPEC]['endpoints'] as $endpoint) {
            $endpoints[$endpoint['endpoint']] = $endpoint;
        }
        $this->assertSame(1, $endpoints['GET /empty']['vacuous_response_count']);
        $this->assertTrue($endpoints['GET /empty']['responses'][0]['vacuous']);
        $this->assertSame(0, $endpoints['GET /typed']['vacuous_response_count']);
        $this->assertFalse($endpoints['GET /typed']['responses'][0]['vacuous']);
    }

    #[Test]
    public function renderers_print_no_vacuous_text_when_no_row_is_vacuous(): void
    {
        $this->validator->validate(self::SPEC, 'GET', '/typed', 200, ['id' => 1], 'application/json');
        $results = [self::SPEC => $this->tracker->computeCoverageOn(self::SPEC)];

        foreach ([
            ConsoleCoverageRenderer::render($results, ConsoleOutput::ALL),
            ConsoleCoverageRenderer::render($results, ConsoleOutput::SUMMARY),
            MarkdownCoverageRenderer::render($results),
        ] as $rendered) {
            // The only mention left is the spec name itself.
            $this->assertSame(substr_count($rendered, self::SPEC), substr_count($rendered, 'vacuous'));
        }
        $html = HtmlCoverageRenderer::render($results);
        $this->assertStringNotContainsString(' vacuous"', $html);
        $this->assertStringNotContainsString('(vacuous)', $html);
        $this->assertStringNotContainsString(' vacuous</p>', $html);

        /** @var array{aggregate: array<string, mixed>, specs: array<string, array{aggregates: array<string, mixed>}>} $json */
        $json = json_decode(JsonCoverageRenderer::render($results), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $json['aggregate']['response_vacuous']);
        $this->assertSame(0, $json['specs'][self::SPEC]['aggregates']['response_vacuous']);
    }

    private function validateEveryPlainPath(): void
    {
        foreach (['/empty', '/missing', '/ref', '/untyped', '/annotated', '/typed'] as $path) {
            $this->assertTrue(
                $this->validator->validate(self::SPEC, 'GET', $path, 200, ['id' => 1], 'application/json')->isValid(),
                $path,
            );
        }
        $this->assertTrue($this->validator->validate(self::SPEC, 'GET', '/none', 204, null)->isValid());
        $this->assertTrue($this->validator->validate(self::SPEC, 'GET', '/text', 200, 'hello', 'text/plain')->isValid());
    }

    /**
     * @param CoverageResult $result
     *
     * @return array<string, bool>
     */
    private function vacuousFlags(array $result, ?string $only = null, ?string $exclude = null): array
    {
        $flags = [];
        foreach ($result['endpoints'] as $endpoint) {
            if (($only !== null && $endpoint['endpoint'] !== $only) || $endpoint['endpoint'] === $exclude) {
                continue;
            }
            foreach ($endpoint['responses'] as $row) {
                $flags[$endpoint['endpoint'] . ' ' . $row['statusKey'] . ' ' . $row['contentTypeKey']] = $row['vacuous'];
            }
        }

        return $flags;
    }

    /**
     * @return ResponseRow
     */
    private function row(string $endpointKey, string $statusKey): array
    {
        foreach ($this->tracker->computeCoverageOn(self::SPEC)['endpoints'] as $endpoint) {
            if ($endpoint['endpoint'] !== $endpointKey) {
                continue;
            }
            foreach ($endpoint['responses'] as $row) {
                if ($row['statusKey'] === $statusKey) {
                    return $row;
                }
            }
        }

        $this->fail("No row {$endpointKey} {$statusKey}");
    }
}
