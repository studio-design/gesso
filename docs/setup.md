# Setup

This guide walks through end-to-end setup, including the configuration knobs, opt-out mechanisms, and the `auto_validate_request` family. For an at-a-glance quick start, choose a [tested quickstart](quickstarts/core.md).

When invoked through `vendor/bin/gesso`, the CLI uses the consuming project's
Composer autoloader, including for symlinked path dependencies. Direct execution
of `bin/gesso` from a library checkout uses that checkout's dependencies.

- [1. Provide your OpenAPI spec](#1-provide-your-openapi-spec)
- [2. Configure the PHPUnit extension](#2-configure-the-phpunit-extension)
  - [Server base paths](#server-base-paths)
- [3. Use in tests](#3-use-in-tests)
  - [With Laravel (recommended)](#with-laravel-recommended)
  - [Framework-agnostic](#framework-agnostic)
- [Controlling the number of validation errors](#controlling-the-number-of-validation-errors)
- [Skipping responses by status code](#skipping-responses-by-status-code)
- [Auto-assert every response](#auto-assert-every-response)
- [Opting out with `#[SkipOpenApi]`](#opting-out-with-skipopenapi)
  - [Requiring a reason](#requiring-a-reason)
- [Per-request skip with `withoutValidation()`](#per-request-skip-with-withoutvalidation)
- [Per-request status-code skip with `skipResponseCode()`](#per-request-status-code-skip-with-skipresponsecode)
- [Raw JSON request bodies with `jsonRaw()`](#raw-json-request-bodies-with-jsonraw)
- [Auto-validate every request](#auto-validate-every-request)
- [Skip request validation when the response is a documented 4xx](#skip-request-validation-when-the-response-is-a-documented-4xx)
- [Report spec-valid requests a validation rule rejects](#report-spec-valid-requests-a-validation-rule-rejects)
- [Auto-inject dummy credentials](#auto-inject-dummy-credentials)
- [HTTP `$ref` resolution (opt-in)](#http-ref-resolution-opt-in)
- [Remote spec sources (opt-in)](#remote-spec-sources-opt-in)

Install Gesso and PHPUnit 12 or 13 as development dependencies. Declare
PHPUnit yourself: since v3 it is only in Gesso's `require-dev`, so it no
longer arrives transitively. PHPUnit 11 and Pest 3 are not supported; see
[Prepare for Gesso 3.0](migration/v3.md#phpunit-dependency) to upgrade a
Laravel 12 application still on them.

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit
```

## 1. Provide your OpenAPI spec

Internal `$ref` (`#/components/schemas/...`) and local-filesystem `$ref` (`./schemas/pet.yaml`, `../shared/error.json`) are resolved automatically — **no pre-bundling required**. Point the loader at your spec's entry file:

```
openapi/
├── root.yaml          # paths reference ./schemas/*.yaml
└── schemas/
    ├── pet.yaml
    └── error.json
```

HTTP(S) `$ref` (`https://example.com/schemas/pet.yaml`) is **opt-in** for security and CI predictability — see [HTTP `$ref` resolution](#http-ref-resolution-opt-in) below. If you prefer the legacy bundled-spec workflow, the loader still accepts the output of `npx @redocly/cli bundle --dereferenced` unchanged.

`spec.base_path` is also the filesystem trust boundary for entry documents and
local external references. Entry spec names may include nested directories but
cannot use `..`, an absolute path, or a symlink to escape that root. Gesso also
canonicalizes each local `$ref` target before reading it and rejects the target
when its final location escapes the directory.
When entry documents and shared schemas live in sibling directories, configure
their narrowest trusted common parent and include the entry subdirectory in the
spec name:

```php
'spec' => ['base_path' => 'openapi', 'names' => ['bundled/front']],
```

Here `openapi/bundled/front.yaml` may safely reference
`../shared/error.json`, while files outside `openapi/` remain inaccessible.
This follows the [OWASP path-traversal guidance](https://owasp.org/www-community/attacks/Path_Traversal)
to canonicalize filesystem input before validating it against an allowed
location.

## 2. Configure the PHPUnit extension

Configure Gesso in a root `gesso.php`; the PHPUnit extension and Laravel read
the same file (see [Shared configuration](configuration.md)). For a plain
PHPUnit or Symfony suite this is the whole configuration — no
`config/gesso.php` and no per-parameter XML:

```php
<?php // gesso.php, beside phpunit.xml

return [
    'spec' => ['base_path' => 'openapi/bundled', 'names' => ['front', 'admin'], 'strip_prefixes' => ['/api']],
    'validation' => ['max_errors' => 10],
];
```

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

The extension reads `gesso.php` beside the selected PHPUnit XML file; the
`config` parameter points it elsewhere. Each key is listed in
[Shared configuration](configuration.md#settings).

The extension leaves PHP's memory limit alone. In the Laravel benchmark with
[GitHub's 14 MiB JSON document](cli.md#memory-limit), PHPUnit 13 on PHP 8.5
reported a peak of about 125 MiB for the whole process with coverage enabled.
Allow room for your own application and tests. For example, run
`php -d memory_limit=256M vendor/bin/phpunit` if `128M` is too tight.

The extension's only phpunit.xml parameter is `config`. Since 3.0 any other
`<parameter>` aborts the run naming its `gesso.php` key (see
[`UPGRADING.md`](https://github.com/studio-design/gesso/blob/main/UPGRADING.md#configuration)).
Relative paths in `gesso.php` resolve against that file's directory.

| Setting | Required | Default | Description |
|---|---|---|---|
| `config` (phpunit.xml parameter) | No | Beside the selected PHPUnit XML file | Path to shared `gesso.php`; see [discovery and relative paths](configuration.md#discovery-and-relative-paths) |
| `spec.base_path` | Yes* | — | Path to bundled spec directory |
| `spec.strip_prefixes` | No | `[]` | Prefixes to strip from request paths (e.g., `['/api']`). Not needed for a base path the spec declares in `servers`; setting it turns those off — see [Server base paths](#server-base-paths) |
| `spec.names` | Yes** | `[spec.default]` | Spec names to load and track coverage for |
| `spec.default` | Yes** | The only name in `spec.names` | Spec name used when neither an `#[OpenApiSpec]` attribute nor an `openApiSpec()` override supplies one, including by the PSR-7, Symfony, and Laravel adapters |
| `coverage.report_output.markdown` | No | — | File path to write Markdown coverage report. Skipped on partial runs — see [Partial test runs](ci.md#partial-test-runs-filter-testsuite-path-args) |
| `coverage.report_output.junit` | No | — | File path to write JUnit XML coverage report (for CI dashboards — GitLab CI, Jenkins, SonarQube, Bitrise). A missing parent directory is created automatically at bootstrap (applies to every report output); a failed creation or an unwritable parent directory is FATAL at bootstrap. See [Coverage output formats](ci.md#coverage-output-formats) |
| `coverage.report_output.json` | No | — | File path to write machine-readable JSON coverage report (custom dashboards, analytics, scripted gating). Schema: [`coverage-json-schema.md`](coverage-json-schema.md) |
| `coverage.report_output.html` | No | — | File path to write self-contained HTML coverage report (PR comments, CI artifact preview, offline review). See [`coverage-html-output.md`](coverage-html-output.md) |
| `coverage.console_report` | No | `default` (`summary` under a [detected coding agent](#agent-failure-output)) | Console output mode: `default`, `all`, `uncovered_only`, `active_only`, or `summary` (overridden by `GESSO_CONSOLE_OUTPUT` env var) |
| `validation.format` | No | `auto` | Validation failure output format for all framework adapters: `auto`, `text`, `json`, or `agent` (overridden by `GESSO_VALIDATION_FORMAT` env var). `auto` is `agent` under a detected coding agent and `text` otherwise. See [Agent failure output](#agent-failure-output) and [Validation JSON schema](validation-json-schema.md#selecting-json-failure-output-in-adapters) |
| `validation.max_errors` | No | `20` | Maximum validation errors reported per request/response, `0` = unlimited. Process-wide default for validators constructed without an explicit `maxErrors` argument (the [framework-agnostic usage](#framework-agnostic)); the PSR-7, Symfony, and Laravel adapters follow it. See [Controlling the number of validation errors](#controlling-the-number-of-validation-errors) |
| `validation.skip_response_codes` | No | `[]` | Status-code regex patterns whose responses skip body validation. With `[]` every status is validated, 5xx included. Same process-wide default rule as `validation.max_errors` |
| `validation.skip_request_validation_response_codes` | No | `['422', '400']` | Status-code regex patterns enabling the documented-4xx request downgrade: an invalid request that yields a matching, spec-documented status is reported Skipped instead of Failure. Same process-wide default rule as `validation.max_errors` |
| `baseline.violations` | No | — | Violation baseline file path. Running the suite with `GESSO_BASELINE_GENERATE=1` records every contract violation instead of failing and writes the sorted, versioned baseline here at run end (refused on partial runs; parallel workers stage their fingerprints in sidecars for `gesso coverage:merge --baseline="violations=…"` to union — see [Generating under parallel runners](baseline.md#generating-under-parallel-runners)). On normal runs the file is loaded (missing or malformed file is FATAL) and failures whose every violation is baselined are suppressed — only **new** violations fail. See the [baseline adoption guide](baseline.md) |
| `baseline_stale.violations` | No | `note` | How baseline entries that no longer occur during a full run are reported: `off` (not evaluated), `note` (listed as removable), or `fail` (listed and the run exits non-zero). Requires `baseline.violations`; skipped on partial runs. Under parallel runners `gesso coverage:merge` evaluates it on the workers' combined hits — see [Ratcheting down under parallel runners](baseline.md#ratcheting-down-under-parallel-runners). See [Ratcheting down](baseline.md#ratcheting-down) |
| `coverage.sidecar_dir` | No | `sys_get_temp_dir()/openapi-coverage-sidecars` | Directory exporting processes drop their JSON sidecar into — paratest workers, or CI shards that set `GESSO_SIDECAR_TOKEN`. Used only when the state is merged afterwards; see [Parallel test runners](parallel.md) and [Sharded CI jobs](parallel.md#sharded-ci-jobs) |
| `coverage.min_coverage.endpoint` | No | — | Minimum fully covered endpoint percentage (`0`–`100`). See [Coverage threshold gate](coverage.md#coverage-threshold-gate) |
| `coverage.min_coverage.response` | No | — | Minimum validated response-row percentage (`0`–`100`) |
| `coverage.min_coverage.sdk_exercise` | No | — | Minimum eligible response-schema percentage attempted by SDK decoder callbacks (`0`–`100`) |
| `coverage.min_coverage.constrained_response` | No | — | Minimum percentage of validated response rows that are not [unconstrained](coverage.md#unconstrained-responses) (`0`–`100`, rounded down); `100` fails on any unconstrained row (`GSO410`) |
| `coverage.min_coverage.strict` | No | `true` | When true, any configured coverage-threshold miss exits non-zero; `false` only warns |
| `strict.additional_properties.run` | No | `off` | Undocumented response-property gate: `off`, `warn`, or `fail`. See [`strict-additional-properties.md`](strict-additional-properties.md) |
| `strict.additional_properties.per_call` | No | `off` | Immediate undocumented response-property warning: `off` or `warn`. Pair with PHPUnit `failOnWarning="true"` for per-test failure. |
| `phpunit.default_testsuite_as_full` | No | `false` | Opt-in. When `true` and PHPUnit's `includeTestSuites` resolves exactly to the configured `defaultTestSuite`, treat the run as full instead of partial (so the [strict required](strict-required.md) gate and the coverage outputs aren't suppressed). See [default_testsuite_as_full opt-in](ci.md#default_testsuite_as_full-opt-in) for trade-offs |
| `validation.enforce_discriminator` | No | `true` | When `true` (default), `discriminator` + `mapping` is enforced via `if`/`then` lowering so a body that lies about its type fails. Set to `false` to strip `discriminator` without enforcing (no warning either). See [Schema features → discriminator](supported-features.md#schema-features) |
| `validation.acknowledged_unvalidatable_schemes` | No | `[]` | `components.securitySchemes` names acknowledged as unvalidatable. Suppresses the one-shot `[security]` silent-pass warning for exactly those schemes; every other unvalidatable scheme keeps warning. See [Acknowledging an unvalidatable security scheme](#acknowledging-an-unvalidatable-security-scheme) |

*Not required if you call `OpenApiSpecLoader::configure()` manually. Laravel
without the extension uses the application's `openapi/` directory when it is unset.

**Set at least one of the two; an omitted one is derived from the other. There
is no built-in spec name, but a single `openapi.yaml`, `.yml` or `.json` in the
project root [needs none of the three](configuration.md#a-document-in-the-project-root).

### Server base paths

A request path matches the base paths the spec's `servers` declare. With
`servers: [{ url: "https://api.example.com/api" }]` and a `/pets` path, a
request to `/api/pets` matches `/pets`, and coverage records `GET /pets`:

- The path as written is tried first, so an app booted at the root, or behind
  a gateway that removed the prefix, still matches `/pets`.
- Every `servers` entry counts, at the root, on a path item, or on an
  operation. A base path matches a path only when the path's servers declare
  it: an operation's `servers` replace its path item's, which replace the
  root's.
- A templated `url` takes its variables' `default`s. A `url` with only a host,
  or the path `/`, declares no base path.
- When two base paths reach different spec paths, neither matches, and the
  failure names both.

Setting `spec.strip_prefixes` turns server base paths off: only the listed
prefixes are removed. A failed match then names the base path to add:

```text
No matching path found in 'petstore' spec for GET /api/pets
  the spec's servers declare base path '/api'; /pets matches after removing it.
  Server base paths are not applied while spec.strip_prefixes is set — add '/api' to it in gesso.php.
  closest spec paths:
    - GET /pets
```

[ADR 0008](adr/0008-server-base-paths-in-path-matching.md) records the rules.

## 3. Use in tests

### With Laravel (recommended)

Laravel reads the same root `gesso.php` as the PHPUnit extension, so the spec
directory, prefixes, and validation policy are written once and `gesso:routes`
and runtime validation compare the same paths. The service provider gives
`spec.base_path` and `spec.strip_prefixes` to the spec loader, so assertions work
without the extension; a loader that the extension or a bootstrap script has
configured is left as it is. Without the extension there is no coverage report, and
`coverage`, `strict`, `baseline`, `baseline_stale`, `enum_drift` and `validation.format` have no
effect on the test run. Laravel-only switches live under `laravel`:

```php
<?php // gesso.php, at the application root

return [
    'spec' => [
        'base_path' => 'openapi',   // also used by gesso:routes / gesso:stubs
        'default' => 'front',
        'names' => ['front'],
        'strip_prefixes' => ['/api'],
    ],
    'validation' => [
        'max_errors' => 20,                    // 0 = unlimited
        'enforce_discriminator' => true,
        'skip_response_codes' => [],          // e.g. ['5\d\d'] to skip server errors
    ],
    'laravel' => [
        'auto_assert' => true,            // the default: check every response
        'auto_validate_request' => true,  // the default: check every request
    ],
];
```

`php artisan vendor:publish --tag=gesso` writes a starter `gesso.php` to the
application root. Since 3.0 Laravel no longer reads the flat keys of a v2
`config/gesso.php`: one still present fails at boot naming its `gesso.php` key.
In a test, override a setting under the same path, for example
`config()->set('gesso.laravel.auto_assert', false)`. See [Laravel route parity](laravel-route-parity.md) for filters,
JSON output, and CI exit codes.

With `spec.default` set, use the trait — no per-class override needed:

```php
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

class GetPetsTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_list_pets(): void
    {
        // The trait checks the request and the response.
        $this->get('/api/v1/pets')->assertOk();
    }
}
```

To use a different spec for a specific test class, add the `#[OpenApiSpec]` attribute:

```php
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

#[OpenApiSpec('admin')]
class AdminGetUsersTest extends TestCase
{
    use ValidatesOpenApiSchema;

    // All tests in this class use the 'admin' spec
}
```

You can also specify the spec per test method. Method-level attributes take priority over class-level:

```php
#[OpenApiSpec('front')]
class MixedApiTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_front_endpoint(): void
    {
        // Uses 'front' from class-level attribute
    }

    #[OpenApiSpec('admin')]
    public function test_admin_endpoint(): void
    {
        // Uses 'admin' from method-level attribute (overrides class)
    }
}
```

Resolution priority (highest to lowest) — the first match wins:

| # | Layer | Typical use |
|---|---|---|
| 1 | Method-level `#[OpenApiSpec]` attribute | Per-test override inside a class whose other tests target a different spec |
| 2 | Class-level `#[OpenApiSpec]` attribute  | Default spec for a class whose tests all hit the same API surface |
| 3 | `openApiSpec()` method override          | Class-specific spec without the attribute (e.g. dynamically chosen at runtime) |
| 4 | `spec.default` in `gesso.php` | Project-wide default set once |

Concrete example where all four layers are populated (class name differs from the earlier `MixedApiTest` example so both snippets can coexist in one project):

```php
use Studio\Gesso\Attribute\OpenApiSpec;

// gesso.php → ['spec' => ['default' => 'front']]   (layer 4)

#[OpenApiSpec('admin')]                                             // layer 2
class AllLayersPriorityTest extends TestCase
{
    use ValidatesOpenApiSchema;

    protected function openApiSpec(): string                        // layer 3
    {
        return 'internal';
    }

    public function test_uses_class_attr(): void
    {
        // Resolves to 'admin' — layer 2 wins over layer 3 and layer 4.
    }

    #[OpenApiSpec('experimental')]                                  // layer 1
    public function test_uses_method_attr(): void
    {
        // Resolves to 'experimental' — layer 1 wins over all lower layers.
    }
}
```

If every layer is absent (no attributes, `openApiSpec()` not overridden, `spec.default` empty, and `spec.names` not naming exactly one spec), the assertion fails with a message that points at each opt-in location:

```
openApiSpec() must return a non-empty spec name, but an empty string was returned.
Either add #[OpenApiSpec('your-spec')] to your test class or method,
override openApiSpec() in your test class, or set spec.default in gesso.php.
```

> **Note:** `openApiSpec()` remains the original extension hook and is fully backward-compatible — overriding it works exactly as before.

### With Symfony

For Symfony projects, mix the `OpenApiAssertions` trait into a `WebTestCase` (or any PHPUnit test). It validates HttpFoundation `Request` / `Response` objects directly against the spec — no PSR-7 conversion required — and records endpoint coverage the same way the Laravel adapter does.

```php
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Symfony\OpenApiAssertions;

#[OpenApiSpec('front')]
final class PetsTest extends WebTestCase
{
    use OpenApiAssertions;

    public function test_list_pets(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/v1/pets');

        // Validates both the request and the response of the last client call.
        $this->assertOpenApiExchange($client);
    }
}
```

You can also pass HttpFoundation objects directly — useful when you are not driving the test through the kernel browser:

```php
// Response only (the Request supplies the HTTP method and path):
$this->assertOpenApiResponse($response, $request);

// Request only (optionally pass the response status for the documented-4xx downgrade):
$this->assertOpenApiRequest($request, $response->getStatusCode());
```

Spec resolution uses the same `#[OpenApiSpec]` attribute / `openApiSpec()` chain as the framework-agnostic usage below. Without either, set `spec.default` in `gesso.php`; the attribute and an `openApiSpec()` override still win. The `validation.max_errors` and skip-code hooks follow the same shared settings unless overridden. Spec files are still discovered through the [PHPUnit extension](#2-configure-the-phpunit-extension) (`spec.base_path`) or a direct `OpenApiSpecLoader::configure()` call.

> **Requires `symfony/http-foundation`.** Symfony projects already depend on it; it is listed under `suggest` so standalone installs aren't forced to pull it in.

### Framework-agnostic

You can use the `#[OpenApiSpec]` attribute with the `OpenApiSpecResolver` trait in any PHPUnit test.
Validators constructed without explicit arguments pick up
`validation.max_errors`, `validation.skip_response_codes`, and
`validation.skip_request_validation_response_codes` from `gesso.php` (applied by
the extension), and when no attribute or `openApiSpec()` override names a spec,
`resolveOpenApiSpec()` falls back to `spec.default` — so a plain suite can
configure the validation policy entirely from `gesso.php`:

```php
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Spec\OpenApiSpecResolver;
use Studio\Gesso\OpenApiResponseValidator;

#[OpenApiSpec('front')]
class GetPetsTest extends TestCase
{
    use OpenApiSpecResolver;

    public function test_list_pets(): void
    {
        $specName = $this->resolveOpenApiSpec(); // 'front'
        $validator = new OpenApiResponseValidator();
        $result = $validator->validate(
            specName: $specName,
            method: 'GET',
            requestPath: '/api/v1/pets',
            statusCode: 200,
            responseBody: DecodedBody::present($decodedJsonBody),
            responseContentType: 'application/json',
        );

        $this->assertTrue($result->isValid(), $result->errorMessage());
    }
}
```

Or without the attribute, pass the spec name directly:

```php
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;

// Configure once (e.g., in bootstrap)
OpenApiSpecLoader::configure(__DIR__ . '/openapi/bundled', ['/api']);

// In your test
$validator = new OpenApiResponseValidator();
$result = $validator->validate(
    specName: 'front',
    method: 'GET',
    requestPath: '/api/v1/pets',
    statusCode: 200,
    responseBody: DecodedBody::present($decodedJsonBody),
    responseContentType: 'application/json', // optional: enables content negotiation
);

$this->assertTrue($result->isValid(), $result->errorMessage());
```

## Controlling the number of validation errors

By default, up to **20** validation errors are reported per response. You can change this via the constructor:

```php
// Report up to 5 errors
$validator = new OpenApiResponseValidator(maxErrors: 5);

// Report all errors (unlimited)
$validator = new OpenApiResponseValidator(maxErrors: 0);

// Stop at first error
$validator = new OpenApiResponseValidator(maxErrors: 1);
```

Set `validation.max_errors` in `gesso.php`. Laravel reads it directly; for
plain PHPUnit, PSR-7, and Symfony suites the extension applies it as the
process-wide default that
validators constructed without an explicit `maxErrors` argument, and the
adapters' `openApiMaxErrors()` hooks, pick up
— see the [settings table](#2-configure-the-phpunit-extension).

## Reproduction commands in failure output

Adapter assertions (Laravel, Symfony, Pest, PSR-7) include a one-line curl
command when the request fits in the failure report.

```text
OpenAPI schema validation failed for POST /v1/pets (spec: front):
[GSO112] [/name] The data (integer) must match the type: string
Reproduce: curl -X POST 'https://api.example.test/v1/pets' -H 'Authorization: <redacted>' -H 'Content-Type: application/json' --data '{"name":42}'
```

Each error line starts with its [failure code](failure-codes.md);
`vendor/bin/gesso explain GSO112` says what it means and how to fix it.
When the failing schema came from a `$ref` or a `components.schemas` entry,
the line ends with where it was declared, the file relative to
`spec.base_path` and the JSON Pointer inside it:
`[GSO112] [/name] The data (integer) must match the type: string (schema: front.json#/components/schemas/Pet)`.
See `schema_origin` in [validation-json-schema.md](validation-json-schema.md#issue)
for when it is left out.
The PSR-7 exchange assertion prefixes each error line with its `[request]` /
`[response]` side label and ends with one `Reproduce:` line for the whole
exchange. In the JSON failure output mode the same command is carried in the
document's `reproduce_command` field instead of a trailing line — see
[validation-json-schema.md](validation-json-schema.md).

Assertion output limits the complete shell-quoted command to **4,096 bytes**.
An individual argument over that budget can be skipped before quoting.
If the command is too large or cannot be constructed, text and agent output
show `Reproduce: [omitted because the request is too large or unavailable]`.
JSON uses `"reproduce_command": null`. The original issues and their
`truncated` flag are preserved. Gesso never prints a shortened command
for an oversized reproduction. The limit does not apply to an explicit
`ExploredCase::curlSnippet()` export.

The validator applies `validation.max_errors` to each object, array, and
`required` list on its own, so a failure can list more issues than the cap and
still have cut some. When one of them reached the cap, the list ends with
`... possibly more (raise validation.max_errors to see all)`, the JSON
document has `"truncated": true`, and `OpenApiValidationResult::isTruncated()`
returns `true`. The validator does not record what it skipped, so the marker
also appears when exactly `validation.max_errors` violations were all there
was, and on every failure at `validation.max_errors` 1. Raise
`validation.max_errors` (or set it to `0`) to see everything.

### Agent failure output

`validation.format` defaults to `auto`: `text` normally, and the compact
`agent` shape when the tests run under an AI coding agent. Outside an agent the
output is the `text` shape above. An explicit `text` or `json`
(in `gesso.php` or `GESSO_VALIDATION_FORMAT`) always wins; set `agent` to use
the shape anywhere.

An agent is detected by a non-empty value in one of these environment
variables, the table [laravel/agent-detector](https://github.com/laravel/agent-detector)
uses: `AI_AGENT`, `CLAUDECODE`, `CLAUDE_CODE`, `CURSOR_AGENT`,
`CODEX_SANDBOX`, `CODEX_CI`, `CODEX_THREAD_ID`,
`CODEX_SANDBOX_NETWORK_DISABLED`, `GEMINI_CLI`, `QWEN_CODE`, `COPILOT_CLI`,
`COPILOT_MODEL`, `COPILOT_ALLOW_ALL`, `OPENCODE`, `OPENCODE_CLIENT`,
`AMP_CURRENT_THREAD_ID`, `AUGMENT_AGENT`, `JUNIE_DATA`,
`MATTERHORN_SESSION_ID`, `KIRO_AGENT_PATH`, `CLINE_ACTIVE`,
`WINDSURF_CASCADE_TERMINAL`, `ANTIGRAVITY_AGENT`, `PI_CODING_AGENT`,
`GROK_PLUGIN_ROOT`, `KIMI_PLUGIN_ROOT`, `GOOSE_TERMINAL`.

The agent shape keeps one issue per line, with no ANSI and no pretty-printed
JSON, so wrappers that keep the failure message verbatim (such as
[laravel/pao](https://github.com/laravel/pao)) still carry it. Each line has
the failure code and the message, which starts with the failing location when
there is one. After ` | ` come the side (`request` or `response`), method,
path, status, content type, then `schema=` (the schema pointer), `origin=`
(where that schema was declared, `front.json#/components/schemas/Pet`, or
`#/components/schemas/Pet` when the file is unknown), `actual=` and
`expected=` when known. The code, location and reason come first so that they
survive a runner that shortens messages, such as PHPUnit 13.5's
`--details-limit`. One `Context:`, one `Reproduce:` and one `Explain:` line
follow, and PHPUnit's "Failed asserting that false is true." suffix is dropped:

```text
[GSO212] [/data/0/id] The data (string) must match the type: integer | response GET /v1/pets 200 application/json schema=/properties/data/items/properties/id/type origin=front.json#/components/schemas/Pet actual="not-an-integer" expected="integer"
Context: OpenAPI schema validation failed for GET /v1/pets (spec: front)
Reproduce: curl -X GET 'https://api.example.test/v1/pets'
Explain: vendor/bin/gesso explain GSO212
```

`Explain:` names the first failure code. When there are others, an
`Other codes: GSO211, GSO213` line follows it.

When an assertion reports more issues than
`validation.max_errors`, the list stops at that many and ends with
`... N more`, or with
`... N more, possibly others (raise validation.max_errors to see all)` when
the validator may also have stopped collecting at the cap. The PSR-7 exchange
assertion prefixes only that last line with `[request]` or `[response]`,
because each issue line already names its side after ` | `. The
agent line layout may gain fields in minor releases; parse the `json` format
when you need a stable contract.

The built-in curl command uses the
[configured field names](configuration.md#redacted-values) to redact values.
The defaults apply across text, agent and JSON failure reports.

- `Authorization`, `Proxy-Authorization`, and `Cookie` header values, plus
  any header whose name contains `api-key` / `api_key` / `apikey`, `token`,
  `secret`, or `password` / `passwd` (case-insensitive), become `<redacted>`.
- Query-string values whose parameter name matches the same pattern are
  redacted too (OpenAPI supports `apiKey` security in query parameters).
- URL userinfo (`https://user:pass@host`) becomes `https://<redacted>@host`.
- For `application/x-www-form-urlencoded`, matching form fields are redacted.
- For `application/json` and `+json`, matching fields are redacted at every
  depth, including inside arrays. For example, `{"user":{"password":"demo","id":42}}`
  becomes `{"user":{"password":"<redacted>","id":42}}`. If the JSON cannot
  be parsed, the command omits `--data`. Other media types omit the body too.
  When redaction changes or drops the body, curl computes its own length.

Treat failure output as sensitive. A secret in a scalar body or under a name
outside the configured list can still appear. The fuzzing API's
`ExploredCase::curlSnippet(redactSensitiveHeaders: false)` opts out for
local debugging ([fuzzing.md](fuzzing.md)). The command is rendered only
when an assertion actually fails, so a passing PSR-7 assertion never
re-reads the body stream for output — validation itself still decodes
seekable streams (and restores the cursor) either way.

## Skipping responses by status code

Every status is validated by default, 5xx included: an undocumented `500` fails with `GSO203`, and a documented one is checked against its schema. So a controller that throws does not pass the contract assertion. In Laravel, the failure also names the exception the application threw.

To skip statuses, set `validation.skip_response_codes` in `gesso.php`. A skipped response passes without body validation, and coverage reports it as skipped, not covered:

```php
return [
    'validation' => [
        // Skip all 5xx
        'skip_response_codes' => ['5\d\d'],

        // Widen to also skip all 4xx
        // 'skip_response_codes' => ['4\d\d', '5\d\d'],
    ],
];
```

`gesso.php` reaches the validators through the PHPUnit extension (and, under Laravel, the service provider). Or pass directly to `OpenApiResponseValidator`:

```php
$validator = new OpenApiResponseValidator(skipResponseCodes: ['5\d\d']);
```

Notes:

- Patterns are regex strings **without** `/` delimiters or `^$` anchors; they are anchored automatically, so `5\d\d` matches exactly `500`–`599` (not `5000`).
- The skip check sits **between** the "path / method not in spec" checks and the "status code not defined" / schema-validation checks. A skipped code therefore suppresses both status-code failure modes (undocumented code AND body mismatch for a documented code), but typos in the request path or method still fail loudly.
- Skipped responses do not count as covered — the endpoint was exercised, just not schema-validated. The same applies to non-JSON content types the schema engine cannot evaluate. `OpenApiValidationResult::isSkipped()` returns `true` for status-code skips **and** for responses/requests whose body could not be schema-validated because the spec declared it under a non-JSON content type (with a `schema` the JSON Schema engine cannot evaluate). A schema-less `204` and a non-JSON content type with no `schema` have nothing to validate and still return a plain `success()`.
- `OpenApiValidationResult::isSkipped()` is exposed for callers who want to distinguish a skip from a genuine success. `skipReason()` identifies the matched pattern. `outcome()` returns an `OpenApiValidationOutcome` enum (`Success` / `Failure` / `Skipped`) for callers who want exhaustive `match` handling instead of two bool predicates.
- **Observability trade-off**: a skipped status does not fail this assertion, and a documented error response that accepts the framework's error body passes. Keep your HTTP-level assertions (`$response->assertOk()`, status-code expectations in the test) alongside the contract check so a stray error still surfaces — the contract assertion alone is not a substitute for status-code assertions on happy paths.
- **Coverage signal**: skipped responses surface as their own row inside each endpoint's response table — `⚠` (`:warning:` in Markdown) on the per-`(status, content-type)` line, with the matched skip pattern shown inline. The endpoint marker becomes `◐` (partial) when other responses are still validated, or stays `✓` only when every declared response is covered. A response that was validated and never passed is `violated` (`!`) and does not count either; see [coverage](coverage.md). The response-level rate (`responseCovered / responseTotal`) excludes skipped definitions, so a happy-path regression that returns a skipped status in every test does not hide behind a 100% endpoint count. `skipReason()` is available on each `OpenApiValidationResult` for callers who want to log the matched pattern from a custom renderer.

## Auto-assert every response

Forgetting `$this->assertOpenApiResponse($response)` in a test would leave the contract silently unchecked. In Laravel the trait therefore validates every response produced by the HTTP helpers (`laravel.auto_assert`):

```php
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

class GetPetsTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_list_pets(): void
    {
        // Contract is checked automatically — no explicit assert call needed.
        $this->get('/api/v1/pets')->assertOk();
    }
}
```

Notes:

- Defaults to `true` since 3.0. Set `laravel.auto_assert` to `false` to validate only what a test asserts explicitly.
- A response to a path, method or status that the document lacks fails. Leave a call or a test out with [`withoutValidation()`](#per-request-skip-with-withoutvalidation) or [`#[SkipOpenApi]`](#opting-out-with-skipopenapi).
- An explicit assertion with other terms than the automatic one (another spec, `skipResponseCodes:`) runs after it. Put `withoutResponseValidation()` or `skipResponseCode()` before the call.
- Auto-assert hooks into `MakesHttpRequests::createTestResponse()`. Responses you construct manually (outside `$this->get()`, `$this->post()`, etc.) are not touched.
- Idempotency is keyed on the `(spec, method, path)` tuple. Calling `assertOpenApiResponse($response)` after auto-assert with the matching signature is a no-op. Calling it with a different `method`/`path` — or a different `#[OpenApiSpec]` — runs validation again.
- When auto-assert fails, the exception is thrown from inside `$this->get(...)`, so any chained assertion on the same line (`$this->get(...)->assertOk()`) will not run. This is usually what you want — the schema failure takes precedence over status-code checks.
- `auto_assert` accepts boolean-compatible values (`true`/`false`/`"1"`/`"0"`/`"true"`/`"false"`) so an environment-driven value works. Unrecognized values fail the test loudly with a clear message, not silently.
- Streamed responses (`StreamedResponse`, binary downloads) cause `getContent()` to return `false`, which fails auto-assert with a clear message. Put `withoutResponseValidation()` before a call that streams.

## Opting out with `#[SkipOpenApi]`

Some tests intentionally return responses that violate the spec (error-injection tests, experimental endpoints with a not-yet-finalized contract, etc.). For these, use the `#[SkipOpenApi]` attribute to opt out of auto-assert without turning the feature off globally:

```php
use Studio\Gesso\Attribute\SkipOpenApi;

class ExperimentalApiTest extends TestCase
{
    use ValidatesOpenApiSchema;

    #[Test]
    #[SkipOpenApi(reason: 'endpoint is behind an experimental flag')]
    public function test_experimental_endpoint(): void
    {
        $this->get('/v1/experimental');  // auto-assert is skipped
    }
}
```

The attribute can also be applied at the class level to skip every method in that class. A method-level `#[SkipOpenApi]` fully shadows the class-level one — only the method-level attribute (and its `reason`) is inspected.

### Requiring a reason

`laravel.require_skip_reason` decides what a `#[SkipOpenApi]` without a
`reason:` does when it suppresses a call's automatic validation:

| Value | Effect |
| --- | --- |
| `warn` (default) | One `[Gesso] WARNING: [GSO002] …` line on STDERR per test. No PHP warning or deprecation is raised, so `failOnWarning` / `failOnDeprecation` do not fail the run. |
| `fail` | The test fails with `[GSO002] … is marked #[SkipOpenApi] without a reason.` |
| `off` | Nothing is printed. The skip is still listed in the coverage report. |

A reason that is empty or only whitespace counts as missing; `'0'` is a reason.
The check runs only where the attribute actually suppressed something: a test
whose automatic validation is off, an explicit `assertOpenApiResponse()`, and a
`withOpenApiTarget()` call are not checked. See
[GSO002](failure-codes.md#gso002).

Notes:

- `#[SkipOpenApi]` suppresses **auto-assert only**. Explicit calls to `assertOpenApiResponse()` still run — the assertion is the user's direct intent.
- When auto-assert is skipped and no explicit assertion is made, the request is not a coverage observation: an operation reached only by skipped tests stays uncovered. The coverage report still lists the skip, per operation and reason, so skipped tests do not vanish (see [coverage](coverage.md#skipopenapi-in-the-report)). If you call `assertOpenApiResponse()` explicitly on a skipped test, validation runs and coverage is recorded as usual.
- If a test is marked `#[SkipOpenApi]` and still calls `assertOpenApiResponse()` explicitly, an advisory warning is written to `STDERR` and a user deprecation is raised to flag the contradictory intent. The assertion is not suppressed — fix the cause by removing either the attribute or the explicit call.
- The attribute is resolved via reflection on the direct class only; a class-level `#[SkipOpenApi]` on an abstract parent is **not** inherited by subclasses. Apply the attribute on each concrete test class (or per method) instead.

## Per-request skip with `withoutValidation()`

When only a single request should skip validation — e.g., exercising a legacy endpoint during a staged migration — use the fluent `withoutValidation()` API instead of annotating the whole method:

```php
class PetApiTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_legacy_endpoint(): void
    {
        // Only this HTTP call skips validation.
        $this->withoutValidation()
            ->get('/v1/pets/legacy')
            ->assertOk();

        // The next call is validated as usual.
        $this->get('/v1/pets')->assertOk();
    }
}
```

Three scopes are available:

- `withoutValidation()` — skip both request and response validation
- `withoutResponseValidation()` — skip response validation only
- `withoutRequestValidation()` — skip request validation only (active when `auto_validate_request` is on)

Notes:

- The flag applies to **exactly one HTTP call**. It is consumed on the next `$this->get()` / `$this->post()` / etc., then automatically resets — a second consecutive call validates normally.
- Scoped to auto-assert only, like `#[SkipOpenApi]`. An explicit `assertOpenApiResponse()` call still runs regardless of the flag.
- No coverage is recorded for the skipped request.
- Each method returns `$this`, so both `$this->withoutValidation()->get(...)` and the step-by-step form (`$this->withoutValidation(); $this->get(...);`) work.

## Expect a contract violation with `expectInvalidRequest()`

A negative test sends input the spec forbids on purpose. Declare that before the call, and the test asserts the violation instead of failing on it:

```php
$this->expectInvalidRequest()
    ->postJson('/v1/pets', ['not_name' => 'x'])
    ->assertUnprocessable();

$this->expectInvalidResponse()->get('/v1/pets/legacy');
```

- The test fails when the request (or response) matches the spec, and, for `expectInvalidResponse()`, when its validation is skipped. The failure carries the code [`GSO003`](failure-codes.md#gso003).
- It runs whether or not `auto_validate_request` (or `auto_assert`) is on. `expectInvalidRequest()` ignores `validation.skip_request_validation_response_codes`, so a documented 4xx does not hide the violation.
- Like `withoutValidation()`, it covers exactly one HTTP call. The other side of that call is validated as usual.

## Per-request status-code skip with `skipResponseCode()`

`withoutValidation()` is all-or-nothing for a request. When you only need to suppress a specific status code — e.g., a flaky `404` while a fixture is being repaired — `skipResponseCode()` adds a one-off skip on top of the config-level set:

```php
class PetApiTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_endpoint_returning_a_documented_404(): void
    {
        // Only this call treats 404 as a skip; other calls keep the default behavior.
        $this->skipResponseCode(404)
            ->get('/v1/pets/missing')
            ->assertNotFound();
    }
}
```

Argument shapes:

- **`int`** — exact match, anchored. `skipResponseCode(500)` matches `"500"` only, never `"5000"` or `"50"`.
- **`string`** — regex pattern (anchored automatically). `skipResponseCode('4\d\d')` matches the entire `4xx` range.
- **`array`** — expanded one level. Mixed types are allowed: `skipResponseCode([404, '5\d\d'])`.
- **Variadic** — multiple positional arguments work too: `skipResponseCode(404, 500, '5\d\d')`.

Notes:

- **Merged** with `validation.skip_response_codes` — per-request codes ADD to the config set rather than replacing it. With `['5\d\d']` in the config, `skipResponseCode(404)` skips both `404` and every `5xx`.
- **One HTTP call**: same consumption model as `withoutValidation()`. The codes are consumed on the next auto-assert attempt and reset, so the next call falls back to the config-level set.
- **Auto-assert only**. Explicit `assertOpenApiResponse()` calls ignore per-request codes — explicit calls are the user's direct intent.
- **Chainable**: returns `$this`. Multiple chained calls accumulate (`$this->skipResponseCode(404)->skipResponseCode(503)` registers both).

## Raw JSON request bodies with `jsonRaw()`

Laravel's `postJson()` / `patchJson()` / `json()` take a PHP array, so an empty
payload is always sent as `[]` — which fails a `type: object` request schema.
`jsonRaw()` is `json()` with a pre-encoded body: the string is sent verbatim,
and the call goes through the same auto-assert / auto-validate-request hook as
the other HTTP helpers.

```php
// `{}` is the canonical empty-object body.
$this->jsonRaw('PATCH', '/v1/pets/42', '{}')->assertOk();

// Defaults match json(): Content-Type / Accept application/json and
// CONTENT_LENGTH. Pass headers to override them.
$this->jsonRaw('PATCH', '/v1/pets/42', '{"name":"Rex"}', ['CONTENT_TYPE' => 'application/merge-patch+json']);
```

Symfony needs no helper: `$client->request('PATCH', $uri, server: ['CONTENT_TYPE' => 'application/json'], content: '{}')`
already sends raw JSON.

## Auto-validate every request

Request-side contract drift (missing query params, body-shape divergence, absent security headers) would go undetected unless the test explicitly checks for it. In Laravel the trait therefore runs `OpenApiRequestValidator` against every request the HTTP helpers dispatch. Both keys below default to `true` since 3.0:

```php
// gesso.php
return [
    'spec' => ['default' => 'front'],
    'laravel' => [
        'auto_validate_request' => true,
        'auto_inject_dummy_credentials' => true, // see below
    ],
];
```

Validation covers path / query / header parameters, request body (JSON Schema), and security schemes. Failures raise a PHPUnit assertion error from inside the HTTP call, exactly like `auto_assert`.

Notes:

- Independent of `auto_assert` — either side can be switched off on its own.
- `withoutRequestValidation()` and `#[SkipOpenApi]` both opt a single call (or a whole test) out of request validation, with the same per-request semantics already documented for response-side auto-assert.
- `auto_validate_request` accepts boolean-compatible values (`"true"`, `"1"`, etc.) like `auto_assert`. Unrecognized values fail the test loudly.
- Coverage is recorded for every matched request path, so auto-validate-request without auto-assert still lights up your coverage report.

## Skip request validation when the response is a documented 4xx

Tests that intentionally send invalid input to verify the impl returns a documented 422 / 400 would otherwise double-fail under `auto_validate_request`: the request is genuinely spec-invalid (that's the point), but the test only cares about asserting the 4xx response. By default, the library downgrades the request validation result from Failure to Skipped when the response status matches `validation.skip_request_validation_response_codes` AND the spec documents that status for the operation. Default `['422', '400']`:

```php
return [
    'validation' => [
        // default — downgrade documented 422 / 400 responses, keep undocumented 4xx loud
        'skip_request_validation_response_codes' => ['422', '400'],

        // strict — every spec violation surfaces, even for documented 4xx
        // 'skip_request_validation_response_codes' => [],

        // wider net — downgrade every documented 4xx
        // 'skip_request_validation_response_codes' => ['4\d\d'],
    ],
];
```

Notes:

- **Documented-only**: the downgrade only applies when the response status is in the matched operation's `responses` map (exact match, range key like `4XX`, or `default`). An undocumented 4xx still fails — that's a real spec gap.
- **Failure-only**: a request that passes validation cleanly stays Success even if the response is a documented 4xx (legitimate business-logic 422 on a perfectly-shaped payload is not demoted).
- **Coverage**: downgraded requests are recorded with the skip reason so the coverage report distinguishes "request was validated cleanly" from "request was downgraded because of a documented 4xx".

## Report spec-valid requests a validation rule rejects

A request that passes request validation but gets a 422 from a Laravel
validation rule the schema could have expressed is drift: a client generated
from the spec sends it and fails. With `laravel.rule_rejections` the trait
reads the handled `ValidationException` on the response and reports each
such rule as `[GSO117]`:

```php
return [
    'laravel' => [
        'auto_validate_request' => true, // required: the check reads the request verdict
        'rule_rejections' => 'fail',     // 'off' (default), 'warn' (STDERR), or 'fail'
    ],
];
```

```text
OpenAPI request for POST /v1/pets is valid against the spec but was rejected by Laravel validation (spec: front):
[GSO117] name: rejected by Laravel rule max:5, but the request is valid against the spec. Schema keywords that can express it: maxLength, maximum, maxItems.
```

Only rules with a schema equivalent are reported:

| Laravel rule | Schema keyword |
| --- | --- |
| `required` | `required`; `minLength`, `minItems` or a non-null `type` when the value was empty |
| `present` | `required` |
| `string`, `integer`, `numeric`, `boolean` | `type` |
| `array` | `type`; `properties` and `additionalProperties` for `array:keys` |
| `in`, `Rule::enum()` | `enum` |
| `min`, `max`, `size`, `between` | `minLength` / `maxLength`, `minimum` / `maximum`, `minItems` / `maxItems` |

`unique`, `exists`, custom rules and closures, conditional rules
(`required_if`, ...), rules that compare fields (`gt`, `same`, ...), and
format rules (`email`, `uuid`, `regex`, ...) are ignored, as is any rule on an
uploaded file. A conditional rule built with `Rule::requiredIf()` resolves to
`required` before validation, so when its condition holds it is reported as
`required`.

Notes:

- **Success only**: a request the spec rejects, or whose validation was
  downgraded by a documented 4xx, skipped, or turned off for the call
  (`withoutRequestValidation()`, `#[SkipOpenApi]`, `expectInvalidRequest()`),
  is never reported.
- **Fields**: `parameter` in the JSON output is the Laravel attribute with
  array indexes as `*` (`items.*.name`); the message names the real one
  (`items.1.name`). The message does not quote the value sent; the
  `Reproduce:` curl line carries the request as usual.
- **Not seen**: a `FormRequest::failedValidation()` override that throws
  `HttpResponseException`, `withoutExceptionHandling()`, and an exception
  handler or middleware that replaces the response hide the validator.
  A call through `withOpenApiTarget()` (webhooks, callbacks) is not checked.
- **False positives**: a `Validator::make()` on data other than the request
  is reported as if it checked the request. Middleware such as `TrimStrings`
  and `ConvertEmptyStringsToNull` run before the rules, so a `required` or
  `string` rule can reject a value the spec accepts as sent; a field the spec
  does not declare can be reported for `required`. Use
  `withoutRequestValidation()` for that call, `warn`, or the
  [violation baseline](baseline.md).
- `warn` prints a line once per path, field, and rule within a test and does
  not record a baseline entry; `fail` goes through the violation baseline like
  any other request failure.

## Auto-inject dummy credentials

When `auto_validate_request=true`, endpoints whose spec declares an enforceable security scheme (`http` + `bearer`, or `apiKey` in header / cookie / query) fail the security check unless the test supplies the credential. Test suites that authenticate via `actingAs()` or middleware bypass never set real credentials, so `auto_inject_dummy_credentials`, which defaults to `true` since 3.0, puts fixed dummy values into the validator's view of the request:

```php
class SecureEndpointTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_secure_endpoint(): void
    {
        $this->actingAs(User::factory()->create());

        // No header set, but auto-inject lets request validation pass.
        $this->get('/v1/secure/bearer')->assertOk();
    }
}
```

Notes:

- **View-only rewrite**: the Symfony `Request` itself is not modified; Laravel has already dispatched by the time the trait runs. The inject exists purely to prevent the security check from false-failing.
- **Injected kinds**: `Authorization: Bearer test-token` for `http` + `bearer`, and a fixed `test-api-key` value for every `apiKey` scheme (header / cookie / query) the operation declares. `oauth2`, `openIdConnect`, `mutualTLS`, and non-bearer `http` schemes are silent-passed by the validator and therefore not injected.
- **Never overrides non-empty user values**: if the test already set a non-empty value for the credential slot — an `Authorization` header in any case, the named cookie, or the named query / header parameter — the user's value wins, even when it is deliberately malformed. Empty-string values count as absent and are injected over, matching the validator's own missing-credential definition.
- **Applies to every request check of the trait**: the automatic one, `expectInvalidRequest()`, and Pest's `toMatchOpenApiRequest()`, also with `auto_validate_request` off.
- **What it hides**: a request without credentials to a secured operation passes the request check, so an endpoint that forgot its middleware is not reported. The [`ignored_auth`](contract-checks.md#ignored_auth) contract check finds it. Set the key to `false` where tests send real credentials.
- **Bearer only**: set `laravel.auto_inject_dummy_credentials = 'bearer'` to inject only HTTP Bearer credentials (the behavior of v2's removed `auto_inject_dummy_bearer` key); `true` also injects `apiKey` schemes.

## Acknowledging an unvalidatable security scheme

The validator cannot enforce `oauth2`, `openIdConnect`, `mutualTLS`, or `http` schemes other than `bearer` (basic, digest, …). Requests secured only by such a scheme silently pass the security check, and the first encounter per scheme emits a one-shot `E_USER_WARNING` so the silent pass does not stay invisible (see the [warning channel](supported-features.md#diagnostic-channels-e_user_warning-and-e_user_deprecated)).

With PHPUnit's `failOnWarning="true"` that warning fails a test — and because it is one-shot, *which* test fails depends on execution order. When the scheme genuinely cannot be avoided (e.g. RFC 7009 / RFC 7662 mandate HTTP Basic client authentication for token revocation / introspection endpoints) and the authentication is covered by a dedicated test, acknowledge the scheme **by name** instead of filtering `E_USER_WARNING` globally:

```php
// gesso.php (read by Laravel and the PHPUnit extension alike)
return [
    'spec' => ['base_path' => 'openapi'],
    'validation' => [
        // components.securitySchemes keys covered by a dedicated auth test.
        'acknowledged_unvalidatable_schemes' => ['ClientBasicAuth'],
    ],
    'laravel' => ['auto_validate_request' => true],
];
```

Notes:

- **Scheme-scoped, not global**: only the listed scheme names stop warning. Any other unvalidatable scheme — including one added to the spec later — still warns.
- **The list cannot rot**: acknowledging a name that is not defined in `components.securitySchemes`, or one the validator *can* enforce (`http` + `bearer`, `apiKey`), itself emits a one-shot warning. These rot warnings carry the `[Gesso]` prefix (not `[security]`) — route them accordingly in a prefix-matching error handler.
- **Validation behavior is unchanged**: acknowledged schemes were already silently passed; the acknowledgement only silences the warning.
- `gesso doctor` reads the same `validation.acknowledged_unvalidatable_schemes` from `gesso.php` (or takes `--acknowledge-unvalidatable-scheme`) — see [the doctor guide](doctor.md#acknowledged-unvalidatable-security-schemes).

## HTTP `$ref` resolution (opt-in)

Local `$ref` is resolved automatically. HTTP(S) `$ref` is **disabled by default**: a spec containing `$ref: 'https://example.com/pet.yaml'` rejects with `RemoteRefDisallowed` until you opt in. This keeps tests offline-by-default and prevents an attacker-controlled spec from making the test runner reach arbitrary URLs.

To enable HTTP refs, install a PSR-18 client + PSR-17 request factory and pass them along with `allowRemoteRefs: true`:

```bash
# Install your preferred PSR-18 client (Guzzle 7+ shown; Symfony HttpClient + adapter, Buzz,
# or any other PSR-18 implementation works the same).
composer require --dev guzzlehttp/guzzle
```

```php
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Studio\Gesso\Spec\OpenApiSpecLoader;

OpenApiSpecLoader::configure(
    basePath: 'openapi/',
    httpClient: new Client(),       // PSR-18 ClientInterface
    requestFactory: new HttpFactory(), // PSR-17 RequestFactoryInterface
    allowRemoteRefs: true,
    allowedRemoteRefHosts: ['specs.example.com'],
    maxRemoteRefBytes: 10_485_760, // optional; 10 MiB default per document
);
```

The library does not bundle an HTTP client — pick whichever your project already uses. (Guzzle 7+ implements PSR-18 directly; Guzzle 6 needs an adapter.)

Remote-reference diagnostics remove URL userinfo and query values before they
reach exception messages or CI logs. Configure authentication on the HTTP
client instead of embedding credentials in a `$ref` URL. Raw PSR-18 transport
and response-body stream exceptions are not chained into the public exception
because a nested cause may contain unsanitized request data; the sanitized
top-level message is retained.
The original `$ref` argument is also replaced with its diagnostic-safe form
before network operations, so exception traces remain redacted even when
`zend.exception_ignore_args=Off`.

Remote access requires a non-empty `allowedRemoteRefHosts` list. Matching is
case-insensitive against the URL's exact host; schemes, ports, paths, and
userinfo do not belong in the list. Every nested remote `$ref` is checked, so
a document served by an allowed host cannot redirect resolution to another
host through an absolute `$ref`. Configure the injected PSR-18 client not to
follow redirects and use the canonical URL instead: a client-side redirect
would otherwise happen below Gesso's host-policy boundary.

This follows OWASP's SSRF guidance to prefer an allowlist and disable redirect
following. DNS and network-layer controls remain the application's
responsibility because PSR-18 does not expose connection-level address policy.
[See the OWASP SSRF Prevention Cheat Sheet.](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html)

Each remote document is limited to 10 MiB by default. Gesso checks a valid
`Content-Length`, the PSR-7 stream's known size, and the bytes actually read, so
a missing or false size header cannot bypass the limit. Set
`maxRemoteRefBytes` to a positive integer only when a trusted contract is
larger. A PSR-18 client may buffer a response before returning its PSR-7 stream;
also configure client-level timeouts and transfer limits where the selected
implementation supports them. This bounds the transport as well as Gesso's
parser boundary. See the [PSR-7 stream rationale](https://www.php-fig.org/psr/psr-7/#13-streams).

Misconfiguration is caught early:

| Setup | Result |
| --- | --- |
| `allowRemoteRefs: true` without `$httpClient` / `$requestFactory` | `InvalidArgumentException` at `configure()` |
| `allowRemoteRefs: true` without `allowedRemoteRefHosts` | `InvalidArgumentException` at `configure()` |
| HTTP(S) `$ref` targets an unlisted host | `InvalidOpenApiSpecException` with reason `RemoteRefHostDisallowed`; no request is sent |
| `$httpClient` set but `allowRemoteRefs: false` | `InvalidArgumentException` at `configure()` (silent misuse impossible) |
| `allowRemoteRefs: true` + client + ref to URL that 4xx/5xx | `InvalidOpenApiSpecException` with reason `RemoteRefFetchFailed` |
| `allowRemoteRefs: true` + client + ref to URL that 3xx | `RemoteRefFetchFailed` with redirect target — keep redirects disabled and use the canonical URL |
| Remote response exceeds `maxRemoteRefBytes` | `RemoteRefFetchFailed` before parsing; raise the limit only for a trusted contract |
| `allowRemoteRefs: true` + client + ref to URL with no detectable format | reason `UnsupportedExtension` (URL extension or `Content-Type` header is required) |

Format detection prefers the URL's filename extension (`.json` / `.yaml` / `.yml`) and falls back to the response's `Content-Type` (`application/json`, `application/*+json`, `application/yaml`, `text/yaml`, etc.). URLs without a recognisable extension still work as long as the server sets a usable `Content-Type`.

Inside an HTTP-loaded document, relative `$refs` resolve against the URL per RFC 3986: a `$ref: './pet.yaml'` inside `https://example.com/openapi.json` fetches `https://example.com/pet.yaml`.

## Remote spec sources (opt-in)

Normally a named spec resolves to a file under `basePath`. When the contract
lives in a central registry or a separate spec repository (spec-first orgs,
API gateways), `remoteSpecs` lets a name resolve to an HTTP(S) entry document
instead — including a private GitHub repository — without vendoring the file
into every service repo:

```php
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\RemoteSpecSource;

OpenApiSpecLoader::configure(
    basePath: 'openapi/',                    // still used for filesystem specs
    httpClient: new Client(['allow_redirects' => false]),
    requestFactory: new HttpFactory(),
    allowRemoteRefs: true,
    allowedRemoteRefHosts: ['raw.githubusercontent.com'],
    remoteSpecs: [
        // Private GitHub repo via a fine-grained PAT with contents:read.
        'front' => new RemoteSpecSource(
            'https://raw.githubusercontent.com/acme/api-specs/main/bundled/front.json',
            authorizationEnv: 'GESSO_SPEC_TOKEN',
        ),
        // Unauthenticated internal registry: a plain URL works too.
        'admin' => 'https://specs.internal.example.com/admin/openapi.yaml',
    ],
);
```

```bash
# GitHub raw content accepts a PAT as a bearer token.
export GESSO_SPEC_TOKEN='Bearer github_pat_…'
```

After that, `front` and `admin` behave like any other spec name — in
`spec.names` for coverage, in `#[OpenApiSpec(...)]` attributes, and in the direct
validators. Call `configure()` from your PHPUnit bootstrap file; a
`spec.base_path` in `gesso.php` then replaces only the base path (and the
prefixes, when `spec.strip_prefixes` is set) and keeps your HTTP client,
allowlist, and `remoteSpecs`. Keep `spec.names` so remote documents are eagerly
fetched and structurally validated at bootstrap.

Rules and behavior:

- **Same opt-in as HTTP `$ref`s.** `remoteSpecs` requires `allowRemoteRefs:
  true`, the PSR-18/PSR-17 pair, and every URL's host in
  `allowedRemoteRefHosts` — all enforced at `configure()` time. Redirect
  rejection, the response-size limit, format detection, and URL redaction
  apply exactly as described in the previous section.
- **`authorizationEnv` is provider-agnostic.** The environment variable's
  value is sent verbatim as the `Authorization` header (`Bearer …`,
  `token …`, `Basic …` — whatever the registry expects). A missing or empty
  variable fails loudly with reason `RemoteSpecAuthEnvMissing` before any
  request is sent. The value itself never appears in diagnostics.
- **Credentials are origin-scoped.** The header is sent to the entry
  document's origin only — same scheme, host, and effective port (RFC 6454).
  Relative `$ref`s (which resolve against the entry URL per RFC 3986) and
  same-origin absolute `$ref`s carry it; anything else never does: not a
  cross-host `$ref` (even to another allowlisted host), not another port on
  the same host, and not an `http://` downgrade of an `https://` entry
  document.
- **A mapped name never touches the filesystem.** If `front` is in
  `remoteSpecs`, `openapi/front.json` is ignored for that name.
- **Fetched once per process.** The resolved document is cached under its
  spec name like a local spec; parallel workers fetch once each.

For CI predictability, pin the document to the exact bytes you reviewed:

```php
'front' => new RemoteSpecSource(
    'https://raw.githubusercontent.com/acme/api-specs/main/bundled/front.json',
    authorizationEnv: 'GESSO_SPEC_TOKEN',
    expectedSha256: '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08',
),
```

A mismatch fails with reason `RemoteSpecHashMismatch` (showing expected and
actual digests) before the document is parsed, so an upstream edit — or a
compromised registry — cannot silently change what your tests enforce.
Compute the pin with `curl -s … | shasum -a 256` and commit it; update it
deliberately when the upstream contract changes. If you prefer freshness over
pinning, point the URL at an immutable ref (a commit SHA instead of a branch)
or add ETag caching middleware to the injected PSR-18 client — Gesso
deliberately performs plain conditional-free GETs and leaves transport
caching to the client.
