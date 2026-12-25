<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Tests\Helpers\BodyBoundaryCases;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/*
|--------------------------------------------------------------------------
| Pest expectation integration
|--------------------------------------------------------------------------
|
| Exercises the Pest plugin's `toMatchOpenApiResponse` /
| `toMatchOpenApiRequest` end-to-end through Orchestra Testbench
| (configured by `tests/Helpers/PestLaravelTestCase` and wired in
| `tests/Pest.php`). Each `it(...)` boots a fresh Laravel app and resets
| the coverage tracker, so test ordering is irrelevant.
|
| The companion `PluginLoadsTest.php` proves only that the autoload
| boundary is wired. This file proves the dispatch actually runs the
| existing OpenApiResponseValidator / OpenApiRequestValidator pipeline.
*/

it('preserves wire JSON boundaries in request expectations', function (string $path, string $wire, bool $valid): void {
    $request = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $wire);
    if (!$valid) {
        $this->expectException(AssertionFailedError::class);
    }
    expect($request)->toMatchOpenApiRequest(spec: 'body-boundaries', method: 'POST', path: $path);
})->with(BodyBoundaryCases::json());

it('preserves wire JSON boundaries in response expectations', function (string $path, string $wire, bool $valid): void {
    $response = TestResponse::fromBaseResponse(new Response($wire, 200, ['Content-Type' => 'application/json']));
    if (!$valid) {
        $this->expectException(AssertionFailedError::class);
    }
    expect($response)->toMatchOpenApiResponse(spec: 'body-boundaries', method: 'POST', path: $path);
})->with(BodyBoundaryCases::json());

it('preserves opaque request presence', function (string $wire, bool $valid): void {
    $request = Request::create('/opaque', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/xml'], $wire);
    if (!$valid) {
        $this->expectException(AssertionFailedError::class);
    }
    expect($request)->toMatchOpenApiRequest(spec: 'body-boundaries', method: 'POST', path: '/opaque');
})->with(BodyBoundaryCases::opaque());

it('validates a matching response against the default spec', function (): void {
    $response = $this->get('/v1/pets');
    $response->assertOk();

    expect($response)->toMatchOpenApiResponse();

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)
        ->toHaveKey('petstore-3.0')
        ->and($covered['petstore-3.0'])
        ->toHaveKey('GET /v1/pets');
});

it('fails when the response does not match the schema', function (): void {
    $response = $this->get('/v1/pets?bad=1');

    expect(static fn() => expect($response)->toMatchOpenApiResponse())
        ->toThrow(AssertionFailedError::class, 'OpenAPI schema validation failed');
});

it('names the spec and method in the json failure output', function (): void {
    $response = $this->get('/v1/pets?bad=1');
    ValidationOutput::use(ValidationOutputFormat::Json);

    try {
        expect($response)->toMatchOpenApiResponse();
        $this->fail('Expected the response expectation to fail.');
    } catch (AssertionFailedError $e) {
        [, $document] = \explode("\n", $e->getMessage(), 2);
        $decoded = \json_decode($document, true, 512, \JSON_THROW_ON_ERROR);

        expect($decoded['spec'])->toBe('petstore-3.0')
            ->and($decoded['matched']['method'])->toBe('GET');
    } finally {
        ValidationOutput::reset();
    }
});

it('honours the spec: argument as a per-call override', function (): void {
    $response = $this->get('/v1/pets');
    $response->assertOk();

    expect($response)->toMatchOpenApiResponse(spec: 'petstore-3.1');

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)->toHaveKey('petstore-3.1')
        ->and($covered)->not->toHaveKey('petstore-3.0');
});

it('validates a plain OpenAPI 3.2 response through the Pest adapter', function (): void {
    $response = $this->get('/v1/pets');
    $response->assertOk();

    expect($response)->toMatchOpenApiResponse(spec: 'openapi-3.2');

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)
        ->toHaveKey('openapi-3.2')
        ->and($covered['openapi-3.2'])
        ->toHaveKey('GET /v1/pets');
});

