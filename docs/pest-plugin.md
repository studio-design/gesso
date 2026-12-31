# Pest plugin (Laravel)

Pest tests can use the same validator pipeline as PHPUnit through a custom-expectation plugin that ships in this package. The library runtime stays Pest-free — install Pest as a dev dependency in your project to activate the expectations.

- [Installation](#installation)
- [Wiring the trait into Pest tests](#wiring-the-trait-into-pest-tests)
- [`expect(...)->toMatchOpenApiResponse()`](#expect-tomatchopenapiresponse)
- [`expect(...)->toMatchOpenApiRequest()`](#expect-tomatchopenapirequest)
- [Constraints (v2)](#constraints-v2)

## Installation

```bash
composer require --dev pestphp/pest --with-all-dependencies
```

The plugin is auto-loaded via Composer's `autoload.files`, so the expectations need no registration. The spec loader still does: register `OpenApiCoverageExtension` in `phpunit.xml` and set `spec.base_path` in `gesso.php`, as shown in the [Pest quickstart](quickstarts/pest.md). Pest 4 runs on PHPUnit 12 and Pest 5 on PHPUnit 13; Composer selects the PHPUnit major that matches the Pest major.

## Wiring the trait into Pest tests

Mix `ValidatesOpenApiSchema` into the Pest test suite in `tests/Pest.php` (or whatever Pest configuration file your project uses). The trait must be on the test class — typically through a base `TestCase` that already extends Laravel's testing harness. Extend the block that `pest --init` wrote; Pest rejects a second one for the same folder:

```php
// tests/Pest.php
pest()->extend(Tests\TestCase::class)
    ->use(Studio\Gesso\Laravel\ValidatesOpenApiSchema::class)
    ->in('Feature');
```

Once wired, every Laravel HTTP helper call validates its request and response against the configured spec, exactly as with PHPUnit. The expectations below are for Symfony, for a call that opted out, and for suites that set `laravel.auto_assert` or `laravel.auto_validate_request` to `false`. The automatic check runs first, so put `$this->withoutValidation()` before a call that you want to match on other terms, such as another spec or `skipResponseCodes:`.

## `expect(...)->toMatchOpenApiResponse()`

Explicit response-side validation reads naturally inside Pest's expectation grammar:

```php
it('lists pets with the documented shape', function () {
    $response = $this->getJson('/api/v1/pets');

    expect($response)->toMatchOpenApiResponse();
});
```

Optional named arguments cover the per-call overrides:

```php
// Pin this single assertion to a different spec (overrides spec.default
// and any #[OpenApiSpec] on the test class for one call only).
expect($response)->toMatchOpenApiResponse(spec: 'admin');

// Skip body validation for specific status codes (regex strings, anchored
// automatically). The `validation.skip_response_codes` setting still applies;
// these add to it for one call only.
expect($response)->toMatchOpenApiResponse(skipResponseCodes: ['503']);

// Override method / path explicitly when the auto-resolved values from
// app('request') aren't what you want to validate against.
expect($response)->toMatchOpenApiResponse(method: 'GET', path: '/api/v1/pets');
```

The `spec:` override is single-shot: the next assertion in the same test method falls back to attribute / config resolution. Coverage recording, WeakMap dedup, and the `#[SkipOpenApi]` advisory warning all behave the same as the PHPUnit `assertOpenApiResponse()` flow.

## `expect(...)->toMatchOpenApiRequest()`

Request-side validation accepts the Symfony `Request` Laravel hands out via `app('request')`:

```php
it('accepts a documented request body shape', function () {
    $this->postJson('/api/v1/pets', ['name' => 'Buddy']);

    expect(app('request'))->toMatchOpenApiRequest();
});
```

The same `spec: / method: / path:` keyword arguments are accepted. The request bridge always runs (it bypasses the `auto_validate_request` config gate and `#[SkipOpenApi]`) because the explicit expectation reads as the user's direct intent. The response side warns when `#[SkipOpenApi]` and an explicit `assertOpenApiResponse()` collide; the request side has no auto-vs-explicit advisory pattern to mirror, so silence on `expect($request)->toMatchOpenApiRequest()` is the deliberate behaviour.

## Constraints (v2)

- **Laravel only**. The expectations require the running Pest test class to use `ValidatesOpenApiSchema`. Standalone (Symfony / framework-less) Pest support against PSR-7 messages is tracked as a follow-up to [#109](https://github.com/studio-design/gesso/issues/109).
- **Pest 4 / PHPUnit 12 and Pest 5 / PHPUnit 13**. The Pest integration is tested with Pest 4 on PHP 8.3 to 8.5 and with Pest 5 on PHP 8.4 to 8.6. Pest 5 requires PHP 8.4; on PHP 8.6, use Pest 5 (Pest 4's ParaTest dependency has no release for PHPUnit 12 on PHP 8.6).
- **Pest discovery contract**. The plugin guards against a missing Pest install at autoload time, so it is safe to leave installed in projects that don't actually use Pest. If `pestphp/pest` is absent, the bootstrap is a true no-op.
