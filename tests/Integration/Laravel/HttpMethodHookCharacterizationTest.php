<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionNamedType;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\Tests\Helpers\ValidatesOpenApiSchemaTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Characterization (#880, design §7.4): what the eight `?HttpMethod` hook
 * points of `ValidatesOpenApiSchema` accept and do today. The five public or
 * protected ones are overridden here by a subclass of a class that uses the
 * trait, so this file stops loading if a signature changes; the three
 * private ones are read by reflection. #886 (A5e) validates HEAD, OPTIONS
 * and TRACE through a new private path and flips the cases marked for it;
 * every signature case stays.
 */
final class HttpMethodHookCharacterizationTest extends ValidatesOpenApiSchemaTestCase
{
    /** @var list<string> hook name and the method it received */
    private array $hookCalls = [];

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideEach_hook_point_takes_a_nullable_http_methodCases(): iterable
    {
        yield 'runOpenApiResponseAssertion' => ['runOpenApiResponseAssertion', 'public', true];
        yield 'runOpenApiRequestAssertion' => ['runOpenApiRequestAssertion', 'public', true];
        yield 'assertOpenApiResponse' => ['assertOpenApiResponse', 'public', true];
        yield 'maybeAutoValidateOpenApiRequest' => ['maybeAutoValidateOpenApiRequest', 'protected', true];
        yield 'maybeAutoAssertOpenApiSchema' => ['maybeAutoAssertOpenApiSchema', 'protected', true];
        yield 'validateOpenApiTargetDispatch' => ['validateOpenApiTargetDispatch', 'private', false];
        yield 'validateOpenApiResponse' => ['validateOpenApiResponse', 'private', true];
        yield 'noteSkippedByAttribute' => ['noteSkippedByAttribute', 'private', false];
    }

    /**
     * #886 (A5e): HEAD, OPTIONS and TRACE reach the hooks as `null` and are
     * then validated against their own operation.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideA_head_options_or_trace_request_with_an_invalid_documented_parameter_failsCases(): iterable
    {
        yield 'HEAD' => ['HEAD'];
        yield 'OPTIONS' => ['OPTIONS'];
        yield 'TRACE' => ['TRACE'];
    }

    /**
     * @param TestResponse<Response> $response
     * @param string[] $extraSkipResponseCodes
     */
    public function runOpenApiResponseAssertion(
        TestResponse $response,
        ?string $spec = null,
        ?HttpMethod $method = null,
        ?string $path = null,
        array $extraSkipResponseCodes = [],
    ): void {
        $this->recordHook(__FUNCTION__, $method);
        parent::runOpenApiResponseAssertion($response, $spec, $method, $path, $extraSkipResponseCodes);
    }

    public function runOpenApiRequestAssertion(
        Request $request,
        ?string $spec = null,
        ?HttpMethod $method = null,
        ?string $path = null,
    ): void {
        $this->recordHook(__FUNCTION__, $method);
        parent::runOpenApiRequestAssertion($request, $spec, $method, $path);
    }

    /** @param TestResponse<Response> $response */
    public function assertOpenApiResponse(
        TestResponse $response,
        ?HttpMethod $method = null,
        ?string $path = null,
    ): void {
        $this->recordHook(__FUNCTION__, $method);
        parent::assertOpenApiResponse($response, $method, $path);
    }

    /**
     * Kept by #886 (C3: every hook signature and the meaning of `null` stay).
     */
    #[Test]
    #[DataProvider('provideEach_hook_point_takes_a_nullable_http_methodCases')]
    public function each_hook_point_takes_a_nullable_http_method(string $name, string $visibility, bool $defaultsToNull): void
    {
        $method = new ReflectionMethod(ValidatesOpenApiSchemaTestCase::class, $name);
        $parameter = null;
        foreach ($method->getParameters() as $candidate) {
            if ($candidate->getName() === 'method') {
                $parameter = $candidate;
            }
        }

        $this->assertNotNull($parameter, $name . ' has a $method parameter');
        $type = $parameter->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertSame(HttpMethod::class, $type->getName());
        $this->assertTrue($type->allowsNull());
        $this->assertSame($defaultsToNull, $parameter->isDefaultValueAvailable());
        if ($defaultsToNull) {
            $this->assertNull($parameter->getDefaultValue());
        }
        $this->assertSame($visibility, match (true) {
            $method->isPublic() => 'public',
            $method->isProtected() => 'protected',
            default => 'private',
        });
    }

    /**
     * Kept by #886: a method in {@see HttpMethod} reaches the hooks as itself.
     */
    #[Test]
    public function a_get_dispatch_reaches_the_automatic_hooks_as_get(): void
    {
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->get('/v1/pets/search?limit=5')->assertOk();

        $this->assertSame(
            ['maybeAutoValidateOpenApiRequest:GET', 'maybeAutoAssertOpenApiSchema:GET'],
            $this->hookCalls,
        );
        $this->assertArrayHasKey('GET /v1/pets/search', OpenApiCoverageTracker::current()->getCoveredOn()['petstore-3.0'] ?? []);
    }

    /**
     * Kept by #886: HEAD still reaches the hooks as `null` (C3 keeps the
     * meaning of `null`); the new private path runs after them.
     */
    #[Test]
    public function a_head_dispatch_reaches_the_automatic_hooks_as_null(): void
    {
        config()->set('gesso.spec.default', 'head-options-trace');
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->call('HEAD', '/v1/probe?limit=5')->assertOk();

        $this->assertSame(
            ['maybeAutoValidateOpenApiRequest:null', 'maybeAutoAssertOpenApiSchema:null'],
            $this->hookCalls,
        );
    }

    /**
     * Flipped by #886: the request side validates HEAD under the raw dispatch
     * method, as the response side already does, so a path that documents
     * only `get` fails GSO102 before the response hook runs.
     */
    #[Test]
    public function a_head_request_on_a_get_only_path_fails_as_an_undocumented_method(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);

        $message = $this->failureOf(fn() => $this->call('HEAD', '/v1/pets/search?limit=5'));

        $this->assertStringContainsString('[GSO102]', $message);
        $this->assertStringContainsString('HEAD /v1/pets/search', $message);
        $this->assertSame(['maybeAutoValidateOpenApiRequest:null'], $this->hookCalls);
    }

    #[Test]
    #[DataProvider('provideA_head_options_or_trace_request_with_an_invalid_documented_parameter_failsCases')]
    public function a_head_options_or_trace_request_with_an_invalid_documented_parameter_fails(string $method): void
    {
        config()->set('gesso.spec.default', 'head-options-trace');
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->call($method, '/v1/probe?limit=5')->assertOk();
        $message = $this->failureOf(fn() => $this->call($method, '/v1/probe?limit=0'));

        $this->assertStringContainsString($method . ' /v1/probe', $message);
        $this->assertStringContainsString('limit', $message);
        $this->assertSame(
            ['maybeAutoValidateOpenApiRequest:null', 'maybeAutoAssertOpenApiSchema:null', 'maybeAutoValidateOpenApiRequest:null'],
            $this->hookCalls,
        );
    }

    #[Test]
    public function expect_invalid_request_holds_for_an_invalid_head_request(): void
    {
        config()->set('gesso.spec.default', 'head-options-trace');

        $this->expectInvalidRequest()->call('HEAD', '/v1/probe?limit=0')->assertOk();

        $message = $this->failureOf(fn() => $this->expectInvalidRequest()->call('HEAD', '/v1/probe?limit=5'));
        $this->assertStringContainsString('/v1/probe', $message);
        $this->assertStringContainsString('matched', $message);
    }

    /**
     * Kept by #886: Symfony upper-cases the dispatch method, so a lower-case
     * custom verb is `PURGE` here and the request side stays silent.
     */
    #[Test]
    public function a_lower_case_custom_verb_skips_the_request_side(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->call('purge', '/v1/pets/search?limit=0')->assertOk();

        $this->assertSame(
            ['maybeAutoValidateOpenApiRequest:null', 'maybeAutoAssertOpenApiSchema:null'],
            $this->hookCalls,
        );
        $this->assertSame([], OpenApiCoverageTracker::current()->getCoveredOn());
    }

    /**
     * Pinned for #886: the response side is not silent. With a `null`
     * method it validates under the raw dispatch method, and a path that
     * documents only `get` fails GSO201. #886 states whether it keeps this.
     */
    #[Test]
    public function a_head_response_on_a_get_only_path_fails_as_an_undocumented_method(): void
    {
        config()->set('gesso.laravel.auto_assert', true);

        $message = $this->failureOf(fn() => $this->call('HEAD', '/v1/pets/search?limit=5'));

        $this->assertUndocumentedMethod('HEAD', $message);
        $this->assertSame(
            ['maybeAutoValidateOpenApiRequest:null', 'maybeAutoAssertOpenApiSchema:null'],
            $this->hookCalls,
        );
    }

    /**
     * Kept by #886: a verb outside HEAD, OPTIONS and TRACE behaves as today
     * (request side silent, response side GSO201).
     */
    #[Test]
    public function a_custom_verb_skips_the_request_side_and_fails_the_response_side(): void
    {
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.laravel.auto_validate_request', true);

        $message = $this->failureOf(fn() => $this->call('PURGE', '/v1/pets/search?limit=0'));

        $this->assertUndocumentedMethod('PURGE', $message);
        $this->assertSame(
            ['maybeAutoValidateOpenApiRequest:null', 'maybeAutoAssertOpenApiSchema:null'],
            $this->hookCalls,
        );
    }

    /**
     * Pinned for #886, as the automatic response side above.
     */
    #[Test]
    public function an_explicit_response_assertion_on_a_head_response_fails_as_an_undocumented_method(): void
    {
        $response = $this->call('HEAD', '/v1/pets/search?limit=5');
        $this->hookCalls = [];

        $message = $this->failureOf(fn() => $this->assertOpenApiResponse($response));

        $this->assertUndocumentedMethod('HEAD', $message);
        $this->assertSame(['assertOpenApiResponse:null'], $this->hookCalls);
    }

    /**
     * Pinned for #886, as the automatic response side above.
     */
    #[Test]
    public function the_pest_response_bridge_on_a_head_response_fails_as_an_undocumented_method(): void
    {
        $response = $this->call('HEAD', '/v1/pets/search?limit=5');
        $this->hookCalls = [];

        $message = $this->failureOf(fn() => $this->runOpenApiResponseAssertion($response));

        $this->assertUndocumentedMethod('HEAD', $message);
        $this->assertSame(['runOpenApiResponseAssertion:null'], $this->hookCalls);
    }

    /**
     * Pinned for #886, whose scope is the automatic dispatch path; this
     * explicit bridge fails before any spec is read.
     */
    #[Test]
    public function the_pest_request_bridge_rejects_a_head_request(): void
    {
        $message = $this->failureOf(fn() => $this->runOpenApiRequestAssertion(Request::create('/v1/pets/search?limit=5', 'HEAD')));

        $this->assertStringContainsString('toMatchOpenApiRequest', $message);
        $this->assertStringContainsString("'HEAD'", $message);
        $this->assertSame(['runOpenApiRequestAssertion:null'], $this->hookCalls);
    }

    /**
     * Pinned for #886: `validateOpenApiTargetDispatch()` fails a `null`
     * method before validating either side.
     */
    #[Test]
    public function a_head_dispatch_to_a_webhook_target_fails_for_its_method(): void
    {
        config()->set('gesso.spec.default', 'webhooks-callbacks-3.1');

        $message = $this->failureOf(fn() => $this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))->call('HEAD', '/receiver/pets'));

        $this->assertStringContainsString('withOpenApiTarget()', $message);
        $this->assertStringContainsString("got 'HEAD'", $message);
    }

    /**
     * Pinned for #886: `noteSkippedByAttribute()` falls back to the raw
     * dispatch method, which finds no `head` operation here, so the skip is
     * recorded without one.
     */
    #[Test]
    #[SkipOpenApi(reason: 'characterization')]
    public function a_skipped_head_dispatch_on_a_get_only_path_is_recorded_without_an_operation(): void
    {
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->call('HEAD', '/v1/pets/search?limit=0')->assertOk();

        $this->assertSame(
            [['operation' => null, 'reason' => 'characterization', 'requests' => 1]],
            OpenApiCoverageTracker::current()->attributeSkipRowsOn('petstore-3.0'),
        );
    }

    protected function maybeAutoValidateOpenApiRequest(
        ?Request $request,
        ?HttpMethod $method = null,
        ?string $path = null,
        ?int $responseStatusCode = null,
    ): void {
        $this->recordHook(__FUNCTION__, $method);
        parent::maybeAutoValidateOpenApiRequest($request, $method, $path, $responseStatusCode);
    }

    /** @param TestResponse<Response> $response */
    protected function maybeAutoAssertOpenApiSchema(
        TestResponse $response,
        ?HttpMethod $method = null,
        ?string $path = null,
    ): void {
        $this->recordHook(__FUNCTION__, $method);
        parent::maybeAutoAssertOpenApiSchema($response, $method, $path);
    }

    protected function defineRoutes($router): void
    {
        Route::get('/v1/pets/search', static fn() => response()->json(['data' => []]));
        Route::addRoute('PURGE', '/v1/pets/search', static fn() => response()->json(['data' => []]));
        Route::match(['GET', 'HEAD', 'OPTIONS', 'TRACE'], '/v1/probe', static fn() => response(''));
        Route::post('/receiver/pets', static fn() => response()->noContent());
        Route::get('/receiver/pets', static fn() => response()->noContent());
    }

    private function recordHook(string $hook, ?HttpMethod $method): void
    {
        $this->hookCalls[] = $hook . ':' . ($method->value ?? 'null');
    }

    /** GSO201 for the method on the get-only path, without pinning the prose around them. */
    private function assertUndocumentedMethod(string $method, string $message): void
    {
        $this->assertStringContainsString('[GSO201]', $message);
        $this->assertStringContainsString($method . ' /v1/pets/search', $message);
    }

    /** The assertion failure `$call` raises, so the hooks it reached can be checked after it. */
    private function failureOf(callable $call): string
    {
        try {
            $call();
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }

        $this->fail('Expected an assertion failure.');
    }
}
