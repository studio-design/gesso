<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| Pest plugin smoke test
|--------------------------------------------------------------------------
|
| Proves the autoload boundary stays wired:
|
|  1. composer.json `autoload.files` actually loads `src/Pest/Autoload.php`
|     when the Pest binary boots.
|  2. The two-symbol guard in src/Pest/Autoload.php (`function_exists('expect')`
|     AND `class_exists(\Pest\Expectation::class)`) does NOT short-circuit when
|     Pest is present.
|  3. expect()->extend() registered the two expectations under the names
|     downstream tests dispatch on (toMatchOpenApiResponse /
|     toMatchOpenApiRequest).
|
| Asserting on the input-validation throws — "requires a TestResponse" /
| "requires a Symfony Request" — pins the dispatch to the actual
| Studio\Gesso\Pest\Expectations class. A wrong
| expectation name would surface as a different exception type
| (BadMethodCallException) and fail the test.
|
| Behavioural coverage of the validator orchestration lives in
| ExpectationsTest.php; this file only guards the registration boundary.
|
| The closures below are intentionally not `static` — Pest binds $this on
| each test callback and rejects static closures. The file is excluded
| from PHP-CS-Fixer's `static_lambda` rule via `.php-cs-fixer.dist.php`.
*/

it('registers the toMatchOpenApiResponse expectation', function (): void {
    expect(static fn() => expect(null)->toMatchOpenApiResponse())
        ->toThrow(RuntimeException::class, 'requires a Illuminate\Testing\TestResponse');
});

it('registers the toMatchOpenApiRequest expectation', function (): void {
    expect(static fn() => expect(null)->toMatchOpenApiRequest())
        ->toThrow(RuntimeException::class, 'requires a Symfony\Component\HttpFoundation\Request');
});

it('does not know the expectation names v3 removed', function (mixed $value, string $expectation, string $exception): void {
    expect(static fn() => expect($value)->{$expectation}())
        ->toThrow($exception, $expectation);
})->with([
    'response' => [null, 'toMatchOpenApiResponseSchema', BadMethodCallException::class],
    'request' => [null, 'toMatchOpenApiRequestSchema', BadMethodCallException::class],
    // On an object, Pest forwards an unknown name to the object itself.
    'response on a TestResponse' => [static fn() => TestResponse::fromBaseResponse(new JsonResponse()), 'toMatchOpenApiResponseSchema', Error::class],
    'request on a Request' => [static fn() => Request::create('/'), 'toMatchOpenApiRequestSchema', Error::class],
]);