it('clears the per-call spec override after a single assertion', function (): void {
    // Pin the documented "self-clears after the next resolveOpenApiSpec()
    // call" invariant: one explicit `spec:` followed by an implicit call must
    // route to the configured default, not the previous override. Removing the
    // single-shot reset in OpenApiSpecResolver, or losing the try/finally
    // guard in the trait bridges, would let petstore-3.1 leak into the
    // second assertion and this test would fail.
    $first = $this->get('/v1/pets');
    expect($first)->toMatchOpenApiResponse(spec: 'petstore-3.1');

    $second = $this->get('/v1/pets');
    expect($second)->toMatchOpenApiResponse();

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)
        ->toHaveKey('petstore-3.1')
        ->and($covered)
        ->toHaveKey('petstore-3.0');
});

it('honours the skipResponseCodes argument for per-call skip', function (): void {
    // /v1/health returns 503; the spec only documents 200, so a strict
    // assertion would fail with "Status code 503 not defined". Passing
    // skipResponseCodes turns that into a skip rather than a failure.
    $response = $this->get('/v1/health');

    expect($response)->toMatchOpenApiResponse(skipResponseCodes: ['503']);
});

it('fails an undocumented 500 by default', function (): void {
    expect(fn() => expect($this->get('/v1/health'))->toMatchOpenApiResponse())
        ->toThrow(AssertionFailedError::class, 'Status code 503 not defined');
});

it('validates a matching request via toMatchOpenApiRequest', function (): void {
    $this->postJson('/v1/pets', ['name' => 'Buddy']);

    /** @var Request $request */
    $request = app('request');

    expect($request)->toMatchOpenApiRequest();

    $covered = OpenApiCoverageTracker::current()->getCoveredOn();
    expect($covered)
        ->toHaveKey('petstore-3.0')
        ->and($covered['petstore-3.0'])
        ->toHaveKey('POST /v1/pets');
});

it('does not double-record coverage when explicit assert follows auto-assert', function (): void {
    config()->set('gesso.laravel.auto_assert', true);

    $response = $this->get('/v1/pets');

    // auto-assert already validated this response and recorded its hit.
    // The explicit expect() is a WeakMap-deduped no-op — coverage hits
    // for GET /v1/pets / 200 must remain at 1.
    expect($response)->toMatchOpenApiResponse();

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
});

it('chains expectations after the schema match', function (): void {
    $response = $this->get('/v1/pets');

    // The `expect()->extend()` closures in src/Pest/Autoload.php return $this,
    // letting the result chain into other expectations. PluginLoadsTest only
    // proves the closures are registered; this assertion proves they actually
    // return the Expectation instance.
    expect($response)
        ->toMatchOpenApiResponse()
        ->toBeInstanceOf(TestResponse::class);
});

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

it('rejects unsupported HTTP methods on toMatchOpenApiResponse', function (): void {
    $response = $this->get('/v1/pets');

    expect(static fn() => expect($response)->toMatchOpenApiResponse(method: 'CONNECT'))
        ->toThrow(RuntimeException::class, 'received unsupported method: CONNECT');
});

it('round-trips lowercase HTTP method strings via strtoupper', function (): void {
    // Removing the strtoupper in resolveHttpMethod would silently break the
    // (probably common) case where users write `method: 'get'`. Pin it.
    $response = $this->get('/v1/pets');
    $response->assertOk();

    expect($response)->toMatchOpenApiResponse(method: 'get');
});

it('fails loudly when spec: is an empty string', function (): void {
    // Layer-0 explicit override accepts the empty string as a valid value
    // (it short-circuits resolution to ''), then assertOpenApiResponse
    // surfaces the standard "openApiSpec() must return a non-empty spec name"
    // error from the trait. Real footgun for users null-coalescing optional
    // config; pin the current behaviour so a future change doesn't silently
    // shift the surface.
    $response = $this->get('/v1/pets');

    expect(static fn() => expect($response)->toMatchOpenApiResponse(spec: ''))
        ->toThrow(AssertionFailedError::class, 'openApiSpec() must return a non-empty spec name');
});
