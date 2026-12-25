<p align="center">
  <img alt="Gesso logo" src="https://raw.githubusercontent.com/studio-design/gesso/main/images/gesso-logo.png" width="220">
</p>

# Gesso

**/ˈdʒɛs.so/** — pronounced “JESS-so”

Gesso is the primer applied to a canvas before painting—a stable, receptive ground on which the finished work can be built. Gesso brings that same idea to APIs, providing a dependable foundation for OpenAPI contract testing in PHP.

[![CI](https://github.com/studio-design/gesso/actions/workflows/ci.yml/badge.svg)](https://github.com/studio-design/gesso/actions/workflows/ci.yml)
[![Latest Version](https://poser.pugx.org/studio-design/gesso/v)](https://packagist.org/packages/studio-design/gesso)
[![Total Downloads](https://poser.pugx.org/studio-design/gesso/downloads)](https://packagist.org/packages/studio-design/gesso)
[![PHP Version Require](https://poser.pugx.org/studio-design/gesso/require/php)](https://packagist.org/packages/studio-design/gesso)
[![License](https://poser.pugx.org/studio-design/gesso/license)](https://packagist.org/packages/studio-design/gesso)

Gesso provides framework-agnostic OpenAPI 3.0/3.1/3.2 contract testing for PHPUnit **with endpoint coverage tracking**.

Validate your API responses against your OpenAPI specification during testing, and get a coverage report showing which endpoints have been tested.

> **Gesso 3 is in beta.** This branch documents 3.0, installed with the `@beta`
> constraint shown below; its documentation is at
> [`/gesso/3.x/`](https://studio-design.github.io/gesso/3.x/). The stable line
> is 2.x: the [documentation site root](https://studio-design.github.io/gesso/)
> and the [`2.x` branch](https://github.com/studio-design/gesso/tree/2.x)
> describe it.
> To move a 2.x suite to the beta, follow
> [`UPGRADING.md`](UPGRADING.md#from-v29x-to-v300).

Since 2.0, Gesso is distributed as `studio-design/gesso` and declares its public
PHP API under `Studio\Gesso\`. Follow the
[staged v2 migration guide](docs/migration/v2.md) when upgrading from
`studio-design/openapi-contract-testing` v1.10.

**[Search the documentation](https://studio-design.github.io/gesso/3.x/)** · [Core quickstart](https://studio-design.github.io/gesso/3.x/quickstarts/core) · [Laravel](https://studio-design.github.io/gesso/3.x/quickstarts/laravel) · [Symfony](https://studio-design.github.io/gesso/3.x/quickstarts/symfony) · [Pest](https://studio-design.github.io/gesso/3.x/quickstarts/pest) · For agents: [llms.txt](https://studio-design.github.io/gesso/3.x/llms.txt) · [llms-full.txt](https://studio-design.github.io/gesso/3.x/llms-full.txt)

## Features

- **OpenAPI 3.0, 3.1 & 3.2 support** — Explicit version detection, including 3.2 `QUERY`, custom `additionalOperations`, form `querystring`, `discriminator.defaultMapping`, and streaming `itemSchema` bodies (JSON Lines, JSON Text Sequences, server-sent events)
- **Response & request validation** — dialect-aware JSON Schema via opis/json-schema: Draft 07 compatibility for OpenAPI 3.0 and native 2020-12 semantics for OpenAPI 3.1/3.2; `application/json` and any `+json` content type
- **Endpoint coverage tracking** — Unique PHPUnit extension that reports which spec endpoints are covered by tests, at `(method, path, status, content-type)` granularity
- **Laravel route/spec parity** — `gesso:routes` finds documented operations without routes and registered routes without OpenAPI operations, with filters, stable JSON, and independent CI gates
- **Schema-driven request fuzzing** — Valid boundaries, composition branches, targeted negative cases with explicit expected status classes, deterministic replay/reduction, whole-spec filters, lifecycle/auth hooks, explicit skip reasons, and explicit-Links stateful chains (`use_after_free`, `ensure_resource_availability`)
- **Named negative contract checks** — Opt-in `ignored_auth` (does the API actually enforce declared `security`?), `object_level_authorization` (can a second identity read the first one's object?), `missing_required_header`, `unsupported_method`, `negative_data_rejection`, and `positive_data_acceptance` probes for the protocol-level holes schema validation cannot see, with deterministic replay and collect-then-assert reporting. See [`docs/contract-checks.md`](docs/contract-checks.md).
- **Enum drift detection** — Static comparison between PHP backed enums and their `enum:` spec arrays, with PHPUnit-extension auto-discovery
- **Schema under-description detection** — Optional strict mode that flags response fields the implementation always returns but the spec marks as optional, catching the spec gaps that conformance checks alone can't. See [`docs/strict-required.md`](docs/strict-required.md) for current scope and limitations.
- **Undocumented response-property detection** — Optional strict mode that names returned fields absent from `properties` / `patternProperties` when a schema silently defaults open. See [`docs/strict-additional-properties.md`](docs/strict-additional-properties.md).
- **Skip-by-status-code** — Configurable regex list of status codes whose bodies are not validated (default: none, so 5xx responses are validated); per-request via `skipResponseCode()`
- **PSR-7, Laravel, Symfony & Pest adapters** — First-class PSR-7 request/response/exchange validation, auto-assert / auto-validate-request integration for Laravel, HttpFoundation assertions for Symfony, and Pest expectations
- **Consumer-side fakes** — `Http::fake()` / `MockHttpClient` responders built from the provider's OpenAPI document, with every outgoing request validated. See [`docs/consumer-side-contract-testing.md`](docs/consumer-side-contract-testing.md).
- **Parallel-runner safe** — Coordinated sidecar+merge workflow for paratest / `pest --parallel`
- **Multi-format reports** — Markdown / JUnit XML / JSON / HTML output with one-click GitHub Step Summary
- **Zero runtime overhead** — Only used in test suites

**Conformance evidence**: every example document the OpenAPI Initiative publishes for 3.0, 3.1, and 3.2 loads without error — 11 documents in both their JSON and YAML forms, of which ten are issue-free and `tictactoe` reports three security schemes as recognized but not enforced. The schema rewriting behind the claims above is pinned against the official [JSON Schema Test Suite](https://github.com/json-schema-org/JSON-Schema-Test-Suite): of 3,784 cases compared, conversion changes 35 verdicts, including 24 cases where it recovers the expected result from a parser error. Both corpora are pinned by commit SHA and enforced in CI. See [`docs/conformance.md`](docs/conformance.md).

## Why this library?

Choose based on the workflow you need rather than on a single yes/no feature count:

- Choose **this library** when you need response-level coverage at `(method, path, status, content-type)` granularity, several CI report formats, OpenAPI 3.1/3.2 JSON Schema semantics, schema-driven exploration, or drift detection across a framework-agnostic core and Laravel, Symfony, and Pest adapters.
- Choose **[Spectator][spectator]** for a Laravel 12 application when JSON assertion failure output matters more than response-level coverage granularity and broader framework support. (Remote and private-GitHub spec sources are supported here too via [`remoteSpecs`](docs/setup.md#remote-spec-sources-opt-in).)
- Choose **[league/openapi-psr7-validator][league]** when you want a low-level PSR-7 validator or PSR-15 middleware and will build the test/reporting integration yourself.
- Choose **[osteel/openapi-httpfoundation-testing][osteel]** when you want a small HttpFoundation-to-PSR-7 validation bridge, or **[laravel-openapi-validator][kirschbaum]** when automatic validation around Laravel HTTP tests is the main requirement.

### Feature comparison (checked 2026-12-16)

| Capability | **Gesso** | [Spectator v3.0.4][spectator] | [League 0.24][league] | [osteel v0.15][osteel] | [Kirschbaum 3.0.0][kirschbaum] |
| --- | --- | --- | --- | --- | --- |
| OpenAPI versions explicitly supported | [3.0, 3.1, 3.2](docs/supported-features.md) | [Version range unspecified][spectator] | [3.0.x][league-readme] | [3+][osteel] via [League 0.24][osteel-composer] | [Via League 0.14–0.24][kirschbaum-composer] |
| Request + response validation | ✅ | [✅ Laravel][spectator] | [✅ PSR-7][league-readme] | [✅ HttpFoundation / PSR-7][osteel-readme] | [✅ Laravel HTTP tests][kirschbaum-readme] |
| Coverage granularity | [`method, path, status, content-type`](docs/coverage.md) | [`method, path` operation][spectator-coverage-source] | — | — | — |
| Coverage reports and gates | [Markdown (GitHub Step Summary), JUnit XML, JSON, HTML](docs/ci.md#coverage-output-formats), [thresholds](docs/coverage.md#coverage-threshold-gate) | [Text, JSON, minimum coverage gate][spectator-coverage] | — | — | — |
| Parallel coverage merge | [Sidecar + merge CLI](docs/parallel.md) | — | — | — | — |
| Route/spec parity | [`gesso:routes`](docs/laravel-route-parity.md) with text/JSON and CI gates | [`spectator:routes` with text/JSON][spectator-cli] | — | — | — |
| CLI diagnostics / scaffolding | [`doctor`](docs/doctor.md), [`gesso:routes`](docs/laravel-route-parity.md), [coverage merge](docs/parallel.md), [patch gate](docs/coverage-gate.md), [`stubs` scoped to uncovered responses](docs/stubs.md) | [`validate`, `coverage`, `routes`, `stubs`][spectator-cli] | — | — | — |
| Structured validation failures | [`issues()` + versioned JSON failure output](docs/validation-json-schema.md) | [JSON `{errors: [...]}`][spectator-errors] | [PHP exception hierarchy][league-errors] | [Wrapper exception][osteel-readme] | [PHPUnit failure with schema mismatch details][kirschbaum-failure-source] |
| Schema-driven exploration | [Deterministic endpoint and whole-spec generation](docs/fuzzing.md), [JSON export](docs/sdk-roundtrip.md#non-php-clients-export-the-cases) | — | — | — | — |
| Drift / under-description checks | [Enum drift](docs/enum-drift.md), [strict required](docs/strict-required.md), [undocumented properties](docs/strict-additional-properties.md) | — | — | — | — |
| First-class integration | [PSR-7](docs/psr7.md), [Laravel, Symfony, Pest](docs/setup.md) | [Laravel][spectator] | [PSR-7, PSR-15 middleware][league-middleware] | [HttpFoundation, PSR-7][osteel-readme] | [Laravel auto-validation][kirschbaum-readme] |
| Declared runtime floor | [PHP 8.3, Testbench 9–11 in development](composer.json) ([Laravel 11–12][testbench-compat], [13][testbench-11-composer]) | [PHP 8.3, Laravel 12+][spectator-composer] | [PHP 7.2][league-composer] | [PHP 8.0, HttpFoundation 5.0.9–8][osteel-composer] | [PHP 8.2, Illuminate 12–13][kirschbaum-composer] |

A check mark indicates support. A dash means the tagged documentation describes no equivalent.

We checked the linked READMEs, source files and Composer constraints on 2026-12-16.
The table covers [Gesso at `237ab0b`](https://github.com/studio-design/gesso/commit/237ab0b89febd9560c881dc58af14f5dee81c851) and the competitor tags in the header.
[Recheck the comparison](docs/versioning.md#release-checklist) at least quarterly and before a release if three months have elapsed.

[spectator]: https://github.com/hotmeteor/spectator/tree/v3.0.4
[spectator-cli]: https://github.com/hotmeteor/spectator/tree/v3.0.4#artisan-commands
[spectator-coverage]: https://github.com/hotmeteor/spectator/tree/v3.0.4#contract-coverage-tracking
[spectator-coverage-source]: https://github.com/hotmeteor/spectator/blob/v3.0.4/src/Coverage/CoverageTracker.php#L30-L43
[spectator-errors]: https://github.com/hotmeteor/spectator/tree/v3.0.4#machine-readable-error-output
[spectator-composer]: https://github.com/hotmeteor/spectator/blob/v3.0.4/composer.json
[league]: https://github.com/thephpleague/openapi-psr7-validator/tree/0.24
[league-readme]: https://github.com/thephpleague/openapi-psr7-validator/tree/0.24#openapi-psr-7-message-http-requestresponse-validator
[league-errors]: https://github.com/thephpleague/openapi-psr7-validator/tree/0.24#exceptions
[league-middleware]: https://github.com/thephpleague/openapi-psr7-validator/tree/0.24#psr-15-middleware
[league-composer]: https://github.com/thephpleague/openapi-psr7-validator/blob/0.24/composer.json
[osteel]: https://github.com/osteel/openapi-httpfoundation-testing/tree/v0.15
[osteel-readme]: https://github.com/osteel/openapi-httpfoundation-testing/tree/v0.15#usage
[osteel-composer]: https://github.com/osteel/openapi-httpfoundation-testing/blob/v0.15/composer.json
[kirschbaum]: https://github.com/kirschbaum-development/laravel-openapi-validator/tree/3.0.0
[kirschbaum-readme]: https://github.com/kirschbaum-development/laravel-openapi-validator/tree/3.0.0#usage
[kirschbaum-composer]: https://github.com/kirschbaum-development/laravel-openapi-validator/blob/3.0.0/composer.json
[kirschbaum-failure-source]: https://github.com/kirschbaum-development/laravel-openapi-validator/blob/3.0.0/src/ValidatesOpenApiSpec.php#L278-L288
[testbench-compat]: https://packages.tools/testbench#version-compatibility
[testbench-11-composer]: https://github.com/orchestral/testbench/blob/v11.1.0/composer.json

## Requirements

- PHP 8.3+
- PHPUnit 12 or 13
- A PSR-18 HTTP client + PSR-17 request factory (e.g. Guzzle, Symfony HttpClient) — only required when resolving HTTP(S) `$ref`s

## Installation

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit
```

> **YAML specs require `symfony/yaml`.** It is listed under `suggest` so it isn't installed automatically. If your spec is JSON, you can skip this. If your spec is `.yaml` / `.yml`, add it explicitly:
>
> ```bash
> composer require --dev symfony/yaml
> ```
>
> Without it, the loader throws `InvalidOpenApiSpecException` with a clear "requires symfony/yaml" message the first time it tries to read a YAML file.

## Quick start

Choose the CI-tested five-minute path matching your stack:

| Stack | Passing example | What it demonstrates |
| --- | --- | --- |
| Framework-independent PHPUnit | [`examples/core`](https://github.com/studio-design/gesso/tree/main/examples/core) | Direct response validation and coverage |
| Laravel | [`examples/laravel`](https://github.com/studio-design/gesso/tree/main/examples/laravel) | Explicit assertion, `auto_assert`, and request validation |
| Laravel + Scramble | [`examples/scramble`](https://github.com/studio-design/gesso/tree/main/examples/scramble) | Generated contracts, response drift, and untested 422 coverage gates |
| Symfony | [`examples/symfony`](https://github.com/studio-design/gesso/tree/main/examples/symfony) | HttpFoundation request/response assertions |
| Pest | [`examples/pest`](https://github.com/studio-design/gesso/tree/main/examples/pest) | Laravel response and request expectations |
| PSR-7 | [`examples/psr7`](https://github.com/studio-design/gesso/tree/main/examples/psr7) | Request/response exchange validation |

All paths start with the same development dependency:

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit
```

The example below uses a PSR-7 request and response. The searchable documentation contains the complete [core](https://studio-design.github.io/gesso/3.x/quickstarts/core), [Laravel](https://studio-design.github.io/gesso/3.x/quickstarts/laravel), [Symfony](https://studio-design.github.io/gesso/3.x/quickstarts/symfony), and [Pest](https://studio-design.github.io/gesso/3.x/quickstarts/pest) quickstarts.

### 1. Provide your OpenAPI spec

Point the loader at your spec's entry file. Internal and local-filesystem `$ref` are resolved automatically — no pre-bundling required:

```text
openapi/
├── root.yaml          # paths reference ./schemas/*.yaml
└── schemas/
    ├── pet.yaml
    └── error.json
```

### 2. Register the PHPUnit extension

Before running your first test, verify that the package can load and enforce the contract, and write the matching `gesso.php`:

```bash
vendor/bin/gesso doctor \
  --spec=openapi/root.yaml \
  --strip-prefix=/api \
  --emit-config > gesso.php
```

The command resolves local references, checks the OpenAPI/JSON Schema dialect, reports unsupported enforcement features, counts discovered operations and responses, and exits non-zero for incompatible specs. Use `--format=json` in CI. See the [doctor command reference](docs/doctor.md) for multiple specs, HTTP references, output categories, and exit codes.

The generated root `gesso.php` holds the shared settings ([configuration reference](docs/configuration.md)):

```php
<?php

declare(strict_types=1);

return [
    'spec' => [
        'base_path' => 'openapi',
        'names' => ['root'],
        'strip_prefixes' => ['/api'],
    ],
];
```

Then register the extension; it reads `gesso.php` beside `phpunit.xml`:

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

### 3. Validate a PSR-7 exchange

When your application or HTTP client already returns PSR-7 messages, validate
both sides and record coverage with one framework-independent call:

```php
use Studio\Gesso\Psr7\OpenApiPsr7Validator;

$validator = new OpenApiPsr7Validator('root');
$result = $validator->validateExchange($request, $response);

$this->assertTrue($result->isValid(), $result->errorMessage());
```

To check whether this process has recorded any requests or responses for `root`,
use [`OpenApiCoverageTracker::current()->hasAnyCoverageOn('root')`](docs/api-reference.md#openapicoveragetracker).

The adapter accepts any `psr/http-message` implementation; no concrete PSR-7
package is added to production dependencies. A PHPUnit assertion trait,
response-only operation addressing, PSR-15 test recipe, and stream guarantees
are covered in the [PSR-7 guide](docs/psr7.md).

### Laravel adapter

Laravel reads the same root `gesso.php` (`php artisan vendor:publish --tag=gesso` writes a starter one); there is no `config/gesso.php`. Add `spec.default` so assertions know which spec to use:

```php
'spec' => [
    'base_path' => 'openapi',
    'default' => 'root',
    'names' => ['root'],
    'strip_prefixes' => ['/api'],
],
```

Then mix in the trait:

```php
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

class GetPetsTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_list_pets(): void
    {
        $response = $this->get('/api/v1/pets');
        $response->assertOk();
        $this->assertOpenApiResponse($response);
    }
}
```

Before running tests, compare Laravel's registered routes with the spec:

```bash
php artisan gesso:routes --fail-on-undocumented --fail-on-unimplemented
```

To validate every response automatically, set `'laravel' => ['auto_assert' => true]` in `gesso.php` and drop the explicit assert call. To also catch request-side drift, add `'auto_validate_request' => true` to the same section. See [`docs/setup.md`](docs/setup.md) for the full configuration and opt-out reference.

## Documentation

| Topic | Reference |
|---|---|
| PSR-7 request / response / exchange validation and PSR-15 test recipe | [`docs/psr7.md`](docs/psr7.md) |
| Consumer-side contract testing: fake an external API from its OpenAPI document | [`docs/consumer-side-contract-testing.md`](docs/consumer-side-contract-testing.md) |
| Full setup, Laravel / Symfony / framework-agnostic adapters, auto-assert, opt-out attributes, request validation, HTTP `$ref` | [`docs/setup.md`](docs/setup.md) |
| Pre-test compatibility diagnostics (`gesso doctor`) | [`docs/doctor.md`](docs/doctor.md) |
| Laravel route/spec parity (`gesso:routes`) | [`docs/laravel-route-parity.md`](docs/laravel-route-parity.md) |
| Laravel FormRequest rules against request schemas (`gesso:rules`, experimental) | [`docs/laravel-rule-parity.md`](docs/laravel-rule-parity.md) |
| Symfony route/spec parity (`bin/console gesso:routes`) | [`docs/symfony-route-parity.md`](docs/symfony-route-parity.md) |
| Pest plugin: `expect()->toMatchOpenApiResponse()` and friends | [`docs/pest-plugin.md`](docs/pest-plugin.md) |
| Schema-driven request fuzzing & named contract checks | [`docs/fuzzing.md`](docs/fuzzing.md) |
| Enum drift detection | [`docs/enum-drift.md`](docs/enum-drift.md) |
| Schema under-description detection (`strict_required`) | [`docs/strict-required.md`](docs/strict-required.md) |
| Undocumented response-property detection (`strict_additional_properties`) | [`docs/strict-additional-properties.md`](docs/strict-additional-properties.md) |
| Violation baseline: adopt on a legacy API, fail only on new violations | [`docs/baseline.md`](docs/baseline.md) |
| Coverage baseline: gate the set of uncovered responses instead of a percentage | [`docs/coverage-baseline.md`](docs/coverage-baseline.md) |
| Coverage report modes & threshold gate | [`docs/coverage.md`](docs/coverage.md) |
| Spec patch coverage: fail a PR that changes an operation no test covers | [`docs/coverage-gate.md`](docs/coverage-gate.md) |
| Test stub scaffolding for the responses no test covers | [`docs/stubs.md`](docs/stubs.md) |
| HTML coverage output | [`docs/coverage-html-output.md`](docs/coverage-html-output.md) |
| JSON coverage output schema | [`docs/coverage-json-schema.md`](docs/coverage-json-schema.md) |
| JSON validation result output schema | [`docs/validation-json-schema.md`](docs/validation-json-schema.md) |
| Parallel test runners (paratest / Pest `--parallel`) | [`docs/parallel.md`](docs/parallel.md) |
| CI integration (GitHub Actions, PR comments, output formats, partial-run handling) | [`docs/ci.md`](docs/ci.md) |
| API reference (`OpenApiResponseValidator`, `OpenApiSpecLoader`, `OpenApiCoverageTracker`) | [`docs/api-reference.md`](docs/api-reference.md) |
| Supported features, known limitations, warning channel | [`docs/supported-features.md`](docs/supported-features.md) |
| Conformance results (official OAS example documents, JSON Schema conversion delta) | [`docs/conformance.md`](docs/conformance.md) |
| Versioning policy & support matrix | [`docs/versioning.md`](docs/versioning.md) |

## Development

```bash
composer install

# Run tests
vendor/bin/phpunit

# Static analysis
vendor/bin/phpstan analyse

# Code style
vendor/bin/php-cs-fixer fix
vendor/bin/php-cs-fixer fix --dry-run --diff  # Check only
```

## License

MIT License. See [LICENSE](LICENSE) for details.
