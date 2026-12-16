<?php

declare(strict_types=1);

/**
 * Pest plugin entrypoint. Loaded via `composer.json` `autoload.files` so it
 * runs on every composer-autoloaded request, regardless of whether Pest is
 * installed.
 *
 * Guard: if Pest is not present we return immediately. The library's runtime
 * stays Pest-free; the plugin activates only when a downstream consumer adds
 * `pestphp/pest` to their dev dependencies.
 *
 * Calling `expect()->extend()` outside a Pest test run is harmless — Pest
 * registers the extension globally and it sits dormant until `expect()` is
 * actually invoked. We intentionally use the procedural Pest API here rather
 * than `Pest\Plugin::uses(...)` because we are exposing custom expectations,
 * not auto-mixing traits into test files.
 */

use Pest\Expectation;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Pest\Expectations as PestExpectations;

// Two-symbol guard. We need both the class (used in the closure return
// type) and the global function (called on the next line). Checking only
// the class would miss partial Pest installs where Expectation is on the
// autoloader (e.g. via a transitive `use` reference) but Pest's own
// `autoload.files` entry that defines `expect()` did not load yet — that
// would surface as a fatal "Call to undefined function expect()" on
// every composer-autoloaded request, including production.
if (!\function_exists('expect') || !\class_exists(Expectation::class)) {
    return;
}

expect()->extend(
    'toMatchOpenApiResponse',
    /**
     * @param string[] $skipResponseCodes
     */
    function (
        ?string $spec = null,
        ?string $method = null,
        ?string $path = null,
        array $skipResponseCodes = [],
    ): Expectation {
        PestExpectations::matchResponse(
            $this->value,
            $spec,
            $method,
            $path,
            $skipResponseCodes,
            'toMatchOpenApiResponse',
        );

        return $this;
    },
);

expect()->extend(
    'toMatchOpenApiRequest',
    function (
        ?string $spec = null,
        ?string $method = null,
        ?string $path = null,
    ): Expectation {
        PestExpectations::matchRequest(
            $this->value,
            $spec,
            $method,
            $path,
            'toMatchOpenApiRequest',
        );

        return $this;
    },
);

// The old spellings dispatch on their own rather than through the new ones, so
// their failures keep naming the method the test called.
expect()->extend(
    'toMatchOpenApiResponseSchema',
    /**
     * @param string[] $skipResponseCodes
     */
    function (
        ?string $spec = null,
        ?string $method = null,
        ?string $path = null,
        array $skipResponseCodes = [],
    ): Expectation {
        Deprecations::notice(
            id: 'pest.expectation.to_match_open_api_response_schema',
            subject: 'Pest toMatchOpenApiResponseSchema()',
            replacement: 'toMatchOpenApiResponse()',
            removedIn: '3.0',
        );

        PestExpectations::matchResponse(
            $this->value,
            $spec,
            $method,
            $path,
            $skipResponseCodes,
            'toMatchOpenApiResponseSchema',
        );

        return $this;
    },
);

expect()->extend(
    'toMatchOpenApiRequestSchema',
    function (
        ?string $spec = null,
        ?string $method = null,
        ?string $path = null,
    ): Expectation {
        Deprecations::notice(
            id: 'pest.expectation.to_match_open_api_request_schema',
            subject: 'Pest toMatchOpenApiRequestSchema()',
            replacement: 'toMatchOpenApiRequest()',
            removedIn: '3.0',
        );

        PestExpectations::matchRequest(
            $this->value,
            $spec,
            $method,
            $path,
            'toMatchOpenApiRequestSchema',
        );

        return $this;
    },
);
