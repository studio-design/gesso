# Configuration (`gesso.php`)

Gesso 3.0 has one configuration entry point: `gesso.php` at the application
root. The PHPUnit extension, the Laravel service provider and Artisan
commands, and the CLI read the same file, so spec paths, request prefixes, and
validation policy are written once.
The runnable [Scramble example](recipes/scramble.md#run-the-example) exercises
this setup with real HTTP tests and Artisan commands.

## Minimal setup

```php
<?php

declare(strict_types=1);

return [
    'spec' => [
        'base_path' => 'openapi',
        'default' => 'api',
        'names' => ['api'],
        'strip_prefixes' => ['/api'],
    ],
    'coverage' => ['report_output' => ['json' => 'build/coverage.json']],
];
```

Register the extension in `phpunit.xml`:

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

The extension reads `gesso.php` beside the PHPUnit XML file by default; add
`<parameter name="config" value="path/to/gesso.php"/>` only for another
location.

Laravel discovers its application-root `gesso.php` automatically and exposes
it as the `gesso` config namespace under the same key paths
(`config('gesso.spec.default')`, `config('gesso.laravel.auto_assert')`). Keep
the usual `ValidatesOpenApiSchema` trait and assertions in your tests;
override a setting per test with, for example,
`config()->set('gesso.laravel.auto_assert', false)`.
`php artisan vendor:publish --tag=gesso` writes a starter root `gesso.php`.

`spec.names` lists the specs PHPUnit must load and include in coverage (and
that `gesso:routes` compares when `--spec` is absent); `spec.default` selects
the fallback for assertions. Either one is enough for a single-spec project:
an omitted `spec.names` is `[spec.default]`, and an omitted `spec.default` is
the name in `spec.names` when there is exactly one. `spec.strip_prefixes`
controls matching, independently of the `--request-prefix` option used to
generate test requests.

## A document in the project root

A project whose only document is `openapi.yaml`, `openapi.yml` or `openapi.json`
in its root does not have to name it. The root is the directory of `gesso.php`,
or the one where it would be. While `spec.base_path`, `spec.default` and
`spec.names` are all unset, or there is no `gesso.php`, Gesso reads the file as
though this were written:

```php
'spec' => ['base_path' => '.', 'default' => 'openapi'],
```

The PHPUnit extension, Laravel and its commands, Symfony's `gesso:routes`,
`gesso doctor` and `coverage:merge` all follow this rule. Two of the three files
in the root are an error that names them. Set `spec.default` when the
document has another name or is in another directory. A test or a command that
names another spec, for example with `--spec`, also needs `spec.base_path`:
while the file in the root is used, other names are looked up beside it.

## Discovery and relative paths

- PHPUnit resolves the `config` parameter relative to the selected PHPUnit XML
  file. Without the parameter, it looks for `gesso.php` beside that XML file.
  If no XML file is selected, it uses the working directory.
- `vendor/bin/gesso coverage:merge`, `coverage:gate` and `doctor` read
  `--config` (relative to the working directory), or `gesso.php` in the
  working directory when the flag is absent.
- Laravel looks in `Application::basePath()`, independently of the working
  directory. A custom PHPUnit config path should point to that same root file
  when sharing settings with Laravel.
- Paths **inside** `gesso.php` resolve against that file's directory: spec base
  path, report outputs, sidecar directory, and baseline files.
- An explicitly selected missing file, unknown key, invalid value, or PHP
  evaluation error aborts PHPUnit with exit 1 even without `failOnWarning`
  (status 2 on PHPUnit 13.5 and later, which reports the exit as a premature
  end).
  An absent conventional file preserves existing behavior.

For example, `cd tests && ../vendor/bin/phpunit -c ../phpunit.xml` reads the
same specs and writes reports to the same paths as running from the root.
Use plain PHP values and `__DIR__` if needed; Laravel-only helpers such as
`base_path()` and `env()` may be unavailable when PHPUnit reads the file.

## Removed v2 spellings and precedence

The v2 phpunit.xml parameters (other than `config`) and the flat keys of
Laravel's `config/gesso.php` were removed in 3.0. They are not ignored: a
leftover parameter aborts PHPUnit, and a leftover flat key — in a published
`config/gesso.php` or set by `config()->set('gesso.max_errors', …)` in a test —
throws, each naming its `gesso.php` key. The full mapping is in
[`UPGRADING.md`](https://github.com/studio-design/gesso/blob/main/UPGRADING.md#configuration).
`vendor/bin/gesso doctor --spec=… --emit-config > gesso.php`
([doctor](doctor.md#generate-a-gessophp)) generates a starting file.

Omitted keys keep their documented defaults. Without
`spec.names`, `spec.default` and `spec.base_path`,
[the document in the project root](#a-document-in-the-project-root) is used.
Otherwise, with neither `spec.names` nor `spec.default` set, the PHPUnit extension,
`coverage:merge` and `doctor` stop and list the documents found in
`spec.base_path`. An omitted `spec.base_path`
keeps the programmatic loader setup (and `openapi/` for the Artisan commands).
In that case, an explicit `spec.strip_prefixes` still replaces the loader's
prefixes without changing its base path, remote-reference settings, or cached
specs. A declared `spec.base_path` replaces only the loader's base path (and
evicts its cached specs); the remote-reference settings configured in bootstrap
are kept. Either way, an empty `spec.strip_prefixes` list clears the prefixes;
omitting the setting preserves the prefixes configured in bootstrap.

- PHPUnit: format/console environment overrides, then `gesso.php`, then
  defaults.
- Laravel: values set in the `gesso` config namespace (for example by a test),
  then `gesso.php`, then defaults. Lists are replaced as whole values, not
  concatenated.
- CLI: explicit flag, then `gesso.php`, then the built-in default;
  environment variables keep their existing priority.
- Explicit per-test and per-call overrides keep their existing priority.

Laravel's `config:cache` captures the resolved shared settings in its normal
snapshot. While cached, the provider does not evaluate `gesso.php` again.
Run `php artisan config:clear` after changing shared settings before testing;
PHPUnit itself always reads the source file. This follows Laravel's
[configuration cache lifecycle](https://laravel.com/docs/12.x/configuration#configuration-caching).

Booleans in the shared file accept PHP booleans and the strings `true/false`,
`1/0`, `yes/no`, `on/off`, or an empty string (false). Invalid strings fail.
Lists stay arrays, including patterns containing commas:

```php
'validation' => [
    'max_errors' => 10,
    'enforce_discriminator' => 'off',
    'skip_response_codes' => ['5[0-9]{2,2}'],
    'skip_request_validation_response_codes' => [],
],
```

For dummy request credentials, use `laravel.auto_inject_dummy_credentials`:
`true` (the default) fills missing Bearer and API-key credentials, `'bearer'`
fills only missing HTTP Bearer credentials, and `false` disables injection. It applies to
automatic and explicit request checks. Injection changes only the validator's
view, never the dispatched request, and never replaces a populated credential.
A missing API key still fails in `'bearer'` mode, including operations that
require both Bearer and an API key.

## Settings

| Key | What it sets |
| --- | --- |
| `spec.base_path` | Directory of the named spec files |
| `spec.default` | Fallback spec for assertions; the only name in `spec.names` when omitted |
| `spec.names` | Specs PHPUnit loads and reports coverage for; `gesso:routes` default; `[spec.default]` when omitted |
| `spec.strip_prefixes` | Request-path prefixes stripped before matching |
| `spec.cache` / `spec.cache_dir` | [Keep decoded YAML specs between runs](#yaml-spec-cache): on by default, in the system's temporary directory |
| `validation.format` | `auto` (default), `text`, `json`, or `agent` [failure output](setup.md#agent-failure-output) |
| `validation.max_errors` | Errors reported per request/response (`0` = unlimited) |
| `validation.enforce_discriminator` | Discriminator mapping enforcement |
| `validation.acknowledged_unvalidatable_schemes` | Security schemes acknowledged as unvalidatable |
| `validation.skip_response_codes` | Status patterns whose bodies are not validated |
| `validation.skip_request_validation_response_codes` | Documented statuses that downgrade request failures |
| `validation.redact_names` | [Field names whose values are redacted](#redacted-values) |
| `validation.schema_cache_kb` | [Parsed schemas kept between validations](parallel.md#memory-per-worker), in KiB of serialized schema (default `512`, about 14 MB of memory when full). Per process ([experimental](versioning.md#experimental-surfaces)) |
| `strict.required.run` / `.per_call` | [Strict required](strict-required.md) gates |
| `strict.additional_properties.run` / `.per_call` | [Strict additional properties](strict-additional-properties.md) gates |
| `coverage.min_coverage.endpoint` / `.response` / `.sdk_exercise` / `.constrained_response` / `.strict` | [Coverage thresholds](coverage.md#coverage-threshold-gate) |
| `coverage.report_output.markdown` / `.json` / `.junit` / `.html` | Report files |
| `coverage.console_report` | [Console report](coverage.md#console-modes) rows; `summary` under a detected coding agent when unset |
| `coverage.sidecar_dir` | [Parallel](parallel.md) sidecar directory |
| `coverage.schema_branches` | [Schema branches](coverage.md#schema-branches): list nullable locations, arrays, optional properties, `enum` values and `oneOf` / `anyOf` branches with an outcome no response showed (default `false`) |
| `coverage.spec_digest` | Record in the JSON report which spec the run validated against, for [`coverage:gate --require-spec-digest`](coverage-gate.md#reports-collected-against-another-spec) (default `false`) |
| `coverage.traffic_dir` | [Recorded traffic](#recorded-traffic) directory (default `null`, nothing is recorded) ([experimental](versioning.md#experimental-surfaces)) |
| `coverage.test_index` | [Test index](coverage.md#test-index): record which test methods validated each response in the JSON report (default `false`) |
| `baseline.violations` / `baseline.coverage` / `baseline.enum_bindings` / `baseline.rules` | [Baseline](baseline.md) files ([enum bindings](enum-drift.md#binding-baseline), [Laravel rules](laravel-rule-parity.md#baseline)). `baseline.rules` is [experimental](versioning.md#experimental-surfaces) |
| `baseline_stale.violations` / `baseline_stale.coverage` / `baseline_stale.enum_bindings` / `baseline_stale.rules` | Stale-entry handling. `baseline_stale.rules` is [experimental](versioning.md#experimental-surfaces) |
| `enum_drift.enabled` / `.scan_namespaces` / `.fail_on_drift` | [Enum drift](enum-drift.md) |
| `fuzz.cache_memory_mb` | [Memory the explorers keep parsed schemas in](fuzzing.md#memory-for-large-schemas), in megabytes (default `16`) ([experimental](versioning.md#experimental-surfaces)) |
| `phpunit.default_testsuite_as_full` | [Partial-run opt-in](ci.md#default_testsuite_as_full-opt-in) |
| `laravel.auto_assert` / `laravel.auto_validate_request` | [Laravel automatic validation](setup.md#auto-assert-every-response) of responses and requests (both default `true`) |
| `laravel.auto_inject_dummy_credentials` | `true` (default), `'bearer'`, or `false`: [stand in for credentials a test does not send](setup.md#auto-inject-dummy-credentials) |
| `laravel.require_skip_reason` | `off`, `warn` (default), or `fail` for a [`#[SkipOpenApi]` without a reason](setup.md#requiring-a-reason) |
| `laravel.rule_rejections` | `off` (default), `warn`, or `fail` for a [spec-valid request a validation rule rejects](setup.md#report-spec-valid-requests-a-validation-rule-rejects) |
| `laravel.route_parity.external_operation_ids` / `.external_openapi_paths` / `.excluded_route_names` | [Route parity](laravel-route-parity.md) filters |
| `symfony.auto_assert` / `symfony.auto_validate_request` | [Symfony automatic validation](contract-testing-symfony.md#automatic-validation) of responses and requests (both default `true`) |
| `symfony.auto_inject_dummy_credentials` | `true` (default), `'bearer'`, or `false`: stand in for credentials a test does not send, in the automatic validation only |
| `symfony.route_parity.external_operation_ids` / `.external_openapi_paths` / `.excluded_route_names` | [Symfony route parity](symfony-route-parity.md) filters |

Enum-valued keys are matched after trimming and lower-casing, exactly like the
equivalent PHPUnit parameters; the canonical lower-case value is what the
surfaces receive.

Use the existing [setup](setup.md) and [coverage](coverage.md) guides for each
setting's behavior. v2's `enum_spec_base_path` parameter has no successor:
enum bindings resolve by component name.

The `coverage:merge` / `coverage:gate` defaults also come from this file (see
[parallel runners](parallel.md) and [coverage gate](coverage-gate.md)). The
PSR-7 and Symfony policy hooks (`openApiSpec()`, `openApiMaxErrors()`,
`openApiSkipResponseCodes()`, `openApiSkipRequestValidationResponseCodes()`)
default to `spec.default` and the `validation.*` values; an override still
wins. Key names follow
[ADR 0005](adr/0005-v3-configuration-and-cli-naming.md).

## YAML spec cache

Parsing is most of the time a large YAML spec takes to load, and every PHPUnit
process and parallel worker pays it. Gesso keeps the decoded form of a local
YAML file of 100 KB or more, `$ref` targets included, and the next process reads
that instead. A 2.2 MB spec loads in about a fifth of the time.

```php
'spec' => [
    'cache_dir' => 'var/cache', // default: the system's temporary directory
    'cache' => false,           // turn it off
],
```

- The files are in a `gesso-yaml-<user id>` directory (`gesso-yaml` on Windows)
  that only you can read; on Windows, access follows the parent directory. They
  hold the content of the spec. Delete them at any time.
- A changed file is always parsed again: the cache is found by content, not by
  path or date. Files older than 7 days are removed when a new one is written.
- Nothing is kept of a spec fetched over HTTP, or of JSON, which loads as fast
  without it.
- A cache that cannot be used, for example because another user owns the
  directory, is skipped without a message, and the spec is parsed.
- It works for what reads `gesso.php`: the PHPUnit extension, the Laravel
  service provider with its commands, Symfony's `gesso:routes`, and
  `gesso doctor`, `coverage:merge`, `coverage:gate` and `traffic:check`. In
  Laravel, `config('gesso.spec.cache')` applies when the provider boots.

## Redacted values

Failure output replaces a value with `<redacted>` when its field name contains
one of the `validation.redact_names` substrings (case-insensitive). This covers
the [curl reproduction command](setup.md#reproduction-commands-in-failure-output)'s
headers, query parameters, form fields and nested JSON fields, and the `actual`
excerpt of a schema issue. The default is `authorization`, `cookie`, `api_key`,
`api-key`, `apikey`, `token`, `secret`, `password`, and `passwd`.

```php
'validation' => [
    // Replaces the default list: add your own names, or [] to turn it off.
    'redact_names' => ['authorization', 'cookie', 'token', 'secret', 'password', 'ssn'],
],
```

Regardless of this list, Gesso redacts URL userinfo (`user:pass@`) and PHP's
decoded `php-auth-*` server variables. The `actual` excerpt also respects
`format: password`. The curl command uses field names, so include any custom
credential names in the list.

## Recorded traffic

`coverage.traffic_dir` turns on recording: each test process appends every
request and response it validated against a path of the spec to
`<traffic_dir>/traffic-<pid>-<random>.jsonl`, so the exchanges can later be
replayed against another version of the spec with
[`gesso traffic:check`](traffic-check.md). A relative path resolves against
this file's directory. The directory is created `0700`; gesso refuses one that
is a symbolic link, writable by group or other users, or owned by another
user, and then records nothing and prints a warning. Webhook and callback
exchanges and bodies that failed to decode are not recorded. Identical
exchanges are written once per process. The line format is internal to gesso.

A body is kept only for JSON (`application/json`, `+json`) and
`application/x-www-form-urlencoded` content; other bodies, and a line that
would exceed 64 KiB, keep only the fact that a body was present, or that it
could not be told.

> **Warning:** The files contain the JSON bodies your tests sent and received. Values under
> a name that matches `validation.redact_names` or the default list above
> (always applied here, even when `redact_names` is `[]`), values of a
> property or parameter whose name is declared `format: password` anywhere in
> the spec, in headers, path parameters, query and form fields (each name of a
> bracketed key such as `user[pin]` counts) and JSON bodies, the credentials
> in `Authorization` headers (the scheme is kept), and every cookie value are
> replaced by `<redacted>`. Names are matched as they were sent, not as PHP
> normalizes them (`api.key` is not `api_key`). Everything else, such as
> email addresses and names, is kept as is. Treat the files as confidential and
> do not turn recording on in a suite that uses production data or real
> personal data. The `0600` file mode no longer protects a file once it is
> uploaded as a CI artifact: anyone with read access to the repository can
> [download a GitHub Actions artifact](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/download-workflow-artifacts),
> and it is kept for 90 days by default. If you upload the directory, set a
> short `retention-days`; better, record and check in the same job and do not
> upload it.
