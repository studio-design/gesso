<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Tests\Helpers\BodyBoundaryCases;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/*
|--------------------------------------------------------------------------
| Pest expectation integration
|--------------------------------------------------------------------------
|
| Exercises the Pest plugin's `toMatchOpenApiResponse` /
| `toMatchOpenApiRequest` and their deprecated `...Schema` spellings
| end-to-end through Orchestra Testbench
| (configured by `tests/Helpers/PestLaravelTestCase` and wired in
| `tests/Pest.php`). Each `it(...)` boots a fresh Laravel app and resets
| the coverage tracker, so test ordering is irrelevant.
|
| The companion `PluginLoadsTest.php` proves only that the autoload
| boundary is wired. This file proves the dispatch actually runs the
| existing OpenApiResponseValidator / OpenApiRequestValidator pipeline.
*/

dataset('response expectations', ['toMatchOpenApiResponse', 'toMatchOpenApiResponseSchema']);
dataset('request expectations', ['toMatchOpenApiRequest', 'toMatchOpenApiRequestSchema']);

it('preserves wire JSON boundaries in request expectations', function (string $path, string $wire, bool $valid, string $expectation): void {
    $request = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $wire);
    if (!$valid) {
        $this->expectException(AssertionFailedError::class);
    }
    expect($request)->{$expectation}(spec: 'body-boundaries', method: 'POST', path: $path);
})->with(BodyBoundaryCases::json())->with('request expectations');

it('preserves wire JSON boundaries in response expectations', function (string $path, string $wire, bool $valid, string $expectation): void {
    $response = TestResponse::fromBaseResponse(new Response($wire, 200, ['Content-Type' => 'application/json']));
    if (!$valid) {
        $this->expectException(AssertionFailedError::class);
    }
    expect($response)->{$expectation}(spec: 'body-boundaries', method: 'POST', path: $path);
})->with(BodyBoundaryCases::json())->with('response expectations');

it('preserves opaque request presence', function (string $wire, bool $valid, string $expectation): void {
    $request = Request::create('/opaque', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/xml'], $wire);
    if (!$valid) {
        $this->expectException(AssertionFailedError::class);
    }
    expect($request)->{$expectation}(spec: 'body-boundaries', method: 'POST', path: '/opaque');
})->with(BodyBoundaryCases::opaque())->with('request expectations');

it('validates a matching response against the default spec', function (string $expectation): void {
    $response = $this->get('/v1/pets');
    $response->assertOk();

    expect($response)->{$expectation}();

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)
        ->toHaveKey('petstore-3.0')
        ->and($covered['petstore-3.0'])
        ->toHaveKey('GET /v1/pets');
})->with('response expectations');

it('fails when the response does not match the schema', function (string $expectation): void {
    $response = $this->get('/v1/pets?bad=1');

    expect(static fn() => expect($response)->{$expectation}())
        ->toThrow(AssertionFailedError::class, 'OpenAPI schema validation failed');
})->with('response expectations');

it('honours the spec: argument as a per-call override', function (string $expectation): void {
    $response = $this->get('/v1/pets');
    $response->assertOk();

    expect($response)->{$expectation}(spec: 'petstore-3.1');

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)->toHaveKey('petstore-3.1')
        ->and($covered)->not->toHaveKey('petstore-3.0');
})->with('response expectations');

it('validates a plain OpenAPI 3.2 response through the Pest adapter', function (string $expectation): void {
    $response = $this->get('/v1/pets');
    $response->assertOk();

    expect($response)->{$expectation}(spec: 'openapi-3.2');

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)
        ->toHaveKey('openapi-3.2')
        ->and($covered['openapi-3.2'])
        ->toHaveKey('GET /v1/pets');
})->with('response expectations');

it('clears the per-call spec override after a single assertion', function (string $expectation): void {
    // Pin the documented "self-clears after the next resolveOpenApiSpec()
    // call" invariant: one explicit `spec:` followed by an implicit call must
    // route to the configured default, not the previous override. Removing the
    // single-shot reset in OpenApiSpecResolver, or losing the try/finally
    // guard in the trait bridges, would let petstore-3.1 leak into the
    // second assertion and this test would fail.
    $first = $this->get('/v1/pets');
    expect($first)->{$expectation}(spec: 'petstore-3.1');

    $second = $this->get('/v1/pets');
    expect($second)->{$expectation}();

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)
        ->toHaveKey('petstore-3.1')
        ->and($covered)
        ->toHaveKey('petstore-3.0');
})->with('response expectations');

it('honours the skipResponseCodes argument for per-call skip', function (string $expectation): void {
    // /v1/health returns 503; the spec only documents 200, so a strict
    // assertion would fail with "Status code 503 not defined". Passing
    // skipResponseCodes turns that into a skip rather than a failure.
    $response = $this->get('/v1/health');

    expect($response)->{$expectation}(skipResponseCodes: ['503']);
})->with('response expectations');

it('validates a matching request via the request expectation', function (string $expectation): void {
    $this->postJson('/v1/pets', ['name' => 'Buddy']);

    /** @var Request $request */
    $request = app('request');

    expect($request)->{$expectation}();

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)
        ->toHaveKey('petstore-3.0')
        ->and($covered['petstore-3.0'])
        ->toHaveKey('POST /v1/pets');
})->with('request expectations');

