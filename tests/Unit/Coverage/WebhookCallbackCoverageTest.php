<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\CoverageBaselineEvaluator;
use Studio\Gesso\Baseline\CoverageBaselineFile;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\CoverageThresholdEvaluator;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\HtmlCoverageRenderer;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\JUnitCoverageRenderer;
use Studio\Gesso\Coverage\MarkdownCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_column;
use function implode;
use function restore_error_handler;
use function set_error_handler;

/**
 * Issue #775: webhook and callback operations are coverage rows keyed by
 * their {@see OpenApiPathItem::address()}.
 */
final class WebhookCallbackCoverageTest extends TestCase
{
    private const SPEC = 'webhooks-callbacks-3.1';
    private const ON_DATA = '#/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1data';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function webhook_and_callback_operations_are_listed_under_their_address(): void
    {
        $endpoints = array_column(OpenApiCoverageTracker::current()->computeCoverageOn(self::SPEC)['endpoints'], 'endpoint');

        // `x-internal` is a webhook name, not an extension; the `x-note`
        // callback key and the nested callback under `nested` are not rows;
        // `refWebhook` and `onRef` are reached through `$ref`.
        $this->assertSame([
            'POST ' . self::ON_DATA,
            'POST #/paths/~1subscribe/post/callbacks/onRef/{$request.body#~1url}',
            'POST #/webhooks/default',
            'POST #/webhooks/nested',
            'POST #/webhooks/newPet',
            'POST #/webhooks/petDeleted',
            'POST #/webhooks/refWebhook',
            'POST #/webhooks/withPathParameter',
            'POST #/webhooks/x-internal',
            'POST /subscribe',
            'PUT #/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1status',
        ], $endpoints);
    }

    #[Test]
    public function a_validated_receiving_exchange_covers_the_row_once(): void
    {
        $target = OpenApiPathItem::webhook('newPet');
        (new OpenApiRequestValidator())->validate(self::SPEC, 'POST', '/hook', ['X-Signature' => 'sha256=a', 'X-Api-Key' => 'k'], [], DecodedBody::present(['id' => 1, 'name' => 'Rex']), 'application/json', target: $target);
        (new OpenApiResponseValidator(new StrictRequiredTracker()))->validate(self::SPEC, 'POST', '/hook', 200, DecodedBody::present(['received' => true]), 'application/json', ['X-Ack' => '1'], $target);

        $endpoint = $this->endpoint(self::SPEC, 'POST #/webhooks/newPet');
        $this->assertSame('#/webhooks/newPet', $endpoint['path']);
        $this->assertSame(EndpointCoverageState::AllCovered, $endpoint['state']);
        $this->assertSame(ResponseCoverageState::Validated, $endpoint['responses'][0]['state']);
        $this->assertSame(1, $endpoint['responses'][0]['hits']);
    }

    #[Test]
    public function a_request_only_exchange_reaches_the_row_without_covering_it(): void
    {
        (new OpenApiRequestValidator())->validate(self::SPEC, 'POST', '/hook', [], [], DecodedBody::present(['id' => 1, 'name' => 'a']), 'application/json', target: OpenApiPathItem::webhook('default'));

        $endpoint = $this->endpoint(self::SPEC, 'POST #/webhooks/default');
        $this->assertSame(EndpointCoverageState::RequestOnly, $endpoint['state']);
        $this->assertSame(0, $endpoint['coveredResponseCount']);
    }

