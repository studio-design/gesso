<p align="center">
  <img alt="Gesso logo" src="https://raw.githubusercontent.com/studio-design/gesso/main/images/gesso-logo.png" width="220">
</p>

# Gesso

[![CI](https://github.com/studio-design/gesso/actions/workflows/ci.yml/badge.svg)](https://github.com/studio-design/gesso/actions/workflows/ci.yml)
[![Latest Version](https://poser.pugx.org/studio-design/gesso/v)](https://packagist.org/packages/studio-design/gesso)
[![Total Downloads](https://poser.pugx.org/studio-design/gesso/downloads)](https://packagist.org/packages/studio-design/gesso)
[![PHP Version Require](https://poser.pugx.org/studio-design/gesso/require/php)](https://packagist.org/packages/studio-design/gesso)
[![License](https://poser.pugx.org/studio-design/gesso/license)](https://packagist.org/packages/studio-design/gesso)

**OpenAPI contract testing for PHP.** Gesso checks the requests and responses of
your PHPUnit or Pest tests against your OpenAPI 3.0, 3.1 or 3.2 document, and
lists the documented responses that no test has covered. It works with Laravel,
Symfony, PSR-7 messages, and PHPUnit without a framework.

```php
use ValidatesOpenApiSchema; // in the Laravel test case

public function test_list_pets(): void
{
    $this->getJson('/pets')->assertOk(); // the request and the response are checked here
}
```

When the application and the document disagree, the test fails, names the place, and
prints a `curl` command that repeats the request:

```text
OpenAPI schema validation failed for GET /pets (spec: petstore):
[GSO212] [/0/id] The data (string) must match the type: integer (schema: petstore.json#/components/schemas/Pet)
Reproduce: curl -X GET 'http://localhost/pets' …
```

After the run, a report shows what the tests have not reached, here with
[`GESSO_CONSOLE_OUTPUT=uncovered_only`](docs/coverage.md#console-modes):

```text
[petstore] endpoints: 1/2 fully covered (50%), 1 partial, 0 uncovered
        responses: 2/3 covered (66.7%), 0 skipped, 1 uncovered
  ✓ GET /pets  (1/1 responses)
  ◐ POST /pets  (1/2 responses)
      ✗ 422    application/json                uncovered
```

## Installation

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit
```

Gesso needs PHP 8.3 or later and PHPUnit 12 or 13 (Pest 4 or 5). A document in
YAML also needs `symfony/yaml`. A `$ref` to another file works as it is; a `$ref` to an
HTTP(S) URL is refused until you [allow it](docs/setup.md#http-ref-resolution-opt-in).

> **Gesso 3 is in beta.** This branch documents 3.0; its documentation is at
> [`/gesso/3.x/`](https://studio-design.github.io/gesso/3.x/). The stable line
> is 2.x: the [documentation site root](https://studio-design.github.io/gesso/)
> and the [`2.x` branch](https://github.com/studio-design/gesso/tree/2.x)
> describe it.
> To move a 2.x suite to the beta, follow
> [`UPGRADING.md`](UPGRADING.md#from-v29x-to-v300).

`studio-design/openapi-contract-testing` is the former name of this package, up to
version 1.10. To upgrade from it, follow the [v2 migration guide](docs/migration/v2.md).

## Quick start

| Stack | Guide | Project that CI runs |
| --- | --- | --- |
| Laravel | [Quickstart](https://studio-design.github.io/gesso/3.x/quickstarts/laravel) | [`examples/laravel`](https://github.com/studio-design/gesso/tree/main/examples/laravel) |
| Laravel with Scramble | [Recipe](https://studio-design.github.io/gesso/3.x/recipes/scramble) | [`examples/scramble`](https://github.com/studio-design/gesso/tree/main/examples/scramble) |
| Symfony | [Quickstart](https://studio-design.github.io/gesso/3.x/quickstarts/symfony) | [`examples/symfony`](https://github.com/studio-design/gesso/tree/main/examples/symfony) |
| Pest | [Quickstart](https://studio-design.github.io/gesso/3.x/quickstarts/pest) | [`examples/pest`](https://github.com/studio-design/gesso/tree/main/examples/pest) |
| PSR-7 | [Guide](https://studio-design.github.io/gesso/3.x/psr7) | [`examples/psr7`](https://github.com/studio-design/gesso/tree/main/examples/psr7) |
| PHPUnit without a framework | [Quickstart](https://studio-design.github.io/gesso/3.x/quickstarts/core) | [`examples/core`](https://github.com/studio-design/gesso/tree/main/examples/core) |

Working with a coding agent? [Install the skill](docs/agents.md) that ships with
Gesso, or point the agent at [`llms.txt`](https://studio-design.github.io/gesso/3.x/llms.txt).

The steps are the same everywhere:

**1. Check the document and write the settings.** `doctor` loads the document,
resolves its references, reports what Gesso cannot enforce, and prints a matching
`gesso.php`:

```bash
vendor/bin/gesso doctor --spec=openapi/petstore.yaml --emit-config > gesso.php
```

```php
<?php

declare(strict_types=1);

return [
    'spec' => [
        'base_path' => 'openapi',
        'names' => ['petstore'],
    ],
];
```

A single `openapi.yaml`, `openapi.yml` or `openapi.json` in the project root needs no
`gesso.php`.

**2. Register the extension in `phpunit.xml`.** It reads `gesso.php` beside it and
prints the report:

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

**3. Add the trait of your framework to the test case:**

| | Trait | Assertion |
| --- | --- | --- |
| Laravel | `Studio\Gesso\Laravel\ValidatesOpenApiSchema` | none: every request and response of the test is checked |
| Symfony | `Studio\Gesso\Symfony\ValidatesOpenApiExchanges`, with [the bundle](docs/contract-testing-symfony.md#automatic-validation) | none, as in Laravel |
| Symfony, without the bundle | `Studio\Gesso\Symfony\OpenApiAssertions` | `$this->assertOpenApiExchange($client)` |
| PSR-7 | `Studio\Gesso\Psr7\OpenApiAssertions` | `$this->assertOpenApiExchange($request, $response)` |
| Pest | [the plugin](docs/pest-plugin.md) | `expect($response)->toMatchOpenApiResponse()` |

Where every exchange is checked, a request to a path that the document lacks fails
too; see [how to leave a call or a test out](docs/setup.md#opting-out-with-skipopenapi).

## What it does

**Validate**

- **Requests and responses**: path, query, headers, cookies, body, and security.
  Schemas follow the rules of their OpenAPI version, JSON Schema 2020-12 for 3.1
  and 3.2 included, with recursive schemas and discriminators
  ([supported features](docs/supported-features.md)).
- **[Webhooks and callbacks](docs/webhooks-and-callbacks.md)**, and with OpenAPI 3.2 each
  item of a JSON Lines or server-sent events stream.
- **[APIs that you call](docs/consumer-side-contract-testing.md)**: fakes for
  Laravel's `Http` and Symfony's `HttpClient`, built from the provider's document.

**Measure**

- **[Coverage](docs/coverage.md)** for each method, path, status and content type, in
  the console and as Markdown, JUnit XML, JSON or HTML. It works with
  [parallel runners](docs/parallel.md).
- **Gates for CI**: a [minimum percentage](docs/coverage.md#coverage-threshold-gate), a
  [list of known gaps](docs/coverage-baseline.md), or only
  [what a pull request changes](docs/coverage-gate.md).
- **[Schema branches](docs/coverage.md#schema-branches)**: was a nullable field ever `null`,
  and an enum value ever returned?
- **[Test stubs](docs/stubs.md)** for the responses that are still uncovered.

**Find what the tests do not ask**

- **[Generated requests](docs/fuzzing.md)** from the schemas: boundaries, branches and
  invalid values, repeatable by seed.
- **[Contract checks](docs/contract-checks.md)**: is a declared `security` enforced, can
  one user read the object of another, are invalid bodies rejected?
- **Drift between code and document**: routes
  ([Laravel](docs/laravel-route-parity.md), [Symfony](docs/symfony-route-parity.md)),
  [enums](docs/enum-drift.md), [undocumented fields](docs/strict-additional-properties.md),
  [fields that are always there but not `required`](docs/strict-required.md), and
  [Laravel validation rules](docs/laravel-rule-parity.md)\*.
- **[Suggested fixes](docs/suggest.md)\*** for the document, as an OpenAPI Overlay.
- **[Recorded traffic](docs/traffic-check.md)\***: does a change to the document break an
  exchange that the tests had validated?
- **Clients**: [round trips through a generated SDK](docs/sdk-roundtrip.md) and
  [PHPStan types from the schemas](docs/phpstan-aliases.md)\*.

**Adopt it on an existing API**

- **[Violation baseline](docs/baseline.md)**: record today's violations, fail only on new ones.
- **[Failure codes](docs/failure-codes.md)**: `vendor/bin/gesso explain GSO212` prints
  the causes and fixes.
- **[Migration](docs/migration/from-other-validators.md)** from Spectator,
  league/openapi-psr7-validator, osteel and Kirschbaum, with Rector sets.

\* [Experimental](docs/versioning.md#experimental-surfaces): may change in a minor release.

Gesso runs only in your tests. It adds nothing to production.

**How correct is it?** CI pins Gesso's verdicts against the official
[JSON Schema Test Suite](https://github.com/json-schema-org/JSON-Schema-Test-Suite)
and loads every example document that the OpenAPI Initiative publishes.
[`docs/conformance.md`](docs/conformance.md) has the results, also where Gesso differs.

## Why this library?

Choose by the workflow you need:

- **Gesso**, when you want to know which documented responses are untested, need
  OpenAPI 3.1 or 3.2, or want one tool for Laravel, Symfony, Pest and PSR-7.
- **[Spectator][spectator]**, for a Laravel 12+ application, when its annotated schema
  output matters more to you than coverage per response.
- **[league/openapi-psr7-validator][league]**, when you need PSR-15 middleware for
  production, or a PSR-7 validator to build your own tooling on.
- **[osteel/openapi-httpfoundation-testing][osteel]**, when you want a small bridge from
  HttpFoundation to League's validator.
- **[laravel-openapi-validator][kirschbaum]**, when automatic validation of Laravel HTTP
  tests is all you need, or your tests run on PHPUnit 11 or PHP 8.2.
- **[symfony-openapi-validator][gertjuhh]**, when one assertion after a request of
  Symfony's `WebTestCase` is all you need, or you are on an older PHP or Symfony.

### Feature comparison (checked 2027-01-01)

| Capability | **Gesso** | [Spectator v3.0.4][spectator] | [League 0.24][league] | [osteel v0.15][osteel] | [Kirschbaum 3.1.0][kirschbaum] | [gertjuhh 0.2.7][gertjuhh] |
| --- | --- | --- | --- | --- | --- | --- |
| OpenAPI versions named by the project | [3.0, 3.1, 3.2](docs/supported-features.md) | [3.x][spectator-dependencies] | [3.0.x][league-readme] | [3+][osteel] via [League 0.24][osteel-composer] | [Via League 0.22–0.24][kirschbaum-composer] | [Via League 0.22][gertjuhh-composer] |
| [Correct verdicts](docs/conformance.md#measured-against-leagueopenapi-psr7-validator) in the JSON Schema Test Suite, OpenAPI 3.0 / 3.1 | 438 of 457 / 1,238 of 1,313 | not measured | 397 of 457 / 842 of 1,313 | not measured | not measured | not measured |
| Request + response validation | ✅ | [✅ Laravel][spectator] | [✅ PSR-7][league-readme] | [✅ HttpFoundation / PSR-7][osteel-readme] | [✅ Laravel HTTP tests][kirschbaum-readme] | [✅ Symfony `KernelBrowser`][gertjuhh-readme] |
| First-class integration | [Laravel, Symfony, Pest](docs/setup.md), [PSR-7](docs/psr7.md) | [Laravel][spectator] | [PSR-7, PSR-15 middleware][league-middleware] | [HttpFoundation, PSR-7][osteel-readme] | [Laravel auto-validation][kirschbaum-readme] | [Symfony `WebTestCase`][gertjuhh-readme] |
| Existing tests checked without an assertion | ✅ [Laravel](docs/setup.md) and [Symfony](docs/contract-testing-symfony.md#automatic-validation), on once the trait (in Symfony, also the bundle) is added | — | [Through the PSR-15 middleware][league-middleware] | — | [✅ Laravel, on once the trait is added][kirschbaum-readme] | — |
| Coverage granularity | [`method, path, status, content-type`](docs/coverage.md) | [`method, path` operation][spectator-coverage-source] | — | — | — | — |
| Coverage reports and gates | [Markdown, JUnit XML, JSON, HTML](docs/ci.md#coverage-output-formats), [thresholds](docs/coverage.md#coverage-threshold-gate), [pull request gate](docs/coverage-gate.md) | [Text, JSON, minimum coverage gate][spectator-coverage] | — | — | — | — |
| Parallel coverage merge | [Sidecar + merge CLI](docs/parallel.md) | — | — | — | — | — |
| Adoption on an existing API | [Violation baseline](docs/baseline.md), [coverage baseline](docs/coverage-baseline.md) | — | — | — | — | — |
| Route/spec parity | [Laravel](docs/laravel-route-parity.md) and [Symfony](docs/symfony-route-parity.md), text/JSON and CI gates | [Laravel, text/JSON][spectator-cli] | — | — | — | — |
| CLI | [`doctor`](docs/doctor.md), [`stubs` for uncovered responses](docs/stubs.md), [`explain`, `coverage:gate` and more](docs/cli.md) | [`validate`, `coverage`, `routes`, `stubs`][spectator-cli] | — | — | — | — |
| Failure output | [Codes, pointers, versioned JSON](docs/validation-json-schema.md) | [Annotated schema, JSON `{errors: [...]}`][spectator-errors] | [PHP exception hierarchy][league-errors] | [Wrapper exception][osteel-readme] | [PHPUnit failure with schema mismatch details][kirschbaum-failure-source] | [PHPUnit failure with the field path][gertjuhh-failure-source] |
| Generated requests and contract checks | [Endpoint and whole-spec generation](docs/fuzzing.md), [security and rejection checks](docs/contract-checks.md) | — | — | — | — | — |
| Drift / under-description checks | [Enum drift](docs/enum-drift.md), [strict required](docs/strict-required.md), [undocumented properties](docs/strict-additional-properties.md) | — | — | — | — | — |
| Coding agents | [Skill, `AGENTS.md` section](docs/agents.md), [codes with `explain`](docs/failure-codes.md) | [JSON errors for LLM toolchains][spectator-ai] | — | — | — | — |
| Declared runtime floor | [PHP 8.3, Testbench 9–11 in development](composer.json) ([Laravel 11–12][testbench-compat], [13][testbench-11-composer]) | [PHP 8.3, Laravel 12+][spectator-composer] | [PHP 7.2][league-composer] | [PHP 8.0, HttpFoundation 5.0.9–8][osteel-composer] | [PHP 8.2, Illuminate 12–13][kirschbaum-composer] | [PHP 8.1, Symfony 5.4–8][gertjuhh-composer] |

A check mark indicates support. A dash means the tagged documentation describes no equivalent.

[Time and memory](docs/benchmarks/other-validators.md) are measured too: per validation,
League and osteel need four to six times as long as Gesso, while Gesso needs more memory
than League.

We checked the linked READMEs, source files and Composer constraints on 2027-01-01.
The table covers [Gesso 3.0.0-beta.8](https://github.com/studio-design/gesso/releases/tag/v3.0.0-beta.8) and later changes on `main`, and the competitor tags in the header.
[Recheck the comparison](docs/versioning.md#release-checklist) at least quarterly and before a release if three months have elapsed.

[spectator]: https://github.com/hotmeteor/spectator/tree/v3.0.4
[spectator-cli]: https://github.com/hotmeteor/spectator/tree/v3.0.4#artisan-commands
[spectator-coverage]: https://github.com/hotmeteor/spectator/tree/v3.0.4#contract-coverage-tracking
[spectator-coverage-source]: https://github.com/hotmeteor/spectator/blob/v3.0.4/src/Coverage/CoverageTracker.php#L30-L43
[spectator-dependencies]: https://github.com/hotmeteor/spectator/tree/v3.0.4#key-dependencies
[spectator-ai]: https://github.com/hotmeteor/spectator/tree/v3.0.4#ci--ai-integration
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
[kirschbaum]: https://github.com/kirschbaum-development/laravel-openapi-validator/tree/3.1.0
[kirschbaum-readme]: https://github.com/kirschbaum-development/laravel-openapi-validator/tree/3.1.0#usage
[kirschbaum-composer]: https://github.com/kirschbaum-development/laravel-openapi-validator/blob/3.1.0/composer.json
[kirschbaum-failure-source]: https://github.com/kirschbaum-development/laravel-openapi-validator/blob/3.1.0/src/ValidatesOpenApiSpec.php#L307-L334
[gertjuhh]: https://github.com/gertjuhh/symfony-openapi-validator/tree/0.2.7
[gertjuhh-readme]: https://github.com/gertjuhh/symfony-openapi-validator/tree/0.2.7#usage
[gertjuhh-composer]: https://github.com/gertjuhh/symfony-openapi-validator/blob/0.2.7/composer.json
[gertjuhh-failure-source]: https://github.com/gertjuhh/symfony-openapi-validator/blob/0.2.7/src/OpenApiValidator.php#L69-L106
[testbench-compat]: https://packages.tools/testbench#version-compatibility
[testbench-11-composer]: https://github.com/orchestral/testbench/blob/v11.1.0/composer.json

## Documentation

The [documentation site](https://studio-design.github.io/gesso/3.x/) has every page and a
search. Good places to start:

- [Setup](docs/setup.md), [configuration](docs/configuration.md) and the
  [command line](docs/cli.md)
- [CI](docs/ci.md): GitHub Actions, comments on pull requests, partial runs
- [Supported features and known limitations](docs/supported-features.md)
- [PHP API](docs/api-reference.md), and the JSON of
  [coverage reports](docs/coverage-json-schema.md) and
  [validation results](docs/validation-json-schema.md)
- [Versioning policy and support matrix](docs/versioning.md)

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

## The name

**/ˈdʒɛs.so/** — pronounced “JESS-so”

Gesso is the primer applied to a canvas before painting—a stable, receptive ground on which the finished work can be built. Gesso brings that same idea to APIs, providing a dependable foundation for OpenAPI contract testing in PHP.

## License

MIT License. See [LICENSE](LICENSE) for details.