it('does not double-record coverage when explicit assert follows auto-assert', function (string $expectation): void {
    config()->set('gesso.auto_assert', true);

    $response = $this->get('/v1/pets');

    // auto-assert already validated this response and recorded its hit.
    // The explicit expect() is a WeakMap-deduped no-op — coverage hits
    // for GET /v1/pets / 200 must remain at 1.
    expect($response)->{$expectation}();

    $coverage = OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0');
    $endpoint = null;
    foreach ($coverage['endpoints'] as $candidate) {
        if ($candidate['endpoint'] === 'GET /v1/pets') {
            $endpoint = $candidate;

            break;
        }
    }
    expect($endpoint)->not->toBeNull();
    $hits = $endpoint['responses'][0]['hits'] ?? -1;
    expect($hits)->toBe(1);
})->with('response expectations');

it('chains expectations after the schema match', function (string $expectation): void {
    $response = $this->get('/v1/pets');

    // The `expect()->extend()` closures in src/Pest/Autoload.php return $this,
    // letting the result chain into other expectations. PluginLoadsTest only
    // proves the closures are registered; this assertion proves they actually
    // return the Expectation instance.
    expect($response)
        ->{$expectation}()
        ->toBeInstanceOf(TestResponse::class);
})->with('response expectations');

/*
|--------------------------------------------------------------------------
| Negative-path coverage
|--------------------------------------------------------------------------
|
| Pin the dispatch's input-validation error paths so a future rewording or
| accidental removal of a guard surfaces in CI rather than at downstream
| user reports. The "missing trait" path lives in MissingTraitTest.php
| because it requires a test class WITHOUT ValidatesOpenApiSchema and the
| harness here always provides it.
*/

it('rejects unsupported HTTP methods on the response expectation', function (string $expectation): void {
    $response = $this->get('/v1/pets');

    expect(static fn() => expect($response)->{$expectation}(method: 'CONNECT'))
        ->toThrow(RuntimeException::class, 'received unsupported method: CONNECT');
})->with('response expectations');

it('round-trips lowercase HTTP method strings via strtoupper', function (string $expectation): void {
    // Removing the strtoupper in resolveHttpMethod would silently break the
    // (probably common) case where users write `method: 'get'`. Pin it.
    $response = $this->get('/v1/pets');
    $response->assertOk();

    expect($response)->{$expectation}(method: 'get');
})->with('response expectations');

it('fails loudly when spec: is an empty string', function (string $expectation): void {
    // Layer-0 explicit override accepts the empty string as a valid value
    // (it short-circuits resolution to ''), then assertOpenApiResponse
    // surfaces the standard "openApiSpec() must return a non-empty spec name"
    // error from the trait. Real footgun for users null-coalescing optional
    // config; pin the current behaviour so a future change doesn't silently
    // shift the surface.
    $response = $this->get('/v1/pets');

    expect(static fn() => expect($response)->{$expectation}(spec: ''))
        ->toThrow(AssertionFailedError::class, 'openApiSpec() must return a non-empty spec name');
})->with('response expectations');

/*
|--------------------------------------------------------------------------
| Deprecated spellings
|--------------------------------------------------------------------------
*/

it('notices only on the deprecated spelling', function (string $expectation, ?string $replacement): void {
    $response = $this->postJson('/v1/pets', ['name' => 'Buddy']);
    $subject = \str_contains($expectation, 'Request') ? app('request') : $response;

    $notices = [];
    \set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
        $notices[] = $message;

        return true;
    }, \E_USER_DEPRECATED);

    try {
        // `spec:` keeps the harness's own deprecated `default_spec` key unread.
        expect($subject)->{$expectation}(spec: 'petstore-3.0');
        expect($subject)->{$expectation}(spec: 'petstore-3.0');
    } finally {
        \restore_error_handler();
    }

    if ($replacement === null) {
        expect($notices)->toBe([])->and(Deprecations::counts())->toBe([]);

        return;
    }

    expect($notices)->toHaveCount(1)
        ->and($notices[0])->toContain($expectation . '()', $replacement . '()', 'Gesso 3.0')
        ->and(\array_values(Deprecations::counts()))->toBe([2]);
})->with([
    ['toMatchOpenApiResponse', null],
    ['toMatchOpenApiRequest', null],
    ['toMatchOpenApiResponseSchema', 'toMatchOpenApiResponse'],
    ['toMatchOpenApiRequestSchema', 'toMatchOpenApiRequest'],
]);

it('fails with the same message and trace under both spellings', function (string $name, Closure $subject): void {
    $failures = [];
    foreach ([$name, $name . 'Schema'] as $expectation) {
        try {
            expect($subject())->{$expectation}(path: '/v1/pets');
        } catch (AssertionFailedError $e) {
            $failures[] = [
                'message' => \str_replace($expectation, $name, $e->getMessage()),
                'frames' => \array_map(static fn(array $frame): string => ($frame['file'] ?? '') . ':' . ($frame['line'] ?? ''), $e->getTrace()),
            ];
        }
    }

    expect($failures)->toHaveCount(2)
        ->and($failures[1])->toBe($failures[0])
        ->and(\implode("\n", $failures[0]['frames']))->not->toContain(\dirname(__DIR__, 3) . '/src/');
})->with([
    'response' => ['toMatchOpenApiResponse', static fn() => TestResponse::fromBaseResponse(new Response('{}', 200, ['Content-Type' => 'application/json']))],
    'request' => ['toMatchOpenApiRequest', static fn() => Request::create('/v1/pets', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}')],
    'unknown verb' => ['toMatchOpenApiRequest', static fn() => Request::create('/v1/pets', 'BREW')],
]);

it('names the spelling the test used when the request verb is unknown', function (string $expectation): void {
    expect(static fn() => expect(Request::create('/v1/pets', 'BREW'))->{$expectation}())
        ->toThrow(AssertionFailedError::class, $expectation . ' received a Request with unrecognised HTTP method');
})->with('request expectations');
