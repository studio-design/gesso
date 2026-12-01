<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Response;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Response\ResponseSchemaResolutionOutcome;
use Studio\Gesso\Validation\Response\ResponseSchemaResolver;

use function bin2hex;
use function file_put_contents;
use function json_encode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

class ResponseSchemaResolverTargetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, OpenApiPathItem, string}>
     */
    public static function provideAn_undeclared_target_is_path_not_found_naming_the_missing_partCases(): iterable
    {
        yield 'webhook' => ['webhooks-callbacks-3.1', OpenApiPathItem::webhook('nope'), "Webhook 'nope' is not declared in 'webhooks-callbacks-3.1' spec. Declared webhooks: newPet, petDeleted, refWebhook, default, x-internal, withPathParameter, nested."];
        yield 'parent path' => ['webhooks-callbacks-3.1', OpenApiPathItem::callback('POST', '/nope', 'onData', 'e'), "Callback parent path '/nope' is not declared in 'webhooks-callbacks-3.1' spec"];
        yield 'parent operation' => ['webhooks-callbacks-3.1', OpenApiPathItem::callback('GET', '/subscribe', 'onData', 'e'), "Callback parent operation GET /subscribe is not declared in 'webhooks-callbacks-3.1' spec. Defined methods: POST."];
        yield 'callback' => ['webhooks-callbacks-3.1', OpenApiPathItem::callback('POST', '/subscribe', 'nope', 'e'), "Callback 'nope' is not declared on POST /subscribe in 'webhooks-callbacks-3.1' spec. Declared callbacks: onData, onRef."];
        yield 'expression' => ['webhooks-callbacks-3.1', OpenApiPathItem::callback('POST', '/subscribe', 'onData', 'x-note'), "Callback 'onData' on POST /subscribe does not declare expression 'x-note' in 'webhooks-callbacks-3.1' spec. Declared expressions: {\$request.query.callbackUrl}/data, {\$request.query.callbackUrl}/status."];
        yield 'webhooks in 3.0' => ['callbacks-3.0', OpenApiPathItem::webhook('stray'), 'webhooks need OpenAPI 3.1+'];
    }

    /**
     * @return iterable<string, array{string, OpenApiPathItem, string}>
     */
    public static function provideA_target_under_a_malformed_node_is_a_malformed_specCases(): iterable
    {
        yield 'webhooks list' => ['webhooks-list-malformed', OpenApiPathItem::webhook('0'), "Malformed 'webhooks' for POST #/webhooks/0"];
        yield 'scalar webhook path item' => ['webhooks-callbacks-malformed', OpenApiPathItem::webhook('scalarItem'), "Malformed 'webhooks[\"scalarItem\"]' for POST #/webhooks/scalarItem in 'webhooks-callbacks-malformed' spec: expected object, got string."];
        yield 'scalar operation' => ['webhooks-callbacks-malformed', OpenApiPathItem::webhook('scalarOperation'), "Malformed 'webhooks[\"scalarOperation\"].post' for POST #/webhooks/scalarOperation"];
        yield 'scalar callback map' => ['webhooks-callbacks-malformed', OpenApiPathItem::callback('POST', '/scalar-callbacks', 'onEvent', 'e'), "Malformed 'paths[\"/scalar-callbacks\"].post.callbacks' for POST"];
        yield 'scalar callback object' => ['webhooks-callbacks-malformed', OpenApiPathItem::callback('POST', '/scalar-callback', 'onEvent', 'e'), "Malformed 'paths[\"/scalar-callback\"].post.callbacks[\"onEvent\"]' for POST"];
        yield 'scalar expression entry' => ['webhooks-callbacks-malformed', OpenApiPathItem::callback('POST', '/scalar-expression', 'onEvent', '{$request.body#/url}'), "Malformed 'paths[\"/scalar-expression\"].post.callbacks[\"onEvent\"][\"{\$request.body#/url}\"]' for POST"];
    }

    #[Test]
    public function a_webhook_resolves_to_its_operation_with_the_address_as_matched_path(): void
    {
        $resolution = (new ResponseSchemaResolver())->resolveOperation('webhooks-callbacks-3.1', 'POST', '/hooks/anything', OpenApiPathItem::webhook('newPet'));

        $this->assertSame(ResponseSchemaResolutionOutcome::Resolved, $resolution->outcome);
        $this->assertSame('#/webhooks/newPet', $resolution->matchedPath);
        $this->assertSame([], $resolution->pathVariables);
        $this->assertNotNull($resolution->responses);
        $this->assertArrayHasKey('default', $resolution->responses);
    }

    #[Test]
    public function a_callback_resolves_and_the_request_path_is_not_matched(): void
    {
        $target = OpenApiPathItem::callback('post', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');
        $resolution = (new ResponseSchemaResolver())->resolve('webhooks-callbacks-3.1', 'POST', '/not/in/the/spec', 200, 'application/json', $target);

        $this->assertSame(ResponseSchemaResolutionOutcome::Resolved, $resolution->outcome);
        $this->assertSame($target->address(), $resolution->matchedPath);
    }

    #[Test]
    public function a_custom_method_parent_resolves_in_openapi_3_2(): void
    {
        $target = OpenApiPathItem::callback('COPY', '/files', 'onCopied', '{$request.header.X-Callback}');
        $resolution = (new ResponseSchemaResolver())->locateOperation('webhooks-callbacks-3.2', 'POST', '/', $target);

        $this->assertSame(ResponseSchemaResolutionOutcome::Resolved, $resolution->outcome);
    }

    #[Test]
    #[DataProvider('provideAn_undeclared_target_is_path_not_found_naming_the_missing_partCases')]
    public function an_undeclared_target_is_path_not_found_naming_the_missing_part(string $spec, OpenApiPathItem $target, string $expected): void
    {
        $resolution = (new ResponseSchemaResolver())->locateOperation($spec, 'POST', '/', $target);

        $this->assertSame(ResponseSchemaResolutionOutcome::PathNotFound, $resolution->outcome);
        $this->assertStringContainsString($expected, (string) $resolution->message);
    }

    #[Test]
    #[DataProvider('provideA_target_under_a_malformed_node_is_a_malformed_specCases')]
    public function a_target_under_a_malformed_node_is_a_malformed_spec(string $spec, OpenApiPathItem $target, string $expected): void
    {
        $resolution = (new ResponseSchemaResolver())->locateOperation($spec, 'POST', '/', $target);

        $this->assertSame(ResponseSchemaResolutionOutcome::MalformedSpec, $resolution->outcome);
        $this->assertStringContainsString($expected, (string) $resolution->message);
    }

    #[Test]
    public function a_reconfigured_spec_does_not_resolve_webhooks_of_the_previous_one(): void
    {
        $before = $this->specDirectory(['gone' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]]]);
        $after = $this->specDirectory(['kept' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]]]);
        $resolver = new ResponseSchemaResolver();

        try {
            OpenApiSpecLoader::configure($before);
            $this->assertSame(ResponseSchemaResolutionOutcome::Resolved, $resolver->locateOperation('hooks', 'POST', '/', OpenApiPathItem::webhook('gone'))->outcome);

            OpenApiSpecLoader::configure($after);
            $this->assertSame(ResponseSchemaResolutionOutcome::PathNotFound, $resolver->locateOperation('hooks', 'POST', '/', OpenApiPathItem::webhook('gone'))->outcome);
            $this->assertSame(ResponseSchemaResolutionOutcome::Resolved, $resolver->locateOperation('hooks', 'POST', '/', OpenApiPathItem::webhook('kept'))->outcome);
        } finally {
            foreach ([$before, $after] as $directory) {
                unlink($directory . '/hooks.json');
                rmdir($directory);
            }
        }
    }

    #[Test]
    public function a_missing_child_method_lists_the_target_path_item_methods(): void
    {
        $resolution = (new ResponseSchemaResolver())->locateOperation('webhooks-callbacks-3.1', 'GET', '/', OpenApiPathItem::webhook('newPet'));

        $this->assertSame(ResponseSchemaResolutionOutcome::MethodNotDefined, $resolution->outcome);
        $this->assertSame(
            "Method GET not defined for path #/webhooks/newPet in 'webhooks-callbacks-3.1' spec. Defined methods: POST.",
            $resolution->message,
        );
    }

    /**
     * @param array<string, mixed> $webhooks
     */
    private function specDirectory(array $webhooks): string
    {
        $directory = sys_get_temp_dir() . '/gesso-targets-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/hooks.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Hooks', 'version' => '1'],
            'webhooks' => $webhooks,
        ], JSON_THROW_ON_ERROR));

        return $directory;
    }
}
