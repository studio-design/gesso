<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Spec\OpenApiPathItems;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_keys;

class OpenApiPathItemsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function enumerates_webhooks_and_callback_expressions(): void
    {
        $items = OpenApiPathItems::of(OpenApiSpecLoader::load('webhooks-callbacks-3.1'));

        $this->assertSame([
            '#/webhooks/newPet',
            '#/webhooks/petDeleted',
            '#/webhooks/refWebhook',
            '#/webhooks/default',
            '#/webhooks/x-internal',
            '#/webhooks/withPathParameter',
            '#/webhooks/nested',
            '#/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1data',
            '#/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1status',
            '#/paths/~1subscribe/post/callbacks/onRef/{$request.body#~1url}',
        ], array_keys($items->entries));
        $this->assertSame([], $items->defects);
        $this->assertSame('webhooks["newPet"]', $items->entries['#/webhooks/newPet']['label']);
        $this->assertSame(
            'paths["/subscribe"].post.callbacks["onData"]["{$request.query.callbackUrl}/data"]',
            $items->entries['#/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1data']['label'],
        );
        // $ref Path Items and callbacks arrive resolved.
        $this->assertArrayHasKey('post', $items->entries['#/webhooks/refWebhook']['pathItem']);
    }

    #[Test]
    public function webhooks_are_ignored_in_openapi_3_0_but_callbacks_are_not(): void
    {
        $items = OpenApiPathItems::of(OpenApiSpecLoader::load('callbacks-3.0'));

        $this->assertSame(['#/paths/~1subscribe/post/callbacks/onEvent/{$request.body#~1callbackUrl}'], array_keys($items->entries));
    }

    #[Test]
    public function a_callback_on_a_custom_method_is_addressed_through_additional_operations(): void
    {
        $items = OpenApiPathItems::of(OpenApiSpecLoader::load('webhooks-callbacks-3.2'));

        $this->assertSame(['#/paths/~1files/additionalOperations/COPY/callbacks/onCopied/{$request.header.X-Callback}'], array_keys($items->entries));
    }

    #[Test]
    public function malformed_nodes_are_defects_keyed_by_their_own_address(): void
    {
        $items = OpenApiPathItems::of(OpenApiSpecLoader::load('webhooks-callbacks-malformed'));

        $this->assertSame([
            '#/webhooks/scalarItem',
            '#/paths/~1scalar-callbacks/post/callbacks',
            '#/paths/~1scalar-callback/post/callbacks/onEvent',
            '#/paths/~1scalar-expression/post/callbacks/onEvent/{$request.body#~1url}',
        ], array_keys($items->defects));
        // A scalar operation is the resolver's to report; the Path Item is sound.
        $this->assertSame(['#/webhooks/scalarOperation'], array_keys($items->entries));
    }

    #[Test]
    public function paths_extensions_are_not_path_items_but_webhook_names_are_never_filtered(): void
    {
        $items = OpenApiPathItems::of([
            'openapi' => '3.1.0',
            'paths' => ['x-metadata' => ['post' => ['callbacks' => 'disabled']]],
            'webhooks' => ['x-internal' => ['post' => []]],
        ]);

        $this->assertSame([], $items->defects);
        $this->assertSame(['#/webhooks/x-internal'], array_keys($items->entries));
    }

    #[Test]
    public function webhooks_declared_as_a_list_are_one_defect(): void
    {
        $items = OpenApiPathItems::of(OpenApiSpecLoader::load('webhooks-list-malformed'));

        $this->assertSame(['#/webhooks'], array_keys($items->defects));
        $this->assertSame([], $items->entries);
    }
}