    #[Test]
    public function the_same_receiving_url_splits_by_target(): void
    {
        $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
        $validator->validate(self::SPEC, 'POST', '/hook', 200, DecodedBody::absent(), null, [], OpenApiPathItem::webhook('default'));
        $validator->validate(self::SPEC, 'POST', '/hook', 200, DecodedBody::present(['ack' => true]), 'application/json', [], OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data'));

        $this->assertSame(1, $this->endpoint(self::SPEC, 'POST #/webhooks/default')['responses'][0]['hits']);
        $this->assertSame(1, $this->endpoint(self::SPEC, 'POST ' . self::ON_DATA)['responses'][0]['hits']);
        $this->assertSame(0, $this->endpoint(self::SPEC, 'POST #/webhooks/x-internal')['responses'][0]['hits']);
    }

    #[Test]
    public function an_openapi_3_0_document_lists_callbacks_but_not_webhooks(): void
    {
        $this->assertSame([
            'POST #/paths/~1subscribe/post/callbacks/onEvent/{$request.body#~1callbackUrl}',
            'POST /subscribe',
        ], array_column(OpenApiCoverageTracker::current()->computeCoverageOn('callbacks-3.0')['endpoints'], 'endpoint'));
    }

    #[Test]
    public function a_callback_on_a_custom_method_keeps_its_spelling(): void
    {
        $this->assertSame([
            'COPY /files',
            'POST #/paths/~1files/additionalOperations/COPY/callbacks/onCopied/{$request.header.X-Callback}',
        ], array_column(OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-callbacks-3.2')['endpoints'], 'endpoint'));
    }

    #[Test]
    public function a_webhook_only_document_lists_its_webhooks(): void
    {
        $this->assertSame(
            ['POST #/webhooks/ping'],
            array_column(OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-only-3.1')['endpoints'], 'endpoint'),
        );
    }

    #[Test]
    public function malformed_webhook_and_callback_nodes_are_announced_and_omitted(): void
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $result = OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-callbacks-malformed');
        } finally {
            restore_error_handler();
        }

        $this->assertSame([
            'POST /scalar-callback',
            'POST /scalar-callbacks',
            'POST /scalar-expression',
        ], array_column($result['endpoints'], 'endpoint'));
        $joined = implode("\n", $warnings);
        foreach (['webhooks["scalarItem"]', 'paths["/scalar-callbacks"].post.callbacks', 'paths["/scalar-callback"].post.callbacks["onEvent"]', 'callbacks["onEvent"]["{$request.body#/url}"]', 'POST #/webhooks/scalarOperation'] as $needle) {
            $this->assertStringContainsString($needle, $joined);
        }
    }

    #[Test]
    public function an_operation_without_responses_never_counts_as_fully_covered(): void
    {
        (new OpenApiRequestValidator())->validate(self::SPEC, 'POST', '/hook', [], [], DecodedBody::present(['id' => 1]), 'application/json', target: OpenApiPathItem::webhook('petDeleted'));
        $results = [self::SPEC => OpenApiCoverageTracker::current()->computeCoverageOn(self::SPEC)];

        $endpoint = $this->endpoint(self::SPEC, 'POST #/webhooks/petDeleted');
        $this->assertSame(EndpointCoverageState::RequestOnly, $endpoint['state']);
        $this->assertSame(0, $endpoint['totalResponseCount']);
        $this->assertFalse(CoverageThresholdEvaluator::evaluate($results, [], 100.0, null, null, null, false)['passed']);
        // No response row, so nothing for the coverage baseline to list.
        foreach (CoverageBaselineEvaluator::collect($results)->sorted() as $entry) {
            $this->assertNotSame('#/webhooks/petDeleted', $entry->path);
        }
    }

    #[Test]
    public function the_coverage_baseline_round_trips_address_rows(): void
    {
        $results = [self::SPEC => OpenApiCoverageTracker::current()->computeCoverageOn(self::SPEC)];
        $baseline = CoverageBaselineFile::parse(CoverageBaselineFile::render(CoverageBaselineEvaluator::collect($results)));

        $this->assertSame([], CoverageBaselineEvaluator::evaluate($baseline, $results)['regressions']);
        $this->assertContains('#/webhooks/newPet', array_column($baseline->sorted(), 'path'));
    }

    #[Test]
    public function two_workers_covering_the_same_target_sum_their_hits(): void
    {
        $target = OpenApiPathItem::webhook('default');
        $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
        $states = [];
        for ($worker = 0; $worker < 2; $worker++) {
            OpenApiCoverageTracker::current()->resetOn();
            $validator->validate(self::SPEC, 'POST', '/hook', 200, DecodedBody::absent(), null, [], $target);
            $states[] = OpenApiCoverageTracker::current()->exportStateOn();
        }

        OpenApiCoverageTracker::current()->resetOn();
        foreach ($states as $state) {
            OpenApiCoverageTracker::current()->importStateOn($state);
        }

        $this->assertSame(2, $this->endpoint(self::SPEC, 'POST #/webhooks/default')['responses'][0]['hits']);
    }

    #[Test]
    public function every_renderer_prints_the_address_and_markdown_escapes_it(): void
    {
        $results = ['webhooks-pipe-3.1' => OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-pipe-3.1')];

        $this->assertStringContainsString('#/webhooks/a|b', ConsoleCoverageRenderer::render($results));
        $this->assertStringContainsString('#/webhooks/a|b', JsonCoverageRenderer::render($results));
        $this->assertStringContainsString('#/webhooks/a|b', HtmlCoverageRenderer::render($results));
        $this->assertStringContainsString('#/webhooks/a|b', JUnitCoverageRenderer::render($results));
        $markdown = MarkdownCoverageRenderer::render($results);
        $this->assertStringContainsString('| `POST #/webhooks/a\|b` |', $markdown);
        $this->assertStringNotContainsString('| `POST #/webhooks/a|b` |', $markdown);
    }

    /**
     * @return array<string, mixed>
     */
    private function endpoint(string $specName, string $endpointKey): array
    {
        foreach (OpenApiCoverageTracker::current()->computeCoverageOn($specName)['endpoints'] as $endpoint) {
            if ($endpoint['endpoint'] === $endpointKey) {
                return $endpoint;
            }
        }

        $this->fail("No coverage row {$endpointKey} in {$specName}");
    }
}
