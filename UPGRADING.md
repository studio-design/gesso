# Upgrade Guide

This file documents non-trivial upgrades between releases. Patches with
no behaviour change are not listed here — see `CHANGELOG.md` for the
full record.

Sections are ordered newest-first. If you are jumping multiple minors,
read each intermediate section in order — behavioural changes compose.

## From v2.9.x to v3.0.0

v3.0 removes the surfaces deprecated during v2. Upgrade to the latest v2.x
first and run your suite with deprecations visible: every removal below
emitted a `[Gesso deprecation]` notice there, except rows marked *static only*. See
[`docs/migration/v3.md`](docs/migration/v3.md) for the step-by-step guide.
Most of the PHP renames and removals below can be rewritten with the Rector
set `Studio\Gesso\Rector\GessoSetList::V3` (needs `rector/rector` ^2.7):

```bash
vendor/bin/rector process tests --config vendor/studio-design/gesso/src/Rector/config/gesso-v3.php
```

See [`docs/migration/rector.md`](docs/migration/rector.md) for what it
rewrites and what stays manual.

If you send explored cases from `OpenApiEndpointExplorer`,
`OpenApiSpecExplorer`, or `OpenApiContractChecks` into a PHP application
(Symfony, Pest, plain PHPUnit, or contract checks in Laravel), read
[Explored cases write parameters in their declared style](#explored-cases-write-parameters-in-their-declared-style)
first: without `QuerySyntax::Php`, the application receives one element of each
exploded array and nothing reports it.

### Configuration

Gesso 3.0 reads its settings only from the root `gesso.php` (#501, #502).
The PHPUnit extension keeps one parameter, `config`; every other v2
`<parameter>` aborts the run with `[Gesso] FATAL` and names its `gesso.php`
key. Laravel no longer reads the flat keys of `config/gesso.php`: a flat key
still set — in a published `config/gesso.php` or by `config()->set()` in a
test — throws, naming its replacement. Laravel's `gesso` config namespace now
mirrors `gesso.php`, so test overrides use the same paths, for example
`config()->set('gesso.laravel.auto_assert', true)`.
`php artisan vendor:publish --tag=gesso` now writes a starter root `gesso.php`.

To migrate: run `vendor/bin/gesso config:migrate --write`, which writes the
`gesso.php` equivalent to your phpunit.xml parameters and `config/gesso.php`
and lists every other edit (see [`docs/cli.md`](docs/cli.md#migrate-a-configuration-configmigrate)),
or `vendor/bin/gesso doctor --spec=… --emit-config > gesso.php` (or move each value by hand using the table), delete the extension's
`<parameter>` elements except `config`, delete `config/gesso.php`, rename
`config('gesso.…')` lookups and overrides in your tests (`config:migrate`
lists the literal ones under `app/`, `src/`, and `tests/`), and run
`php artisan config:clear`. Values written as comma-separated phpunit.xml
strings become PHP lists; booleans follow the one truth table in
[`docs/configuration.md`](docs/configuration.md).

| v2 spelling | phpunit.xml parameter | Laravel `gesso.` key | `gesso.php` key |
| --- | --- | --- | --- |
| `spec_base_path` | yes | yes | `spec.base_path` |
| `default_spec` | yes | yes | `spec.default` |
| `specs` | yes | yes | `spec.names` |
| `strip_prefixes` | yes | yes | `spec.strip_prefixes` |
| `validation_output` | yes | — | `validation.format` |
| `max_errors` | yes | yes | `validation.max_errors` |
| `enforce_discriminator` | yes | yes | `validation.enforce_discriminator` |
| `acknowledged_unvalidatable_schemes` | yes | yes | `validation.acknowledged_unvalidatable_schemes` |
| `skip_response_codes` | yes | yes | `validation.skip_response_codes` |
| `skip_request_validation_response_codes` | yes | yes | `validation.skip_request_validation_response_codes` |
| `strict_required` | yes | — | `strict.required['run']` |
| `strict_required_per_call` | yes | — | `strict.required['per_call']` |
| `strict_additional_properties` | yes | — | `strict.additional_properties['run']` |
| `strict_additional_properties_per_call` | yes | — | `strict.additional_properties['per_call']` |
| `min_endpoint_coverage` | yes | — | `coverage.min_coverage['endpoint']` |
| `min_response_coverage` | yes | — | `coverage.min_coverage['response']` |
| `min_sdk_exercise_coverage` | yes | — | `coverage.min_coverage['sdk_exercise']` |
| `min_coverage_strict` | yes | — | `coverage.min_coverage['strict']` |
| `output_file` | yes | — | `coverage.report_output['markdown']` |
| `json_output` | yes | — | `coverage.report_output['json']` |
| `junit_output` | yes | — | `coverage.report_output['junit']` |
| `html_output` | yes | — | `coverage.report_output['html']` |
| `console_output` | yes | — | `coverage.console_report` |
| `sidecar_dir` | yes | — | `coverage.sidecar_dir` |
| `baseline_file` | yes | — | `baseline['violations']` |
| `coverage_baseline_file` | yes | — | `baseline['coverage']` |
| `baseline_stale` | yes | — | `baseline_stale['violations']` |
| `coverage_baseline_stale` | yes | — | `baseline_stale['coverage']` |
| `enum_drift_enabled` | yes | — | `enum_drift.enabled` |
| `enum_drift_scan_namespaces` | yes | — | `enum_drift.scan_namespaces` |
| `enum_drift_fail_on_drift` | yes | — | `enum_drift.fail_on_drift` |
| `default_testsuite_as_full` | yes | — | `phpunit.default_testsuite_as_full` |
| `enum_spec_base_path` | yes | — | none — delete it; enum bindings resolve by component name |
| `auto_assert` | — | yes | `laravel.auto_assert` |
| `auto_validate_request` | — | yes | `laravel.auto_validate_request` |
| `auto_inject_dummy_credentials` | — | yes | `laravel.auto_inject_dummy_credentials` |
| `auto_inject_dummy_bearer` | — | yes | `laravel.auto_inject_dummy_credentials = 'bearer'` |
| `route_parity.*` | — | yes | `laravel.route_parity.*` |

The invalid-value warnings for `GESSO_CONSOLE_OUTPUT` and
`coverage.console_report` now carry the `[Gesso]` prefix instead of
`[OpenAPI Coverage]` (#524).

`validation.max_errors` now also applies to `OpenApiPsr7Validator` built
without a `maxErrors` argument and to Laravel's `OpenApiHttpFake`, which used a
fixed cap of 20 whatever it was set to (#883). Only the number of listed issues
changes; no verdict moves. With the key unset the cap stays 20.

### The PSR-7 validator reads the configured skip lists

An `OpenApiPsr7Validator` built without the matching argument now follows
`validation.skip_response_codes` and
`validation.skip_request_validation_response_codes`, as the core validators do
(#1137). A status it skipped silently can now fail, and the reverse. This needs
the PHPUnit extension, which is what reads `gesso.php`.

To keep the old behaviour, pass the old patterns as the `skipResponseCodes`
(`5\d\d`) and `skipRequestValidationResponseCodes` (`422`, `400`) arguments.
With the keys unset this changes no verdict (the new 5xx default has
[its own section](#5xx-responses-are-validated)), and `gesso config:migrate`
writes nothing for it.

### No built-in spec name

v2 loaded a spec called `front` when `specs` was not set, and an assertion
without an attribute failed on an empty name when `default_spec` was not set.
There is no built-in name now. `spec.names` and `spec.default` derive from each
other: an omitted `spec.names` is `[spec.default]`, and an omitted
`spec.default` is the name in `spec.names` when there is exactly one.

With neither set, the PHPUnit extension, `coverage:merge` and `doctor` stop with
an error that lists the documents found in `spec.base_path`. An empty
`spec.names` counts as not set; before, it loaded no spec and the run went on.
To keep the old behaviour, add `front` to `spec.names` in `gesso.php`.

With `spec.base_path` not set either, a single `openapi.yaml`, `openapi.yml` or
`openapi.json` in the project root is used instead of the error. A project that
keeps such a file next to the specs it tests should set `spec.base_path`, also
when it only passes `--spec` to `gesso:routes` or `gesso:stubs`.

With `spec.default` set to another name, no `spec.names`, and a `front`
document on disk, coverage, enum binding and `doctor` now read the default spec
instead of `front`, without an error. Set `spec.names` to keep `front` there.

`gesso config:migrate` writes `front` to `spec.names` for a v2 project that
registers the PHPUnit extension, is recognised by its `<parameter>` elements or
published Laravel config, and names no specs. A project already on `gesso.php`,
including a 3.0 beta, or whose extension had no parameters and no Laravel
config, gets no change from it.

### CLI flags and exit codes

Each removed spelling is now a usage error (exit `2`) whose message names the
replacement, for example
`Unknown argument(s): --specs (removed in Gesso 3.0; use --spec-name)`.

| Command | Removed in 3.0 | Use instead |
| --- | --- | --- |
| `coverage:merge` | `--specs=<a,b>` | `--spec-name=<name>` (repeatable, comma-accepting) |
| `coverage:merge` | `--strip-prefixes=<a,b>` | `--strip-prefix=<prefix>` (repeatable, comma-accepting) |
| `coverage:merge` | `--json-output=<path>` | `--report=json:<path>` |
| `coverage:merge` | `--junit-output=<path>` | `--report=junit:<path>` |
| `coverage:merge` | `--html-output=<path>` | `--report=html:<path>` |
| `coverage:merge` | `--console-output=<mode>` | `--console-report=<mode>` |
| `coverage:merge` | `--min-endpoint-coverage=<pct>` | `--min-coverage="endpoint=<pct>"` |
| `coverage:merge` | `--min-response-coverage=<pct>` | `--min-coverage="response=<pct>"` |
| `coverage:merge` | `--min-sdk-exercise-coverage=<pct>` | `--min-coverage="sdk_exercise=<pct>"` |
| `coverage:merge` | `--min-coverage-strict` | `--min-coverage="strict"` |
| `coverage:merge` | `--baseline-file=<path>` | `--baseline="violations=<path>"` |
| `coverage:merge` | `--coverage-baseline-file=<path>` | `--baseline="coverage=<path>"` |
| `coverage:merge` | `--coverage-baseline-stale=<mode>` | `--baseline-stale="coverage=<mode>"` |
| `coverage:merge` | `--strict-required=<mode>` | `--strict-required="run=<mode>"` |
| `coverage:merge` | `--strict-additional-properties=<mode>` | `--strict-additional-properties="run=<mode>"` |
| `stubs`, `gesso:stubs` | `--output=<dir>` | `--output-dir=<dir>` |
| `coverage:merge` | exit `1` when a sidecar, report, or baseline file cannot be read or written | exit `2`; a check for any non-zero exit needs no change |
| `coverage:merge` | an unknown argument ignored with a `[Gesso] WARNING` | rejected with exit `2`, as `doctor`, `coverage:gate`, and `stubs` already did |

A merge with several sink or threshold flags folds into one grouped flag:
`--min-endpoint-coverage=80 --min-coverage-strict` becomes
`--min-coverage="endpoint=80,strict"`. See [`docs/cli.md`](docs/cli.md#removed-flags).

### Coverage gate and OpenAPI 3.2 dialects

`coverage:gate` can now return GSO401 for unchanged operations when the
OpenAPI version family changes or a schema inherits a different dialect.
Re-run tests covering the [affected responses](docs/coverage-gate.md).
The [published OpenAPI 3.2 dialects](docs/supported-features.md) now run
under JSON Schema 2020-12 in doctor and runtime validation.

### CLI JSON documents

Every JSON document Gesso emits names its version `schema_version`, as the
validation, coverage, and Laravel route-parity documents already did. The
`--format=json` output of `doctor`, `coverage:gate`, and `stubs` (and
`gesso:stubs`) renamed `schemaVersion` to `schema_version` and moved to
version `2`. Their other fields are unchanged. The new `explain` and
`config:migrate` documents start at `schema_version: 1`.

To migrate, read `schema_version` instead of `schemaVersion` in scripts and
CI steps that parse these documents, and accept `2` where they check the
value, for example `jq -e '.schema_version == 2'`. See [the CLI reference](docs/cli.md#gate-json).

`gesso --version` and the `tool.version` field of every JSON document now
report the release tag without its leading `v` (`3.0.0`, `3.0.0-beta.1`)
instead of Composer's normalized version (`3.0.0.0`, `3.0.0.0-beta1`). A branch
install reports its branch name, such as `dev-main`. Scripts that compare the
value against the normalized form need the tag form instead. See
[Installed version](docs/cli.md#installed-version) (#765).

### A missed coverage threshold fails the run

`coverage.min_coverage.strict` now defaults to `true`; it was `false`. A
threshold that the run misses prints `FAIL` and exits 1, in the PHPUnit
extension and in `gesso coverage:merge`, so a CI job that sets one is a gate.
The same applies when a threshold is set and there is nothing to evaluate it
with (no recorded coverage, no worker sidecars), and to a bad
`--min-coverage` value, which exits 2. A partial run such as `--filter` still
skips the gate. `coverage:merge` cannot tell that its workers ran a subset.

To keep the old behaviour, set `coverage.min_coverage.strict` to `false` in
`gesso.php`, or add `strict=false` to the `--min-coverage` flag.

`gesso config:migrate` writes `false` for a v2 project (PHPUnit extension
parameters) that set a threshold without the strict flag. A project already on
`gesso.php`, including a 3.0 beta, gets no change from it.

### Coverage sidecars

Gesso 3.0 merges only sidecars with `envelopeVersion: 10`, the envelope every
worker has written since 2.7 (#505). The 2.x merge also read the legacy
envelopes 2–9 (written by Gesso 1.9–2.6) and the bare coverage state with no
`envelopeVersion`, with a `[Gesso deprecation]` notice since 2.9.0. The 3.0
merge rejects them, exiting `1` with a message that names the writing release
and the fix:

```text
[OpenAPI Coverage] FATAL: invalid sidecar payload: Sidecar envelope version 6
was written by a Gesso 1.9-2.6 worker; Gesso 3 reads envelopeVersion 10 only. …
```

To migrate, install the same Gesso version in the worker and merge steps,
delete any sidecar directory a v2 run left behind (for example, artifacts
restored from an earlier CI run), and re-run the parallel suite. Old sidecars
cannot be converted. See
[versioned sidecar compatibility](docs/versioning.md#versioned-sidecar-compatibility).

Run every worker and the merge step on the same Gesso version; reading another
version's sidecars is not promised.

A parallel worker no longer records strict observations when its own
`strict.required` / `strict.additional_properties` settings are all `off`
(#725); in 2.x every worker recorded them for the merge step. If you enable a
strict gate only through `coverage:merge --strict-required=…` or
`--strict-additional-properties=…`, also set `strict.<check>['run']` in the
`gesso.php` the workers load. Until then the merge reports the workers that
did not record: `fail` exits `1`, `warn` prints a WARNING.

`coverage:merge --strict-required=…` now prints the strict-required NOTE for
observations under `anyOf` / `oneOf` nodes, as the sequential run already did
([#888](https://github.com/studio-design/gesso/issues/888)). The 2.x merge left
those observations out of drift detection without saying so. A log check that
expects no `[OpenAPI Strict Required] NOTE` from the merge step may need
updating.

### A response that only violated its schema is not covered

A response counted as covered as soon as the validator ran on it, whatever the
verdict. It now needs one passing observation
([#1141](https://github.com/studio-design/gesso/issues/1141)). A response that
was checked and only ever failed has the coverage state `violated`. It is left
out of the response rate and therefore of `coverage.min_coverage.response`; its
endpoint is not fully covered for `coverage.min_coverage.endpoint`, and
`coverage.min_coverage.constrained_response` no longer counts it among the
validated rows. The coverage baseline reports it as `GSO403` unless
the file lists it, `coverage:gate` fails a changed one, and `gesso stubs` writes
no stub for it.

A suite in which every violation fails a test sees no change in a green run.
The numbers move when failures do not fail the run: a violation baseline, a
validation whose result is not asserted, or an expected failure. A response
that fails without selecting a media type, such as one with a `Content-Type`
the spec does not declare, marks every row of its status that nothing passed.

No setting restores the old count, and `gesso config:migrate` writes nothing.
To handle the change:

1. Run the suite **without** `GESSO_BASELINE_GENERATE` and fix any new
   failures first.
2. For each violated row, fix the violation so that one test passes validation.
3. To accept violated rows in the coverage baseline instead, run
   `GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit`. That also rewrites the
   violation baseline and the enum binding baseline, so restore those two from
   version control, commit only the coverage baseline, and check it with
   `vendor/bin/gesso baseline:diff`.
4. While you work through them, `coverage.min_coverage.strict` set to `false`
   keeps a missed threshold a warning. The `--min-coverage` flag of
   `coverage:merge` takes `strict=false` for the same.

Code that reads the results changes as follows. An exhaustive `match` on
`ResponseCoverageState` needs a `Violated` arm. A manual
`recordResponseOn()` call records a failed observation with `violated: true`;
without it the call behaves as before. Run every paratest worker and the merge
step on the same Gesso version: an older merge rejects a sidecar with a
violated row, and a newer merge counts an older worker's failures as
validated.

### Enum binding

Enums bind to the spec by component name only
([#508](https://github.com/studio-design/gesso/issues/508)). A backed enum
matches the `components.schemas` entry named after its class (an `Enum`
suffix on either side is ignored) in the configured specs. Keep
`#[BoundToOpenApiEnum]` only for enums whose component has another name.
These surfaces are gone:

- the file-path binding `#[BoundToOpenApiEnum('path/to/file.json')]` and the
  attribute's `$specPath` property (deprecated in 2.8.0). The attribute now
  takes one required argument, the component name; its parameter is still
  called `component`.
- `OpenApiSpecLoader::configure(enumBasePath:)` and `getEnumBasePath()`
  (deprecated in 2.8.0).
- `EnumBindingException::forBinding()` (deprecated in 2.7.0).
- the `EnumBindingReason` cases that only file-path bindings raised
  (deprecated in 2.9.0): `BasePathNotConfigured`, `EnumBasePathNotFound`,
  `EnumSpecBasePathOrphaned`, `SpecFileNotFound`, `MalformedJson`,
  `MalformedYaml`, `YamlLibraryMissing`, `NonMappingRoot`, and
  `EnumKeyMissing`. These raised no notice, so search your code for the
  names, for example an arm of a `match` over `EnumBindingReason`.

```php
// Before (v2)
#[BoundToOpenApiEnum('_shared/components/schemas/enums/IdpAuthorizeErrorCode.json')]
enum IdpErrorEnum: string { /* ... */ }
OpenApiSpecLoader::configure('openapi/bundled', enumBasePath: 'openapi');
EnumBindingException::forBinding($reason, $message, $enumFqcn);
// After (v3)
#[BoundToOpenApiEnum('IdpAuthorizeErrorCode')] // or no attribute when the names match
enum IdpErrorEnum: string { /* ... */ }
OpenApiSpecLoader::configure('openapi/bundled');
new EnumBindingException($reason, $message, $enumFqcn);
```

Enum values are now read only from the documents `OpenApiSpecLoader::load()`
returns, with every `$ref` resolved except recursive ones (documents that were
refused with `GSO305` for such a cycle may now load). To keep per-enum source
files, `$ref` them from `components.schemas`.
A file path left in the attribute is read as a component name and fails as
`ComponentNotFound`. The attribute with no argument fails as `AttributeInvalid`.
See [enum drift detection](docs/enum-drift.md#binding-by-component-name).

### Assertion methods

The assertion methods of the Laravel, Symfony, and PSR-7 traits share three
names: `assertOpenApiResponse()`, `assertOpenApiRequest()`, and
`assertOpenApiExchange()` (deprecated in 2.10.0, which already has the new
names). The response comes first; the request is optional.

| v2 | v3 |
| --- | --- |
| Laravel `assertResponseMatchesOpenApiSchema($response, ...)` | `assertOpenApiResponse($response, ...)`, now public |
| Symfony `assertResponseMatchesOpenApiSchema($request, $response, ...)` | `assertOpenApiResponse($response, $request, ...)` |
| Symfony `assertRequestMatchesOpenApiSchema($request, ...)` | `assertOpenApiRequest($request, ...)` |
| Symfony `assertClientMatchesOpenApiSchema($client, ...)` | `assertOpenApiExchange($client, ...)` |
| PSR-7 `assertPsr7RequestMatchesOpenApiSchema($request, ...)` | `assertOpenApiRequest($request, ...)` |
| PSR-7 `assertPsr7ResponseMatchesOpenApiSchema($request, $response)` | `assertOpenApiResponse($response, $request)` |
| PSR-7 `assertPsr7ResponseForOperationMatchesOpenApiSchema($method, $path, $response)` | `assertOpenApiResponse($response, method: $method, path: $path)` |
| PSR-7 `assertPsr7ExchangeMatchesOpenApiSchema($request, $response)` | `assertOpenApiExchange($request, $response)` |

The Symfony `assertOpenApiResponse()` also takes `method:` and `path:` instead
of a request.

```php
// Before (v2)
$this->assertResponseMatchesOpenApiSchema($request, $response);
// After (v3)
$this->assertOpenApiResponse($response, $request);
```

### Pest expectations

The Pest expectations lose their `Schema` suffix (deprecated in 2.12.0, which
already has the new names). The arguments are unchanged.

| v2 | v3 |
| --- | --- |
| `expect($response)->toMatchOpenApiResponseSchema(...)` | `expect($response)->toMatchOpenApiResponse(...)` |
| `expect($request)->toMatchOpenApiRequestSchema(...)` | `expect($request)->toMatchOpenApiRequest(...)` |

A test that still uses an old name fails with an undefined-method error.

### Server base paths

A request path now matches the base paths the spec's `servers` declare
([ADR 0008](docs/adr/0008-server-base-paths-in-path-matching.md)). A request
to `/api/pets` against `servers: [{ url: "/api" }]` and a `/pets` path matched
nothing in v2 and validates in v3. The path as written is tried first, and a
non-empty `spec.strip_prefixes` turns server base paths off, so a suite that
already configures the prefix behaves as before. A test that expected the
path-not-found failure must set `spec.strip_prefixes` or call a path the spec
does not document.

### Unquoted YAML dates

An unquoted date or date-time in a YAML spec is now a string, as it is in a
JSON spec ([#695](https://github.com/studio-design/gesso/issues/695)). v2
handed validation the Unix timestamp symfony/yaml decodes it to, so
`enum: [2026-06-15]` under `format: date` rejected the real value and doctor
reported GSO314 for `example: 2026-06-15`.

The string is canonical, not the source text: `2026-06-15`, or
`2026-06-15T22:30:00` with the fraction and zone as written. A space separator
becomes `T`, single-digit fields are padded, a date-time at midnight with no
zone reads as a date, and an impossible day rolls over (`2026-02-30` reads as
`2026-03-02`). Quote a value whose exact spelling matters. A test that relied
on the integer must expect the string.

Mapping keys are not covered. A flow mapping with an unquoted date key
(`{2026-06-15: …}`) no longer loads, and a block mapping key (`2026-06-15:`) is
still the timestamp; quote the key in both.

### Cookie parameters are validated

`in: cookie` parameters are now validated like header parameters
([#770](https://github.com/studio-design/gesso/issues/770)). v2 accepted any
request without checking them, so a test that never sends a required cookie,
or sends one its schema rejects, now fails with
[GSO108](docs/failure-codes.md#gso108) where it passed before. Send the
documented cookie, or fix `required` and the schema in the spec. `gesso doctor`
no longer reports cookie parameters as `skipped`.

Laravel's `withCookie()` encrypts the value; the adapter decrypts it with the
application key, as the `EncryptCookies` middleware does, so the schema sees
the plain value. The PSR-7 adapter reads the `Cookie` header when a server
request has no cookie parameters, and Symfony's `OpenApiHttpFake` reads it from
outgoing requests.

### OpenAPI 3.2 cookie parameters follow OAS 3.2.1

In an OpenAPI 3.2 document, an array or object `in: cookie` parameter with
`explode: false` now fails every request to the operation with
[GSO103](docs/failure-codes.md#gso103), and `gesso doctor` reports it as a
`structure` error ([#889](https://github.com/studio-design/gesso/issues/889)).
OAS 3.2.1 §4.12.2.2 makes `explode: false` invalid with `in: cookie`, for both
`style: form` and `style: cookie`, because the Cookie header prohibits
unencoded commas. Earlier v3 betas split the value on `,`. Remove `explode: false` (the
default is `true`), or send the value another way.

A `style: cookie` value in a 3.2 document is no longer percent-decoded
(§4.12.2.2: "any apparent percent-encoding MUST NOT be decoded"): a request
whose `Cookie` header sends `greeting=Hello%2C%20world!` is validated against
`Hello%2C%20world!`, not `Hello, world!`. Gesso reads the raw value from the
`Cookie` header when it decodes to the value the framework parsed; a value the
header does not account for, such as a Laravel cookie decrypted by the
adapter, is read as before. A schema written for the decoded value must
describe the encoded one. `style: form` values, and every cookie in an
OpenAPI 3.0 or 3.1 document, are read as before.

### Parameter styles must be allowed for their location

A `schema` parameter whose `style` its `in` does not allow (for example
`in: header, style: matrix`), or whose `style` / `explode` has the wrong type,
now fails every request to the operation with
[GSO103](docs/failure-codes.md#gso103), and `gesso doctor` reports it as a
`structure` error instead of `COMPATIBLE`
([#958](https://github.com/studio-design/gesso/issues/958)). Earlier versions
read the value with the declared style anyway. The Parameter Object style
values table allows: path — `simple`, `label`, `matrix`; header — `simple`;
query — `form`, `spaceDelimited`, `pipeDelimited`, `deepObject`; cookie —
`form`, plus `cookie` in OpenAPI 3.2 only. Fix the `style`, or remove it to use
the location's default. The explorer refuses such an operation with the same
message.

### Response header styles must be `simple`

A response Header Object with `schema` whose `style` is not `simple` (for
example `style: form`), or whose `style` / `explode` has the wrong type, now
fails response header validation with [GSO204](docs/failure-codes.md#gso204),
and `gesso doctor` reports it as a `structure` error instead of `COMPATIBLE`
([#964](https://github.com/studio-design/gesso/issues/964)). Earlier versions
read the value as `simple` anyway. A Header Object's `style`, if used, must be
`simple` in OpenAPI 3.0, 3.1 and 3.2. Remove the `style` or set it to `simple`.

### Parameters declared with `content` are validated

A path, query, header, or cookie parameter declared with `content` and a JSON
media type is now parsed as JSON and validated against that media type's
schema ([#771](https://github.com/studio-design/gesso/issues/771)). v2 accepted
any value, so a test that sends a value the schema rejects, or one that is not
valid JSON, now fails where it passed before. A non-JSON media type with a
schema returns `Skipped` when the request carries the parameter.

A parameter that declares both or neither of `schema` and `content`, or a
`content` map without exactly one media type, now fails every request to the
operation with [GSO103](docs/failure-codes.md#gso103). v2 ignored an optional
parameter with neither. `gesso doctor` reports these as `structure` errors,
and reports a `content` parameter as `skipped` only when its media type is not
JSON.

### Boolean request and response schemas

In OpenAPI 3.1 and 3.2, doctor now accepts `schema: true` and
`schema: false` on a media type (#1007). The first accepts any present
body and a validated JSON response is reported as unconstrained. The
second reports a body violation for every present value. This also
applies to references and to each record under OpenAPI 3.2
`itemSchema`. A missing required request body still fails.

Use `schema: {type: boolean}` to require a boolean **payload**. Keep
object schemas when targeting OpenAPI 3.0.

### Media type keys with parameters are matched

A body is now validated against a key such as `application/json; charset=utf-8`.
Before, a response to it was skipped and a request to it passed, whatever the
body was. Fix the body or the schema that a new failure names.

A request with a JSON content type that the document declares is now validated
against the schema of that type, as responses already were. Before, it was
validated against the first JSON key of the operation. This only matters for an
operation that declares several JSON types for its request body.

### An undeclared JSON content type fails

A response sent as `application/problem+json` now fails when the document
declares only `application/json` for its status, and the reverse. So does a
request with a body. Before, the body was validated against the first JSON key,
and passed when it fitted. Every other undeclared content type failed already.

Add the media type to the document, or send the documented one. A key of
`application/*` or `*/*` covers every JSON type.

A JSON body that `*/*` covers is now validated against the schema of that key.
Before, a request with such a body passed and a response was skipped.

An undeclared response content type is reported under the issue category
`response.content_type` (`GSO205`), no longer under `response.body`. Entries for
it in a violation baseline still apply. A baseline entry for a body error that
came from the old fallback no longer matches; generate the baseline again.

### SDK exploration covers `*/*` responses

`OpenApiResponseExplorer::exploreSpec()` and `sdk_exercise` coverage now include
a response whose only key for JSON is `*/*`, as they did for `application/*`.
Before, exploration skipped it as unsupported and the coverage did not count it.
The percentage can fall below a configured `coverage.min_coverage.sdk_exercise`,
and `failOnUnmapped()` names such responses. Map them, or give the response the
media type that the server sends.

### Streaming `itemSchema` bodies are validated

In an OpenAPI 3.2 document, a body whose Content-Type is `application/jsonl`,
`application/x-ndjson`, `application/json-seq` (or a `+json-seq` type), or
`text/event-stream` is now split into items and each item is validated against
the media type's `itemSchema` ([#774](https://github.com/studio-design/gesso/issues/774)).
v2 returned `Skipped`, which `isValid()` treats as valid, so a test whose stream
carries a bad item now fails, naming the item first (`[/2/level] …`). Coverage
records these rows as validated instead of skipped, so a coverage baseline
entry for one can go stale, and `gesso doctor` no longer lists these media
types as `skipped`.

The PSR-7 adapter now reads a body of these media types, as it reads a JSON
body: a non-seekable stream is a failure even when the operation declares no
`itemSchema`. Wrap a one-pass stream in a seekable or caching stream. A body
without a sequential Content-Type, a `multipart` item stream, and a 3.0 / 3.1
document still return `Skipped`.

### Webhooks and callbacks are validated

Root `webhooks` and operation `callbacks` can now be validated: a test names
the Path Item with `OpenApiPathItem::webhook()` or `OpenApiPathItem::callback()`
and passes it as `target:` (Laravel: `withOpenApiTarget()`), see
[`docs/webhooks-and-callbacks.md`](docs/webhooks-and-callbacks.md)
([#775](https://github.com/studio-design/gesso/issues/775)). A suite that
passes no target validates exactly as before, but four things change around it:

- `gesso doctor` inspects webhooks and callbacks like `paths`. Its `operations`
  and `responses` counts grow, the `skipped` line it printed for each webhook
  and callback is gone, and a malformed webhook or callback node is a
  `structure` error. A callback nested in a webhook or callback, and `webhooks`
  in an OpenAPI 3.0 document, are still reported as `skipped`.
- An `in: path` parameter on a webhook or callback operation is a doctor
  `structure` error, and a request validated against that target fails: a
  webhook or callback has no path template to fill it.
- For a target validation, `matchedPath()`, `ValidationIssue::$path`, and the
  validation JSON `path` hold the target's address (`#/webhooks/newPet`)
  instead of a path template. The JSON `schema_version` stays 1.
- The coverage report and `coverage:gate` list every webhook and callback
  operation as a row whose path is its address (`POST #/webhooks/newPet`). A
  spec that declares them has more endpoints and responses, so its coverage
  percentages drop and a `coverage.min_coverage['endpoint']` or
  `coverage.min_coverage['response']` threshold in `gesso.php` can start
  failing. An operation that declares no responses can never be fully covered
  itself; the endpoint threshold compares the percentage rounded to one
  decimal, so a `100` threshold fails once such operations bring the rounded
  endpoint percentage below 100.0. A committed coverage baseline fails with GSO403 on each new,
  uncovered webhook or callback response row until it is regenerated; rows
  already in the baseline do not fail. `coverage:gate` now fails on a changed
  webhook or callback response that no test covers, and a change to a
  callback's declaration inside its parent operation also puts the parent
  operation's responses in scope. There is no opt-out. The coverage
  JSON `schema_version` stays 3 and the gate JSON `version` stays 2.

### `#[SkipOpenApi]` without a reason warns

A `#[SkipOpenApi]` that suppresses a call's automatic validation and has no
`reason:` now prints one `[Gesso] WARNING: [GSO002] …` line on STDERR per test
([#741](https://github.com/studio-design/gesso/issues/741)). The default,
`laravel.require_skip_reason = 'warn'`, raises no PHP warning or deprecation,
so a suite with `failOnWarning` or `failOnDeprecation` still passes.

- Add a reason, e.g. `#[SkipOpenApi(reason: 'OAuth callback, not in the spec')]`.
- Set `laravel.require_skip_reason` to `'fail'` to make a missing reason fail
  the test, or to `'off'` to silence the line.

Whatever the setting, the coverage report now lists every skipped call per
operation and reason, the `summary` line counts them, and the coverage JSON
gains `attribute_skipped_requests`, `attribute_skips`, and
`unmatched_attribute_skips` (its `schema_version` stays 3). See
[`#[SkipOpenApi]` in the report](docs/coverage.md#skipopenapi-in-the-report).

### `readOnly` / `writeOnly` apply through `allOf`

A property whose `readOnly` / `writeOnly` marker sits in an `allOf` branch —
`id: {allOf: [{$ref: '#/components/schemas/Id'}]}`, the OpenAPI 3.0 way to
describe a reference — is now enforced like a marker on the property itself
([#772](https://github.com/studio-design/gesso/issues/772)). v2 only read the
property's own top level, so a request that sends such a read-only property, or
a response that returns such a write-only one, now fails where it passed
before. A `oneOf` / `anyOf` property is enforced only when every branch carries
the marker. `gesso doctor` checks examples the same way.

### Whole numbers in schema count keywords

`minLength`, `maxLength`, `minItems`, `maxItems`, `minProperties` and
`maxProperties` now accept non-negative whole numbers decoded as floats
when they fit in a PHP integer. For example, `2`, `2.0` and `2e0` enforce
the same limit. Doctor, request and response validation, and generated
cases all use that limit. Numeric strings, negative numbers, fractions
and values outside the PHP integer range remain schema errors.

For JSON documents Gesso also checks the original number when rounding
could change the result. YAML and schemas supplied as PHP arrays use the
precision of the decoded value. In Draft 06, Draft 07 and 2019-09,
`prefixItems` no longer steers exploration. Use tuple-form `items` there.

### A `default` does not satisfy `required`

A required property that declares a `default` must now be present
([#921](https://github.com/studio-design/gesso/issues/921)). JSON Schema reads
`default` as an annotation, but v2 let it satisfy `required`, so a request or
response body that left such a property out passed. It now fails with a
`required` issue, for OpenAPI 3.0, 3.1, and 3.2. `gesso doctor` checks examples
the same way.

### Unevaluated members are checked at their own location

In OpenAPI 3.1 and 3.2 with JSON Schema 2020-12, a nested property no longer
excuses the same name on its parent. For example, if only `foo.bar` is
declared, a separate top-level `bar` now fails `unevaluatedProperties: false`.
Remove that extra property or declare it at the top level.

With `prefixItems: [true]`, `contains: {type: string}` and
`unevaluatedItems: false`, `[1, "a"]` passes and `[1, 2, "a"]` now fails.
Only matching positions count for `contains`, including when `minContains`
is zero. Arrays in which every item matches can therefore start passing.
A failed branch no longer contributes names or indices. A `$ref` sibling can
use the target's annotations, but the target cannot use the sibling's
([#1021](https://github.com/studio-design/gesso/issues/1021)).

### opis extension keywords are no longer applied

Schemas are read as JSON Schema reads them, without opis' own extensions
([#938](https://github.com/studio-design/gesso/issues/938)). v2 applied
`$filters`, `$slots` / `$inject`, `$pragma`, `$map`, `$globals`, `$vars` URI
templates in `$ref`, relative-JSON-pointer `$ref` and `{"$data": …}` values.
The `$` keywords are now unknown keywords, ignored as JSON Schema ignores them,
and a `$ref` is an ordinary reference, so a body that passed or failed only
because of one can change verdict. A
`{"$data": …}` object is now the keyword's own value: `const` compares the data
with that object, and annotations such as `default` keep it, but a keyword
whose value must be something else (`type`, `enum`, `required`, `format`,
`minimum`, `maxLength`, `pattern`, …) makes the schema invalid. Runtime
validation then fails every body that reaches it, and `gesso doctor` reports
it as a structure error.

Under OpenAPI 3.1 and 3.2, a boolean `exclusiveMinimum` / `exclusiveMaximum` is
now a schema error, reported the same way; write the numeric form
(`exclusiveMinimum: 5`). OpenAPI 3.0 is unchanged. `dependencies` is still
enforced under 3.1 and 3.2. `gesso doctor` and explored cases read schemas the
same way.

### A reused validator follows the loader's configuration

A request or response validator kept across a change of loader configuration
now matches paths with the current spec, strip prefixes and server base paths
([#887](https://github.com/studio-design/gesso/issues/887)). v2 kept the path
matcher the validator first built for each spec name, so after
`OpenApiSpecLoader::configure()` changed the base path or strip prefixes it
could fail with a path-not-found issue on a path a new validator matched.

### Loader configuration under PHPUnit's static backup

With `backupStaticProperties` and no Gesso PHPUnit extension, a loader
configured in the test that first loads `OpenApiSpecLoader` is now kept or
reset as a whole
([#896](https://github.com/studio-design/gesso/issues/896)). The installed
`sebastian/global-state`, a dependency of PHPUnit, decides which: up to 8.0.3
and 9.0.1, later tests see the whole configuration and its loaded specs; from
8.0.4 and 9.0.2, they see none of it. With the older versions, v2 kept the base
path and HTTP client but reset the strip prefixes and remote-reference
settings.

To get the same result with every version, call
`OpenApiSpecLoader::configure()` in the bootstrap file or in `setUp()`, and
`OpenApiSpecLoader::reset()` in a test that must start clean.

### Coverage and deprecations under PHPUnit's static backup

With `backupStaticProperties`, every test's coverage, strict-check,
schema-branch and SDK observations and deprecation counts now reach the report
and the sidecar ([#864](https://github.com/studio-design/gesso/issues/864)).
v2 restored a copy of the trackers after each test, so the report kept only
what the first such test recorded, and the end-of-run deprecation line could be
missing. The same holds without the extension once a test has recorded
anything. A tracker installed with `setCurrent()`, or switched with
`setRecording()`, inside such a test now stays in place for later tests; put
the previous tracker or value back at the end of the test.

### Commands run inside a test keep the suite's loader

`gesso doctor`, `stubs`, `coverage:gate` and `fuzz:export`, and the Artisan
commands `gesso:stubs` and `gesso:routes`, leave `OpenApiSpecLoader` as they
found it ([#897](https://github.com/studio-design/gesso/issues/897)). v2 reset
it, or in the case of `gesso:routes` left the command's own configuration, so a
test that ran one had to call `OpenApiSpecLoader::configure()` again.
`gesso coverage:merge` still configures the loader and leaves it.

### Laravel validates HEAD, OPTIONS and TRACE requests

With `auto_validate_request` on (or after `expectInvalidRequest()`), a Laravel
`HEAD`, `OPTIONS` or `TRACE` call now has its request validated against the
spec's `head`, `options` or `trace` operation
([#886](https://github.com/studio-design/gesso/issues/886)). v2 skipped the
request side for these methods, so an invalid query, header or cookie passed,
and a call to a path that documents only `get` now fails as an undocumented
method. The response side already validated them. The `?HttpMethod` hooks
still receive `null` for these methods; other verbs outside `HttpMethod` stay
unvalidated on the request side.

### Advisory warnings no longer throw in Laravel

Gesso raises a warning for what it cannot check, such as an `oauth2` scheme or
an unknown `format`
([list](docs/supported-features.md#diagnostic-channels-e_user_warning-and-e_user_deprecated)).
In a Laravel test, v2 ended in an `ErrorException` there. The test now gets a
PHPUnit warning, as in any other suite, so a test that failed only for this
reason passes. Set `failOnWarning="true"` in `phpunit.xml` to keep failing.

### Explored cases write parameters in their declared style

`ExploredCase::uri()` now writes path and query parameters in their declared
`style` / `explode` ([#809](https://github.com/studio-design/gesso/issues/809)),
and the new `wireHeaders()` writes headers in their `simple` style. v2 wrote
every query value with PHP's bracket syntax and a path array as `Array`. Each
case is written in a `QuerySyntax`
([table](docs/fuzzing.md#how-parameters-are-written)):

- **The core explorers default to `QuerySyntax::OpenApi`**, the OAS Style
  Examples spelling: `OpenApiEndpointExplorer::explore()` / `exploreInvalid()`,
  `OpenApiSpecExplorer::explore()`, `OpenApiContractChecks::run()`, and
  `gesso fuzz:export`. An exploded array goes out as `ids=1&ids=2`, which PHP
  reads as `"2"`, so a valid case with `minItems: 2` is answered 4xx, and an
  invalid case can arrive valid. If you dispatch into a PHP application, pass
  `querySyntax: QuerySyntax::Php` to `explore()` / `exploreInvalid()`, or call
  `->querySyntax(QuerySyntax::Php)` on the whole-spec and contract-check plans.
- **The Laravel `ExploresOpenApiEndpoint` trait defaults to `QuerySyntax::Php`**
  (`exploreEndpoint()`, `exploreInvalidEndpoint()`, `exploreSpec()`). Exploded
  arrays and `deepObject` keep v2's brackets. Non-exploded arrays and objects
  now arrive as `ids=1,2` / `color=R,100,G,200`, an exploded object as
  `R=100&G=200`, and path values in `simple` / `label` / `matrix`. An
  application that read the bracket form of these declarations now receives
  the declared one.

In both:

- Send headers with `...$case->wireHeaders()` instead of `...$case->headers`;
  `headers`, `query`, and `pathParams` stay the generated values.
- More operations are skipped (`explore()` throws `InvalidArgumentException`)
  when a generated value cannot arrive as generated, for example an element
  holding its style's delimiter, a nested value OAS gives no spelling, or, in
  `Php`, a query name with `.` or a space. A `style` / `explode` with no
  defined serialization, or one the location does not allow
  ([above](#parameter-styles-must-be-allowed-for-their-location)), now fails
  loudly. An optional parameter whose value is `null`,
  `[]`, or `{}` is left out of the case.
- Negative cases keep a parameter mutation only if the receiver reports that
  keyword at that location, so some operations get fewer or no invalid cases.
  A required `Host` header is never removed or changed, and
  `missing_required_header` skips it; in `Php`, so are `User-Agent`,
  `Accept-Language`, and `Accept-Charset` removals.
- `replayToken()` values change (they include the syntax), and replay
  expressions add `querySyntax: QuerySyntax::Php` for a `Php` case.
- `fuzz:export`'s `requests[].uri` is the OAS spelling. To replay a case into a
  PHP application, regenerate it from `seed` and `case` with `QuerySyntax::Php`
  rather than sending `uri`. `schema_version` stays 1.
- `curlSnippet()` redacts sensitive names inside object and list values and in
  path parameters too.
- `ExploredCase::__construct()` takes two optional trailing arguments, the
  operation's parameter declarations and the syntax. A case built without them
  writes every name as v2 did.
- Cookies are generated and mutated
  ([#929](https://github.com/studio-design/gesso/issues/929)): `cookies` holds
  every `in: cookie` parameter, name → value as a cookie bag holds it (an
  exploded object as one cookie per property), and a negative case can target
  one. The other values of a seed are unchanged. Forward `$case->cookies` to
  your client's cookie bag, or send `cookieHeader()` from a PSR-7 client; a
  hook that adds a cookie merges into `withCookies()` instead of replacing the
  map. A cookie `style` / `explode` the explorer cannot write now fails loudly,
  an operation with a required cookie a cookie map cannot carry (an exploded
  array of two or more items, a `style: cookie` value with reserved characters)
  is skipped, and such an optional cookie is left out. `curlSnippet()` sends
  cookies with `-b` instead of a wholly redacted `Cookie` header, showing only
  a cookie that still has its generated value and a name that is not
  sensitive, and `fuzz:export` fills `cookies`.

### 5xx responses are validated

`validation.skip_response_codes` now defaults to `[]`; it was `['5\d\d']`. A
test that gets an undocumented 5xx fails with `GSO203`, and a documented 5xx is
checked against its schema, so a controller that throws no longer passes the
contract assertion. In Laravel the message names the exception. A documented
error response that accepts the framework's error body still passes.

To keep the old behaviour, set `validation.skip_response_codes` in `gesso.php`
to `['5\d\d']`. `gesso.php` reaches the validators through the PHPUnit
extension, and the Laravel trait through the service provider. Without them,
pass `skipResponseCodes: ['5\d\d']` to `new OpenApiResponseValidator()` or
`new OpenApiPsr7Validator()`, or override `openApiSkipResponseCodes()` in the
PSR-7 or Symfony assertion trait. The constant
`OpenApiResponseValidator::DEFAULT_SKIP_RESPONSE_CODES` is `[]` too, so a list
built from it needs `'5\d\d'` written out.

`gesso config:migrate` writes the old list for a v2 project (PHPUnit extension
parameters or a published Laravel config) that did not set one, and for a
project coming from `kirschbaum-development/laravel-openapi-validator`. A
project already on `gesso.php`, including a 3.0 beta, gets no change from it.

### The Laravel trait validates every call

`laravel.auto_assert`, `laravel.auto_validate_request` and
`laravel.auto_inject_dummy_credentials` now default to `true`; they were
`false`. A test case with `ValidatesOpenApiSchema` checks every request it sends
and every response it gets, without `assertOpenApiResponse()`. Before, a suite
with the trait and no assertion was green whatever the application returned.

Tests that passed can now fail because

- the document lacks the path, method or status (`GSO101`, `GSO102`, `GSO203`);
- the request does not match the document, which nothing checked before. A
  documented 422 or 400 still excuses the invalid request that caused it;
- an assertion with its own terms, such as `toMatchOpenApiResponse(spec: 'admin')`,
  now runs after the automatic check. Put `withoutValidation()` before the call.

Leave a test out with `#[SkipOpenApi(reason: '…')]` and a call with
`withoutValidation()`, or record the failures in a
[violation baseline](docs/baseline.md). To keep the old behaviour, add this to
`gesso.php`:

```php
'laravel' => [
    'auto_assert' => false,
    'auto_validate_request' => false,
    'auto_inject_dummy_credentials' => false,
],
```

The third line matters with the other two as well: `toMatchOpenApiRequest()` and
`expectInvalidRequest()` run with the switches off, and no longer report missing
credentials (`GSO107`) while it is `true`.

`gesso config:migrate` writes these lines for a Laravel project in which it finds
v2 settings (PHPUnit extension parameters or a published `config/gesso.php`) that
did not set the keys. A v2 project without either, and a project already on
`gesso.php`, including a 3.0 beta, get no change from it and have to add them.

Symfony's `ValidatesOpenApiExchanges` is new in 3.0 and works the same way. In the
betas up to beta.8 it validated nothing until `symfony.auto_assert` or
`symfony.auto_validate_request` was `true`; both now default to `true`.

### 405 responses need an `Allow` header

The `unsupported_method` contract check now fails a 405 that has no `Allow`
header, as RFC 9110 requires, when the dispatcher returns a response object. A
dispatcher that returns only the status code is checked as before. Laravel and
Symfony set the header on their own 405 responses.

### A failing gate exits after PHPUnit's result

A failing strict gate, or another check that fails the run after the last test
(baseline enforcement or generation, strict required / additional
properties), now ends the process at shutdown, after PHPUnit has finished
([#931](https://github.com/studio-design/gesso/issues/931)). v2 exited inside
PHPUnit's run-finished event, which PHPUnit 13.5 reports as a premature end
with status 2. The run still exits 1, and the gate's `FAIL` line still follows
the coverage report, but PHPUnit's own summary (`Time: …` and `OK (…)` or
`FAILURES!`) is now printed after it, so a run can read `OK` and exit 1. PHPUnit's
own coverage reports, `--generate-baseline`, and other extensions' run-finished
subscribers now also run. Gate on the exit code, not on the summary line.

A configuration error still ends the run at bootstrap with exit 1; PHPUnit 13.5
reports that exit as a premature end with status 2, and no extension API lets
the run end there with another status.

### Contract-check aliases

The `Studio\Gesso\Fuzz\` aliases of the named contract checks are gone
([#503](https://github.com/studio-design/gesso/issues/503); deprecated in
2.7.0). `ContractCheck`, `ContractCheckPlan`, `ContractCheckFailure`,
`ContractCheckSkip`, `ContractCheckSummary`, `OpenApiContractChecks`, and the
`@internal` `ContractCheckProbe` resolve only under `Studio\Gesso\Contract\`.
Generator types (`ExploredCase`, `OpenApiSpecExplorer`, ...) stay in
`Studio\Gesso\Fuzz\`.

```php
// Before (v2)
use Studio\Gesso\Fuzz\OpenApiContractChecks;
// After (v3)
use Studio\Gesso\Contract\OpenApiContractChecks;
```

The v2 notice did not fire for an old name referenced after the class was
already loaded, so search for `Gesso\Fuzz\ContractCheck` and
`Gesso\Fuzz\OpenApiContractChecks` rather than relying on a silent v2.9 run.

### PHPUnit dependency

`phpunit/phpunit` moved from Gesso's `require` to `require-dev`
([#506](https://github.com/studio-design/gesso/issues/506); announced in
2.9.0), so installing Gesso no longer installs a test runner. Declare
PHPUnit 12 or 13 in your own `require-dev` — a current 12.5+ or 13.x
release. Gesso's `^12.0 || ^13.0` range is unchanged: PHPUnit 11 and Pest 3
stay unsupported, and a Composer `conflict` keeps them from being installed
alongside Gesso.

```bash
composer require --dev "phpunit/phpunit:^12.5 || ^13.0"
```

A Laravel 12 application still on PHPUnit 11 or Pest 3 must upgrade the
runner first (for Pest, move to Pest 4):

```bash
composer require --dev "phpunit/phpunit:^12.5" --with-all-dependencies
```

Gesso now declares `ext-dom` (JUnit coverage report) and `ext-filter`, which
it used directly but had received through PHPUnit. Calling a Gesso assertion
without PHPUnit installed throws a `RuntimeException` naming the
`composer require` command instead of a "Class not found" fatal.

The private helpers composed into the assertion traits, deprecated in 2.9.0,
are gone: `failOpenApi()` and `assertOpenApi()` (`ValidatesOpenApiSchema`,
Symfony and PSR-7 `OpenApiAssertions`), `failPsr7()` and `assertPsr7()`
(PSR-7 `OpenApiAssertions`), and `failExplore()` (`ExploresOpenApiEndpoint`).

```php
// Before (v2)
$this->failOpenApi('message');
$this->assertOpenApi($condition, 'message');
// After (v3)
$this->fail('message');
$this->assertTrue($condition, 'message');
```

### Validator body argument

`OpenApiRequestValidator::validate()` and `OpenApiResponseValidator::validate()`
take the body as a `DecodedBody`; a bare array, scalar, or `null` is now a
`TypeError` (deprecated in 2.12.0,
[#892](https://github.com/studio-design/gesso/issues/892)). v2 read a bare
`null` as "no body", so a literal JSON `null` could be validated only with the
envelope. Verdicts do not change. The Laravel, Symfony, PSR-7, and Pest
adapters build the envelope themselves.

```php
// Before (v2)
$validator->validate('front', 'GET', '/pets', 200, ['id' => 1], 'application/json');
$validator->validate('front', 'DELETE', '/pets/1', 204, null);
// After (v3)
$validator->validate('front', 'GET', '/pets', 200, DecodedBody::present(['id' => 1]), 'application/json');
$validator->validate('front', 'DELETE', '/pets/1', 204, DecodedBody::absent());
```

`DecodedBody::fromLegacy($value)` converts a value the way v2 read it. A PHPUnit
stub generated by v2 before 2.12.0 passes a bare body; edit it the same way. See
[`DecodedBody`](docs/api-reference.md#decodedbody).

### Deprecated helper methods

`OpenApiCoverageTracker::hasAnyCoverage()` and the `SkipOpenApiResolver`
trait's private `shouldSkipOpenApi()` (composed into `ValidatesOpenApiSchema`)
are gone; both were deprecated in 2.7.0.

```php
// Before (v2)
OpenApiCoverageTracker::hasAnyCoverage('front');
$this->shouldSkipOpenApi();
// After (v3)
OpenApiCoverageTracker::current()->hasAnyCoverageOn('front');
$this->findSkipOpenApiAttribute() !== null;
```

### A broken `$ref` fails only the operations that reach it

In 2.x one `$ref` without a target stopped the PHPUnit extension, or made every
validation against the spec throw. Now the run starts with a `GSO305` warning,
the operations that reach the reference fail, and the others are validated. A
run in which no test calls such an operation passes, unless a coverage threshold
fails: the operation counts as an endpoint that is not covered. If CI relied on the
extension to reject a broken reference, add
[`vendor/bin/gesso doctor`](docs/doctor.md) to it: it lists every one and exits
non-zero. `OpenApiSpecLoader::load()` still throws.

### Failure results need issues

`OpenApiValidationResult::failure()` without `issues:` throws
`InvalidArgumentException`; it was deprecated in 2.12.0. v2 filled in one
issue with the category `unknown` per error. Pass one `ValidationIssue` per
error, with the same message. Only code that builds results itself, such as a
custom adapter, is affected.

```php
// Before (v2)
OpenApiValidationResult::failure([$message], $path);
// After (v3)
OpenApiValidationResult::failure([$message], $path, issues: [
    new ValidationIssue('response.body', $message, path: $path),
]);
```

`new ValidationIssue('unknown', $message)` is still valid and keeps the v2
category and failure code (`GSO001`).

### Static coverage tracker methods

`OpenApiCoverageTracker`'s static `recordRequest()`, `recordResponse()`,
`getCovered()` and `computeCoverage()` are gone; all four were deprecated in
2.12.0. Call the `…On()` method on `OpenApiCoverageTracker::current()`, with the
same arguments:

```php
// Before (v2)
OpenApiCoverageTracker::recordRequest('front', 'GET', '/v1/pets');
$coverage = OpenApiCoverageTracker::computeCoverage('front');
$callback = OpenApiCoverageTracker::recordResponse(...);
// After (v3)
OpenApiCoverageTracker::current()->recordRequestOn('front', 'GET', '/v1/pets');
$coverage = OpenApiCoverageTracker::current()->computeCoverageOn('front');
$callback = static fn(mixed ...$args) => OpenApiCoverageTracker::current()->recordResponseOn(...$args);
```

Write a callable as a closure, as above, so it looks the tracker up when it
runs. `OpenApiCoverageTracker::current()->recordResponseOn(...)` keeps the
tracker that was current when it was created. A class constant, a property or
parameter default, or an attribute argument cannot hold a closure on PHP 8.3:
build the callable where it is used instead.

The `@internal` statics `OpenApiCoverageTracker::reset()`, `exportState()`,
`importState()` and `recordAttributeSkip()`, and `StrictRequiredTracker`'s
`record()`, `reset()`, `getObservations()`, `exportState()` and
`importState()`, are removed too. A `tearDown()` that called
`OpenApiCoverageTracker::reset()` calls
`OpenApiCoverageTracker::current()->resetOn()`.

### Laravel validator cache leftovers

`ValidatesOpenApiSchema::resetValidatorCache()` (`@internal`) and the trait's
seven private static `$cached*` properties are gone. They have done nothing
since 2.7.0 moved the validator cache onto the test-case instance (see
[Laravel validator cache per test case](#laravel-validator-cache-per-test-case-270)).
Delete any `self::resetValidatorCache()` call from `setUp()` / `tearDown()`.

## Body-validation reliability (2.7.0)

Adapters now preserve the distinction between top-level JSON `{}` and `[]`.
If an endpoint declares `type: object` but returns `[]`, its test now fails;
return `{}` or correct the schema to describe an array. This closes a silent
pass. Existing direct callers passing bare PHP arrays or
`DecodedBody::present([])` keep the legacy empty-object compatibility behavior.
The additive [`DecodedBody::fromJsonValue()`](docs/api-reference.md#decodedbody)
factory lets direct callers opt into unambiguous JSON types.

The same correction applies to **requests**. Laravel's `postJson($uri, [])`
and Symfony's `jsonRequest('POST', $uri, [])` send `[]`, not `{}`, and now fail
an object request schema. Their array-only payload arguments cannot express
an empty object. Send raw JSON instead; `{}` is the canonical empty-object body:

```php
// Laravel (ValidatesOpenApiSchema, 2.9.0+): sent verbatim, auto-assert / auto-validate still apply.
$this->jsonRaw('POST', '/object', '{}');

// Symfony KernelBrowser / HttpKernelBrowser:
$client->request('POST', '/object', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
```

For generated request cases, send the additive `$case->bodyAsJson()` accessor as
the raw content; see the [fuzzing dispatch examples](docs/fuzzing.md).
Do not convert the body to an array or use `JSON_FORCE_OBJECT`: those can
change nested empty objects or genuine arrays too. Literal JSON `null` is
sent as the string `'null'`; omitting content means no body.

Symfony and PSR-7 now retain the presence of opaque non-JSON request bodies,
matching Laravel. A present XML body no longer fails a required-body check as
if it were empty. This does not add XML schema validation: unsupported schemas
still produce `Skipped`. PSR-7 does not consume opaque streams: it uses a known
size, or restores the cursor after inspecting a seekable stream of unknown
size. Inspection is deferred until the resolved contract requires the body;
optional, undeclared, or unmatched bodies are not read. If required presence
cannot be determined safely, it reports only a body-read failure, never a
second "empty body" error. The same rule applies to JSON and form decoding
failures: only the parse/read error is reported for the body, and other
parameter/security errors remain visible even with a documented 4xx response.

Laravel, Symfony, and PSR-7 now share the JSON-or-unspecified decoding rule on
both sides. A parameter-only header such as `; charset=utf-8` has no media type
and follows the missing-type JSON fallback: malformed JSON fails on requests
and responses alike.

`gesso stubs` retains empty objects in media-type examples (including nested
objects) and emits `{}` placeholders for object schemas instead of `[]`.
Placeholders are still TODOs, not guaranteed schema-valid generated cases;
required properties and other constraints may need application-specific values.

`gesso doctor` now reports malformed request-body content nodes using the same
structural rules as runtime validation. Previously clean doctor runs may now
fail with `structure` errors; repair the reported nodes before running tests.
No flags, exit codes, diagnostic categories, or versioned wire formats change.

The Symfony and PSR-7 assertion traits now default `openApiSpec()`,
`openApiMaxErrors()`, `openApiSkipResponseCodes()`, and
`openApiSkipRequestValidationResponseCodes()` to the shared configuration
(`gesso.php`, or the `default_spec` / `max_errors` / `skip_response_codes` /
`skip_request_validation_response_codes` extension parameters). Suites that
set none of these get the same defaults as before. A suite that sets them for the
framework-agnostic path now applies them to Symfony and PSR-7 assertions too —
for example a `skip_response_codes` list applies there as well. Override
the hook to keep a different per-suite value. The Symfony trait gains the two
skip-code hooks PSR-7 already had; per-call `$extraSkipResponseCodes` add to
`openApiSkipResponseCodes()` instead of to a built-in list.

## Deprecations

Every surface v3 removes or renames is deprecated in a v2 minor first, per the
[deprecation policy](docs/versioning.md#deprecation-policy). Using one emits a
one-shot `E_USER_DEPRECATED` naming the replacement and the removal version,
and the PHPUnit extension prints a single end-of-run STDERR line:

```text
[Gesso deprecation] 2 deprecated surface(s) still in use, 45 call(s): laravel.config.auto_inject_dummy_bearer (31), phpunit.enum_spec_base_path (14). All are removed in Gesso 3.0.
```

**If your suite prints no such line on the final v2 minor, upgrading to v3.0
needs no changes for any surface that announces its deprecation at runtime**
(configuration keys you set, CLI flags, environment variables, Artisan commands,
PHP symbols that raise a notice, and wire formats). Work through the table below
until it does. A changed default or meaning raises no notice and is outside that
guarantee; each has its own section above.

Rows whose Surface starts with *static only* are outside that guarantee: enum
cases and Composer constraints cannot raise a notice, because referencing an
enum case runs no Gesso code. Code that still names a removed case (for
example an arm of a `match` over `EnumBindingReason`) breaks in v3 even on a
silent run. Search your code for the names those rows list, or run a static
analyser that reports `@deprecated` symbols, and compare your platform with
the listed Composer floors. See the
[deprecation policy](docs/versioning.md#deprecation-policy).

Code that only *reads* a flat Laravel key, such as
`config('gesso.spec_base_path')`, is outside it too: on 2.x, setting a flat key
raises a notice, but Gesso cannot see a `config()` call it does not make. In 3.0
the key is gone and the read returns `null`. Search your PHP code for
`gesso.<flat key>` before bumping and change the reads together with the bump,
because the new paths are not readable on 2.x. Then run
`vendor/bin/gesso config:migrate --check`
([#794](https://github.com/studio-design/gesso/issues/794)). Neither finds a key
built at runtime, such as `config('gesso.' . $key)`.

The summary line is the signal to trust: it is rendered from recorded
per-process counts by the PHPUnit extension (and by `gesso coverage:merge` for
parallel runs), so it survives environments that mute the raw notice — inside
a booted Laravel app the framework's test error handler absorbs
`E_USER_DEPRECATED`, so `failOnDeprecation` does not trip on these and a
custom error handler sees nothing. A suite that registers neither the
extension nor the merge CLI never prints the line, so its absence proves
nothing there.

| Deprecated in | Surface | Replacement | Removed in |
| --- | --- | --- | --- |
| 2.6.0 | `auto_inject_dummy_bearer` (Laravel config) | `laravel.auto_inject_dummy_credentials` = `'bearer'` (2.7.0+) | 3.0 |
| 2.7.0 | `EnumBindingException::forBinding()` | `new EnumBindingException($reason, $message, $enumFqcn, $specPath, $previous)` | 3.0 |
| 2.12.0 | `OpenApiValidationResult::failure()` without `issues` | `OpenApiValidationResult::failure($errors, issues: $issues)`, with one `ValidationIssue` per error and the same messages; `new ValidationIssue('unknown', $message)` keeps today's category | 3.0 |
| 2.7.0 | `shouldSkipOpenApi()` (private, via `ValidatesOpenApiSchema`) | `$this->findSkipOpenApiAttribute() !== null` | 3.0 |
| 2.7.0 | `OpenApiCoverageTracker::hasAnyCoverage()` (static) | `OpenApiCoverageTracker::current()->hasAnyCoverageOn()` | 3.0 |
| 2.12.0 | `OpenApiCoverageTracker::recordRequest()` (static) | `OpenApiCoverageTracker::current()->recordRequestOn()` | 3.0 |
| 2.12.0 | `OpenApiCoverageTracker::recordResponse()` (static) | `OpenApiCoverageTracker::current()->recordResponseOn()` | 3.0 |
| 2.12.0 | `OpenApiCoverageTracker::getCovered()` (static) | `OpenApiCoverageTracker::current()->getCoveredOn()` | 3.0 |
| 2.12.0 | `OpenApiCoverageTracker::computeCoverage()` (static) | `OpenApiCoverageTracker::current()->computeCoverageOn()` | 3.0 |
| 2.8.0 | `strict_required` (PHPUnit parameter) | `strict.required['run']` in `gesso.php` | 3.0 |
| 2.8.0 | `strict_required_per_call` (PHPUnit parameter) | `strict.required['per_call']` in `gesso.php` | 3.0 |
| 2.8.0 | `strict_additional_properties` (PHPUnit parameter) | `strict.additional_properties['run']` in `gesso.php` | 3.0 |
| 2.8.0 | `strict_additional_properties_per_call` (PHPUnit parameter) | `strict.additional_properties['per_call']` in `gesso.php` | 3.0 |
| 2.8.0 | `min_endpoint_coverage` (PHPUnit parameter) | `coverage.min_coverage['endpoint']` in `gesso.php` | 3.0 |
| 2.8.0 | `min_response_coverage` (PHPUnit parameter) | `coverage.min_coverage['response']` in `gesso.php` | 3.0 |
| 2.8.0 | `min_sdk_exercise_coverage` (PHPUnit parameter) | `coverage.min_coverage['sdk_exercise']` in `gesso.php` | 3.0 |
| 2.8.0 | `min_coverage_strict` (PHPUnit parameter) | `coverage.min_coverage['strict']` in `gesso.php` | 3.0 |
| 2.8.0 | `output_file` (PHPUnit parameter) | `coverage.report_output['markdown']` in `gesso.php` | 3.0 |
| 2.8.0 | `json_output` (PHPUnit parameter) | `coverage.report_output['json']` in `gesso.php` | 3.0 |
| 2.8.0 | `junit_output` (PHPUnit parameter) | `coverage.report_output['junit']` in `gesso.php` | 3.0 |
| 2.8.0 | `html_output` (PHPUnit parameter) | `coverage.report_output['html']` in `gesso.php` | 3.0 |
| 2.8.0 | `console_output` (PHPUnit parameter) | `coverage.console_report` in `gesso.php` | 3.0 |
| 2.8.0 | `baseline_file` (PHPUnit parameter) | `baseline['violations']` in `gesso.php` | 3.0 |
| 2.8.0 | `coverage_baseline_file` (PHPUnit parameter) | `baseline['coverage']` in `gesso.php` | 3.0 |
| 2.8.0 | `baseline_stale` (PHPUnit parameter) | `baseline_stale['violations']` in `gesso.php` | 3.0 |
| 2.8.0 | `coverage_baseline_stale` (PHPUnit parameter) | `baseline_stale['coverage']` in `gesso.php` | 3.0 |
| 2.7.0 | `Studio\Gesso\Fuzz\ContractCheck` | `Studio\Gesso\Contract\ContractCheck` | 3.0 |
| 2.7.0 | `Studio\Gesso\Fuzz\ContractCheckPlan` | `Studio\Gesso\Contract\ContractCheckPlan` | 3.0 |
| 2.7.0 | `Studio\Gesso\Fuzz\ContractCheckProbe` (`@internal`) | `Studio\Gesso\Contract\ContractCheckProbe` | 3.0 |
| 2.7.0 | `Studio\Gesso\Fuzz\ContractCheckFailure` | `Studio\Gesso\Contract\ContractCheckFailure` | 3.0 |
| 2.7.0 | `Studio\Gesso\Fuzz\ContractCheckSkip` | `Studio\Gesso\Contract\ContractCheckSkip` | 3.0 |
| 2.7.0 | `Studio\Gesso\Fuzz\ContractCheckSummary` | `Studio\Gesso\Contract\ContractCheckSummary` | 3.0 |
| 2.7.0 | `Studio\Gesso\Fuzz\OpenApiContractChecks` | `Studio\Gesso\Contract\OpenApiContractChecks` | 3.0 |
| 2.12.0 | `OpenApiRequestValidator::validate()` with a body that is not a `DecodedBody` (a bare array, scalar, or `null`) | `DecodedBody::present($value)` when a body was sent, `DecodedBody::absent()` when none was; `DecodedBody::fromLegacy($value)` converts any value the way 2.x reads it | 3.0 |
| 2.12.0 | `OpenApiResponseValidator::validate()` with a body that is not a `DecodedBody` (a bare array, scalar, or `null`) | `DecodedBody::present($value)` when a body was sent, `DecodedBody::absent()` when none was; `DecodedBody::fromLegacy($value)` converts any value the way 2.x reads it | 3.0 |
| 2.8.0 | `enum_spec_base_path` (PHPUnit parameter) | none — delete it; enum bindings resolve by `components.schemas` name | 3.0 |
| 2.8.0 | `OpenApiSpecLoader::configure(enumBasePath:)` / `getEnumBasePath()` | `configure()` without the argument | 3.0 |
| 2.8.0 | `#[BoundToOpenApiEnum('path/to/file.json')]` (file-path binding) | `#[BoundToOpenApiEnum(component: 'Name')]`, or no attribute when the component is named after the class | 3.0 |
| 2.9.0 | `--specs` (`coverage:merge` flag) | `--spec-name` | 3.0 |
| 2.9.0 | `--strip-prefixes` (`coverage:merge` flag) | `--strip-prefix` | 3.0 |
| 2.9.0 | `--json-output` (`coverage:merge` flag) | `--report=json:<path>` | 3.0 |
| 2.9.0 | `--junit-output` (`coverage:merge` flag) | `--report=junit:<path>` | 3.0 |
| 2.9.0 | `--html-output` (`coverage:merge` flag) | `--report=html:<path>` | 3.0 |
| 2.9.0 | `--console-output` (`coverage:merge` flag) | `--console-report` | 3.0 |
| 2.9.0 | `--min-endpoint-coverage` (`coverage:merge` flag) | `--min-coverage="endpoint=…"` | 3.0 |
| 2.9.0 | `--min-response-coverage` (`coverage:merge` flag) | `--min-coverage="response=…"` | 3.0 |
| 2.9.0 | `--min-sdk-exercise-coverage` (`coverage:merge` flag) | `--min-coverage="sdk_exercise=…"` | 3.0 |
| 2.9.0 | `--min-coverage-strict` (`coverage:merge` flag) | `--min-coverage="strict"` | 3.0 |
| 2.9.0 | `--baseline-file` (`coverage:merge` flag) | `--baseline="violations=…"` | 3.0 |
| 2.9.0 | `--coverage-baseline-file` (`coverage:merge` flag) | `--baseline="coverage=…"` | 3.0 |
| 2.9.0 | `--coverage-baseline-stale` (`coverage:merge` flag) | `--baseline-stale="coverage=…"` | 3.0 |
| 2.9.0 | `--strict-required=<mode>` (`coverage:merge` flag) | `--strict-required="run=…,per_call=…"` | 3.0 |
| 2.9.0 | `--strict-additional-properties=<mode>` (`coverage:merge` flag) | `--strict-additional-properties="run=…,per_call=…"` | 3.0 |
| 2.9.0 | `--output` (`gesso stubs` / `gesso:stubs` flag) | `--output-dir` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::BasePathNotConfigured` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::EnumBasePathNotFound` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::EnumSpecBasePathOrphaned` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::SpecFileNotFound` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::MalformedJson` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::MalformedYaml` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::YamlLibraryMissing` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::NonMappingRoot` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | *static only* `EnumBindingReason::EnumKeyMissing` (enum case) | none — only file-path bindings raise it; component-name bindings report a missing component as `ComponentNotFound` | 3.0 |
| 2.9.0 | `failOpenApi()` (private, via `ValidatesOpenApiSchema`, Symfony and PSR-7 `OpenApiAssertions`) | PHPUnit's `$this->fail()` | 3.0 |
| 2.9.0 | `assertOpenApi()` (private, via `ValidatesOpenApiSchema`, Symfony and PSR-7 `OpenApiAssertions`) | PHPUnit's `$this->assertTrue()` | 3.0 |
| 2.9.0 | `failPsr7()` (private, via PSR-7 `OpenApiAssertions`) | PHPUnit's `$this->fail()` | 3.0 |
| 2.9.0 | `assertPsr7()` (private, via PSR-7 `OpenApiAssertions`) | PHPUnit's `$this->assertTrue()` | 3.0 |
| 2.9.0 | `failExplore()` (private, via `ExploresOpenApiEndpoint`) | PHPUnit's `$this->fail()` | 3.0 |
| 2.9.0 | *static only* `phpunit/phpunit` in Gesso's `require` (Composer constraint) | declare it yourself: `composer require --dev "phpunit/phpunit:^12.0 \|\| ^13.0"`; v3 moves it to `require-dev` and no longer installs a runner for you | 3.0 |
| 2.9.0 | Coverage sidecars with `envelopeVersion` 2–9 (read by `coverage:merge`) | `envelopeVersion: 10`, written by the current workers; re-run the suite | 3.0 |
| 2.9.0 | Coverage sidecars holding a bare v1 coverage state (read by `coverage:merge`) | `envelopeVersion: 10`, written by the current workers; re-run the suite | 3.0 |
| 2.9.0 | `coverage:merge` exit code `1` on an I/O failure (unreadable sidecar, unwritable report or baseline) | exit code `2`; a check for any non-zero exit needs no change | 3.0 |
| 2.9.0 | `spec_base_path` (PHPUnit parameter / Laravel config key) | `spec.base_path` in `gesso.php` | 3.0 |
| 2.9.0 | `default_spec` (PHPUnit parameter / Laravel config key) | `spec.default` in `gesso.php` | 3.0 |
| 2.9.0 | `specs` (PHPUnit parameter / Laravel config key) | `spec.names` in `gesso.php` | 3.0 |
| 2.9.0 | `strip_prefixes` (PHPUnit parameter / Laravel config key) | `spec.strip_prefixes` in `gesso.php` | 3.0 |
| 2.9.0 | `validation_output` (PHPUnit parameter) | `validation.format` in `gesso.php` | 3.0 |
| 2.9.0 | `max_errors` (PHPUnit parameter / Laravel config key) | `validation.max_errors` in `gesso.php` | 3.0 |
| 2.9.0 | `enforce_discriminator` (PHPUnit parameter / Laravel config key) | `validation.enforce_discriminator` in `gesso.php` | 3.0 |
| 2.9.0 | `acknowledged_unvalidatable_schemes` (PHPUnit parameter / Laravel config key) | `validation.acknowledged_unvalidatable_schemes` in `gesso.php` | 3.0 |
| 2.9.0 | `skip_response_codes` (PHPUnit parameter / Laravel config key) | `validation.skip_response_codes` in `gesso.php` | 3.0 |
| 2.9.0 | `skip_request_validation_response_codes` (PHPUnit parameter / Laravel config key) | `validation.skip_request_validation_response_codes` in `gesso.php` | 3.0 |
| 2.9.0 | `sidecar_dir` (PHPUnit parameter) | `coverage.sidecar_dir` in `gesso.php` | 3.0 |
| 2.9.0 | `enum_drift_enabled` (PHPUnit parameter) | `enum_drift.enabled` in `gesso.php` | 3.0 |
| 2.9.0 | `enum_drift_scan_namespaces` (PHPUnit parameter) | `enum_drift.scan_namespaces` in `gesso.php` | 3.0 |
| 2.9.0 | `enum_drift_fail_on_drift` (PHPUnit parameter) | `enum_drift.fail_on_drift` in `gesso.php` | 3.0 |
| 2.9.0 | `default_testsuite_as_full` (PHPUnit parameter) | `phpunit.default_testsuite_as_full` in `gesso.php` | 3.0 |
| 2.9.0 | `auto_assert` (Laravel config key) | `laravel.auto_assert` in `gesso.php` | 3.0 |
| 2.9.0 | `auto_validate_request` (Laravel config key) | `laravel.auto_validate_request` in `gesso.php` | 3.0 |
| 2.9.0 | `auto_inject_dummy_credentials` (Laravel config key) | `laravel.auto_inject_dummy_credentials` in `gesso.php` | 3.0 |
| 2.9.0 | `route_parity` (Laravel config key) | `laravel.route_parity` in `gesso.php` | 3.0 |
| 2.10.0 | Laravel `assertResponseMatchesOpenApiSchema($response, ...)` (protected) | `assertOpenApiResponse($response, ...)` | 3.0 |
| 2.10.0 | Symfony `assertResponseMatchesOpenApiSchema($request, $response, ...)` | `assertOpenApiResponse($response, $request, ...)` | 3.0 |
| 2.10.0 | Symfony `assertRequestMatchesOpenApiSchema()` | `assertOpenApiRequest()` | 3.0 |
| 2.10.0 | Symfony `assertClientMatchesOpenApiSchema()` | `assertOpenApiExchange()` | 3.0 |
| 2.10.0 | PSR-7 `assertPsr7RequestMatchesOpenApiSchema()` | `assertOpenApiRequest()` | 3.0 |
| 2.10.0 | PSR-7 `assertPsr7ResponseMatchesOpenApiSchema($request, $response)` | `assertOpenApiResponse($response, $request)` | 3.0 |
| 2.10.0 | PSR-7 `assertPsr7ResponseForOperationMatchesOpenApiSchema($method, $path, $response)` | `assertOpenApiResponse($response, method: $method, path: $path)` | 3.0 |
| 2.10.0 | PSR-7 `assertPsr7ExchangeMatchesOpenApiSchema()` | `assertOpenApiExchange()` | 3.0 |
| 2.12.0 | Pest `toMatchOpenApiResponseSchema()` | `toMatchOpenApiResponse()` | 3.0 |
| 2.12.0 | Pest `toMatchOpenApiRequestSchema()` | `toMatchOpenApiRequest()` | 3.0 |
| 2.10.0 | *static only* `schemaVersion` in the `--format=json` output of `doctor`, `coverage:gate`, and `stubs` / `gesso:stubs` (JSON output key) | `schema_version`, with the value `2`. 2.x keeps writing `schemaVersion: 1`, so read either key until you upgrade, for example `jq '.schema_version // .schemaVersion'` | 3.0 |

Enum drift bindings: a backed enum now matches the `components.schemas` entry
named after its class (an `Enum` suffix on either side is ignored) in the
configured specs, so most file-path bindings can simply delete the attribute.
Keep `#[BoundToOpenApiEnum(component: 'Name')]` for enums whose component has
another name, then drop `enum_spec_base_path`. See
[enum drift detection](docs/enum-drift.md#binding-by-component-name).

The behaviour-equivalent replacement is
`laravel.auto_inject_dummy_credentials = 'bearer'`, which
[ADR 0005](docs/adr/0005-v3-configuration-and-cli-naming.md) defines. Since 2.7.0 the shared
configuration integration connects this mode to Laravel request validation.
Laravel-only keys live under the `laravel` section of the root `gesso.php`:

```php
// gesso.php (2.7.0+)
return [
    'laravel' => [
        'auto_inject_dummy_credentials' => 'bearer',
    ],
];
```

**2.6.0 does not accept this value** — keep the legacy flag until upgrading to
2.7.0 or later. Then `'bearer'` preserves the same injection scope without using the deprecated
key. Remove the old key after copying its setting into `gesso.php`.

Migrating early to `'auto_inject_dummy_credentials' => true` changes
behaviour: `true` also fills dummy values for every `apiKey` scheme (header /
cookie / query) the operation declares, so an endpoint secured by bearer
*and* apiKey passes the security check instead of failing on the missing key.
A missing-`apiKey` failure cannot be kept visible under `true`: a non-empty
test-set value satisfies the presence check, and an empty one counts as
absent and is injected over, matching the validator's own missing-credential
rule. Keep the flag off (it can be set per test) where that failure is the
behavior under test.

The old CLI flag spellings keep working until 3.0; each writes one
`[Gesso deprecation]` line to stderr, and `coverage:merge` counts its own in
the summary line. Passing an old and a new spelling of the same setting is a
usage error. See [Removed flags](docs/cli.md#removed-flags).

The PHPUnit parameters keep working, and an XML value still wins over
`gesso.php`; move each one to its key in a root `gesso.php` (see
[Shared configuration](docs/configuration.md)) and drop the parameter. The
notice fires at extension bootstrap, before PHPUnit's error handler is active,
so it is printed by PHP itself (subject to `display_errors`) rather than
counted by `failOnDeprecation`; the end-of-run summary line lists it either way.

The Laravel config keys (2.9.0) work the same way: a key set in the published
`config/gesso.php` (or any other source that fills `gesso.*` before the service
provider registers) keeps working and still wins over the root `gesso.php`,
and emits one notice per key. Move each key to its section of the root
`gesso.php` — `spec`, `validation`, or `laravel` — and delete
`config/gesso.php` once it is empty. The check runs when the service provider
registers, so a cached configuration (`php artisan config:cache`), which cannot
tell a published key from a package default, raises no notice; run the suite
uncached to see them. Values set later with `config()->set()` are not reported.

The table mirrors `tests/fixtures/compatibility/v2-deprecations.json`, which a
test keeps in sync with the emitters in `src/`. The `Deprecated in` column names
the release that started warning, not the release that introduced the
replacement.

The named contract checks moved from `Studio\Gesso\Fuzz\` to
`Studio\Gesso\Contract\` ([#503](https://github.com/studio-design/gesso/issues/503)).
Migration is an import rewrite. The old names keep resolving through a lazy
`class_alias()` loader (`src/Contract/Autoload.php`), removed in v3.0. The
notice fires when an old name is what loads the class; an old name first
referenced after Gesso already loaded the class through its new name resolves
silently, so a run without notices does not prove the migration is complete —
search for `Studio\Gesso\Fuzz\ContractCheck` and
`Studio\Gesso\Fuzz\OpenApiContractChecks` instead. An alias is source
compatibility, not a second identity: `get_class()`, reflection, and
`serialize()` report the `Studio\Gesso\Contract\` name, so code comparing
literal FQCN strings must switch now. Generator types (`ExploredCase`,
`ExploredOperation`, `OpenApiSpecExplorer`, …) stay in `Studio\Gesso\Fuzz\`
and are not aliased.

### Renamed environment variables and Artisan commands

The three environment variables and two Artisan commands Gesso owns moved to the
`gesso` brand. **The old spellings keep working through all of v3** and are
removed in v4.0, so this is not an upgrade blocker — but a run that uses one
prints a line like:

```text
[Gesso] WARNING: OPENAPI_BASELINE_GENERATE is deprecated and will be removed in Gesso 4.0.0. Use GESSO_BASELINE_GENERATE.
```

These do **not** raise `E_USER_DEPRECATED`, so `failOnDeprecation` suites are
unaffected. They are absent from the deprecation table above for the same
reason.

| Old | New |
| --- | --- |
| `OPENAPI_VALIDATION_OUTPUT` | `GESSO_VALIDATION_FORMAT` |
| `OPENAPI_CONSOLE_OUTPUT` | `GESSO_CONSOLE_OUTPUT` |
| `OPENAPI_BASELINE_GENERATE` | `GESSO_BASELINE_GENERATE` |
| `openapi:routes` | `gesso:routes` |
| `openapi:stubs` | `gesso:stubs` |

`OPENAPI_VALIDATION_OUTPUT` becomes `GESSO_VALIDATION_FORMAT`, not
`GESSO_VALIDATION_OUTPUT`: its values are formats (`text` | `json` | `agent` | `auto`), and v3
renames the matching extension parameter to `validation.format` — see
[ADR 0005](docs/adr/0005-v3-configuration-and-cli-naming.md). The
`validation_output` and `console_output` **extension parameters** are untouched
by this change.

To migrate CI env blocks and Artisan calls:

```sh
rg -l 'OPENAPI_(VALIDATION_OUTPUT|CONSOLE_OUTPUT|BASELINE_GENERATE)|openapi:(routes|stubs)' \
  | xargs sed -i '' \
    -e 's/OPENAPI_VALIDATION_OUTPUT/GESSO_VALIDATION_FORMAT/g' \
    -e 's/OPENAPI_CONSOLE_OUTPUT/GESSO_CONSOLE_OUTPUT/g' \
    -e 's/OPENAPI_BASELINE_GENERATE/GESSO_BASELINE_GENERATE/g' \
    -e 's/openapi:routes/gesso:routes/g' \
    -e 's/openapi:stubs/gesso:stubs/g'
```

(Drop the `''` after `-i` on GNU sed.) No config file, `phpunit.xml` parameter,
or PHP code change is required.

## Within v2.x

The v2.x line is covered end-to-end by SemVer (see `docs/versioning.md` for the
surface contract). Minor releases are additive by default, but "additive" does
not mean "no behaviour changes" — a fix that closes a silent-pass gap changes
what your suite reports.

Besides the sidecar note below, only v2.4.0 has a section. Earlier v2 minors carry behavioural fixes that
were never written up here: v2.2.0 stopped applying the coverage threshold gate
to partial runs (#453) and v2.3.0 began rejecting `null` response content
(#466), among others. If you are jumping from v2.0.x, v2.1.x, or v2.2.x, read
the `### Bug Fixes` entries for each intermediate release in `CHANGELOG.md`;
this file cannot be relied on to list them.

### Path templates with literals inside a segment (2.8.0, #652)

Path templates that mix literals and placeholders in one segment
(`/report.{format}`, `/v/{major}-{minor}`, `/files/{name}.{ext}`) now match
requests, and their placeholder values reach path-parameter validation.
Before this, they never matched. A value ends at the first occurrence of the
literal that follows it, so `{name}.{ext}` splits `archive.tar.gz` into
`archive` and `tar.gz`.

Two template shapes that used to compile silently are now rejected, both when
validation builds its path matcher and as a `gesso doctor` `structure` error:

- **Adjacent placeholders** (`/v/{a}{b}`): no rule says where one value ends
  and the next begins. Before this, the segment compiled as one placeholder
  literally named `a}{b`, which matched anything and validated nothing. Put a
  literal between them (`/v/{a}-{b}`) or merge them into one placeholder
  (`/v/{ab}`).
- **A placeholder name repeated inside one segment** (`/v/{id}-{id}`): OpenAPI
  requires unique names within a template. Rename one of them
  (`/v/{from}-{to}`).

Because the matcher compiles every `paths` key, one such template makes
validation fail for every request against that spec. Run `gesso doctor` to
find them.

### Form-encoded explored cases (#498)

`ExploredCase` gains an additive `$contentType` (default `application/json`, also a
new optional trailing constructor parameter), `bodyAsString()`, and
`bodyAsFormFields()`. The explorer now synthesizes an
`application/x-www-form-urlencoded` body when that is an operation's only
schema-carrying media type, instead of skipping the operation. Existing
dispatchers keep working for JSON operations, but one that hardcodes
`Content-Type: application/json` and `bodyAsJson()` will mislabel the new form
cases — send `$case->contentType` and `$case->bodyAsString()` instead.

### Laravel validator cache per test case (2.7.0)

The Laravel `ValidatesOpenApiSchema` trait now caches its validators on the
test-case instance instead of in process-wide statics, as the Symfony adapter
already did. PHPUnit builds a fresh test case per test method, so each test
reads its own `gesso.max_errors` / `gesso.skip_*` config and
`self::resetValidatorCache()` (`@internal`) is no longer needed; delete it from
`setUp()` / `tearDown()` (the Pest example did). It stays callable, but now
only forgets which responses were already validated.

One consequence: the validators are built on the first request or assertion
of a test, so change those settings before then (in `setUp()` or at the top of
the test). A change made after that point no longer rebuilds the validators
within the same test method.

### Sidecar envelope version 10

Paratest workers on this release write sidecar `envelopeVersion: 10`, where
each tracker half is an optional key instead of a new version number. A
`gesso coverage:merge` from an older 2.x release rejects it as an unknown
version — as every previous envelope bump did — so upgrade the merge step
together with the workers. The 2.x merge keeps reading envelopes 2–9 and the
bare v1 coverage state, with a `[Gesso deprecation]` notice since 2.9.0;
dropping them is a v3.0 change (see [Deprecations](#deprecations) and
[versioned sidecar compatibility](docs/versioning.md#versioned-sidecar-compatibility)).

### From v2.3.0 → v2.4.0

There are no backward-incompatible changes to the public API. The additions —
new `coverage:gate` / `stubs` CLI commands, new `coverage_baseline_*` extension
parameters and `coverage:merge` flags, the new `Studio\Gesso\UploadedPart`
class, new methods such as `ContractCheckPlan::dispatchIsolatedUsing()` and
`ExploredCase::withCookies()`, and a new optional trailing `$cookies` parameter
on `ExploredCase::__construct()` — leave every existing
signature, flag, exit code, and wire format meaning what it meant in v2.3.0. The
new commands, the coverage baseline, and the `ignored_auth` /
`missing_required_header` contract checks are all opt-in. Four existing
behaviours change:

- **Form request bodies are now validated against their schema** (#486). A
  `multipart/form-data` or `application/x-www-form-urlencoded` request body that
  matched a spec media type declaring a `schema` previously came back `Skipped`
  — and `OpenApiValidationResult::isValid()` reports `Skipped` as valid, so it
  passed silently. It is now checked.
  - **Behaviour change**: contract tests posting form bodies may begin failing.
    Values arrive as strings and are coerced to the declared property types
    exactly as query parameters are, so `age=3` satisfies `type: integer` while
    `age=three` fails at `/age`. Fix the payload or the schema; these failures
    expose drift the skip only hid.
  - Applies to the Laravel trait, the Symfony trait, and the PSR-7 validator.
    Response-side form bodies remain presence-only.
  - There is no opt-out flag. A part whose media type the wire did not preserve
    is still reported as unchecked rather than failed, and a raw
    `multipart/form-data` payload with no parsed parts stays `Skipped` with a
    reason. See
    [`docs/supported-features.md`](docs/supported-features.md#body-validation).
- **An empty Schema Object `{}` is read as "any value"** (#483). It previously
  reached opis as a JSON array and was rejected with
  `InvalidKeywordException: … must be a json schema`, and
  `{items: {}, additionalItems: false}` was silently read as the empty tuple
  form, failing compliant arrays. Specs that could not load, or that failed
  valid payloads for this reason, now work. Nothing that previously passed
  starts failing.
- **Specification extensions on a Responses Object are no longer counted**
  (#495). An `x-`-prefixed key under `responses` was previously declared as a
  coverage tuple nothing could ever cover, and reported by `doctor` as a
  structure error.
  - **Behaviour change**: the coverage denominator drops for specs using them,
    so reported percentages rise and a `min_response_coverage` gate becomes
    easier to satisfy. Regenerate any committed coverage baseline. `doctor`
    stops emitting the false structure error, which can flip its exit code from
    1 to 0.
- **`doctor` accepts OpenAPI 3.1+ documents that omit `paths` or `responses`**
  (#479). Both are required in 3.0 but optional from 3.1 on — a document may
  describe only `webhooks`, and an operation may describe only its request. The
  runtime validators already treated an absent key as "nothing to match"; only
  `doctor` disagreed.
  - **Behaviour change**: a CI job gating on `gesso doctor`'s exit code may go
    from 1 to 0 for such documents. A node that is *present* with the wrong type
    is still an error.

Users of the fuzz `ContractCheckPlan` with a custom dispatcher should also note
that `ExploredCase` now carries a `cookies` map. Forward it to your client's
cookie bag — Laravel and Symfony test clients take cookies as a separate
`SymfonyRequest::create()` argument, so a `Cookie:` request header alone never
reaches `$request->cookie(...)`. A dispatcher that drops them makes a
cookie-credential `ignored_auth` probe pass for the wrong reason. Existing
checks are unaffected.

## From v1.10.x to v2.0.0

Gesso v2 uses `Studio\Gesso\` as its only PHP namespace and is installed from
`studio-design/gesso`. Complete the staged namespace and CLI migration described
in [`docs/migration/v2.md`](docs/migration/v2.md) before replacing the Composer
requirement.

Laravel applications must clear their configuration cache while v1.10 is still
installed, rename `config/openapi-contract-testing.php` to `config/gesso.php`,
and update direct lookups from `openapi-contract-testing.*` to `gesso.*`. Gesso
v2 discovers `Studio\Gesso\Laravel\GessoServiceProvider`, publishes with the
`gesso` tag, and rejects both legacy-only and dual-key configurations instead of
guessing precedence. Rebuild the configuration cache only after the application
boots successfully on v2.

Coverage JSON consumers must accept `schema_version: 2` and the fixed
`tool.name` value `studio-design/gesso`. The remaining coverage fields retain
their v1 meanings. Laravel route parity JSON consumers must also accept
`schema_version: 2`, including the new `external_operations` result and summary
count. Doctor JSON remains at `schemaVersion: 1`; sidecar envelope and
tracker-state versions are unchanged. See the
[v2 migration guide](docs/migration/v2.md#update-coverage-json-consumers).

Update log routing for the optional-Faker warning and Laravel contradictory-
intent deprecation from `[openapi-contract-testing]` to `[Gesso]`. Feature-
oriented prefixes such as `[OpenAPI Coverage]` and `[OpenAPI Schema]` are
unchanged.

If tooling persists arrays returned by the spec loader, reload the original
OpenAPI Description after upgrading. V2 replaces the resolver-owned
`x-studio-openapi-contract-testing-implicit-schema-name` provenance extension
with `x-studio-gesso-implicit-schema-name`; it deliberately does not trust or
dual-read either marker when authored in input.

Direct `OpenApiResponseValidator` construction now requires a
`StrictRequiredTracker` as its first argument. Create one tracker per test run
and reuse it across validators; framework adapters inject their run-level
tracker automatically:

```php
$tracker = new StrictRequiredTracker();
$validator = new OpenApiResponseValidator($tracker, maxErrors: 20);
```

This removes the validator's fallback to the process-global tracker. Named
`maxErrors` and `skipResponseCodes` arguments remain unchanged after the new
required first argument.

`InvalidOpenApiSpecReason::ExternalRef` and
`InvalidOpenApiSpecReason::RemoteRefNotImplemented` have been removed. Neither
case was emitted by production code by the end of v1. Use the specific resolver
reason instead: local-reference failures use `LocalRefNotFound`,
`LocalRefOutsideAllowedRoot`, `LocalRefUnreadable`, or
`LocalRefRequiresSourceFile`; remote-reference failures
use `RemoteRefDisallowed`, `HttpClientNotConfigured`,
`RemoteRefHostDisallowed`, or `RemoteRefFetchFailed`; unsupported `file:` references use
`FileSchemeNotSupported`.

Local external `$ref` targets are now confined to `spec_base_path` after
canonicalization. An absolute path, `../` traversal, or symlink is rejected
when its canonical target resolves outside the configured directory. If entry
documents and shared schemas are siblings, move `spec_base_path` to their narrowest
trusted common parent and include the entry subdirectory in `specs` (for
example, `spec_base_path=openapi` with `specs=bundled/front`). Doctor uses the
same policy; pass `--local-ref-root=openapi` for that layout. Code branching on
resolver reasons should handle the new `LocalRefOutsideAllowedRoot` case.

Entry spec lookup is confined to the same canonical `spec_base_path`. Nested
names such as `bundled/front` remain supported, while names containing a `..`
segment, absolute paths, and symlinks that resolve outside the root are reported
as `SpecFileNotFoundException`. This intentionally uses the same diagnostic for
existing and missing outside targets so lookup cannot reveal their existence.

`#[BoundToOpenApiEnum]` paths are likewise confined to the canonical
`enum_spec_base_path`, or to `spec_base_path` when the enum-specific root is
unset. Nested relative paths remain supported; `..`, absolute paths, and
symlinks resolving outside the selected root now fail with
`EnumBindingReason::SpecFileNotFound`. Move the enum base to the narrowest
trusted common parent instead of traversing out of it.

Parallel coverage merge now applies the same sidecar trust boundary as worker
writes. On POSIX, a `sidecar_dir` that is group/world writable is rejected;
all platforms reject a symbolic-link sidecar directory, and individual
sidecars must be regular non-symlink files that are not group/world writable on
POSIX. If a custom shared directory was previously used, replace it with a
dedicated directory owned by the test user.

HTTP(S) `$ref` resolution now requires an explicit destination allowlist.
Pass `allowedRemoteRefHosts: ['specs.example.com']` together with
`allowRemoteRefs: true`; list every trusted host used by nested references.
The Doctor equivalent is repeatable `--remote-ref-host=<host>`. Unlisted hosts
are rejected before a request is sent. Keep PSR-18 redirect following disabled
and use canonical URLs so a redirect cannot move below this policy boundary.
Remote documents are also limited to 10 MiB each by default. `OpenApiSpecLoader`
configuration can raise the positive `maxRemoteRefBytes` value, and Doctor uses
`--remote-ref-max-bytes=<bytes>`. Configure transport-level timeouts and body
limits too because a PSR-18 implementation may buffer the response before
returning its PSR-7 stream.

Several orchestration types that were unintentionally part of the v1 PHP API
are marked `@internal` in v2. Do not call coverage renderer, sidecar I/O,
threshold evaluator, or extension-configuration exception classes directly;
use the PHPUnit extension or `gesso coverage:merge` options and consume their
documented output formats. The same applies to `SchemaContext`,
`SkipOpenApiResolver`, `Laravel\Commands\OpenApiRoutesCommand`,
`PHPUnit\ConsoleOutput`, `PHPUnit\InvalidStrictRequiredConfigurationException`,
and `Pest\Expectations`. Use the public validators and framework traits, the
`openapi:routes` Artisan command, PHPUnit configuration values, and registered
Pest expectations instead. These classes still exist as implementation details
in v2.0.0, but their PHP signatures are no longer covered by SemVer.

## Within v1.x

The v1.x line is covered end-to-end by SemVer (see "v0.x → v1.0.0"
below for the surface contract). Minor releases are additive by default.
Three behavioural changes exist so far: v1.3.0 (gated on an already-opt-in
flag), v1.8.0 (`discriminator.mapping` enforcement, default-on with an opt-out
flag), and v1.9.0 (native JSON Schema dialect enforcement for OpenAPI 3.1/3.2).

### From v1.8.0 → v1.9.0

- OpenAPI 3.0 continues to use the existing Draft 07 compatibility conversion.
- OpenAPI 3.1/3.2 now preserve and enforce native JSON Schema keywords,
  including `prefixItems`, `const`, `$dynamicRef`, `$dynamicAnchor`,
  `unevaluatedProperties`, `unevaluatedItems`, `dependentSchemas`, and
  `dependentRequired`.
- The root `jsonSchemaDialect` is used as the document default and a Schema
  Object's `$schema` overrides it. Unsupported custom dialects now fail with
  `InvalidOpenApiSpecException` instead of being interpreted silently.
- **Behaviour change:** tests may begin failing where one of the constraints
  above was previously dropped or only warned. Fix the payload or the schema;
  these failures expose contract drift that the older Draft 07 lowering could
  not detect.
- No public method signatures or dependencies change. This ships as a minor
  release because the affected 3.1 features were documented as unsupported;
  the new failures close documented silent-pass gaps.
- See `docs/benchmarks/native-json-schema-2020-12.md` for the measured pipeline
  impact and a reproducible benchmark command.

### From v1.7.0 → v1.8.0

- **`discriminator.mapping` is now enforced** (#262). Previously the
  converter stripped `discriminator` and emitted a one-shot
  `E_USER_WARNING`; the underlying `oneOf` / `anyOf` was validated only as
  a plain union, so a polymorphic body that lied about its type passed as
  long as it matched any branch. The converter now lowers `discriminator` +
  `mapping` into Draft-07 `if`/`then` conditionals so the discriminator
  value steers validation toward a single branch.
  - **Behaviour change**: a body whose discriminator value routes to a
    branch it does not satisfy (e.g. `kty: RSA` carrying EC-only fields, or
    an unknown discriminator value) now **fails** where it previously
    passed. This is the contract bug the warning only narrated.
  - **The `discriminator.mapping` `E_USER_WARNING` is removed.** This also
    fixes Laravel consumers, whose `HandleExceptions` turned that advisory
    warning into a fatal `ErrorException` on the first polymorphic contract
    test. No per-consumer `set_error_handler` boilerplate is needed any
    more.
  - **Opt out**: set `enforce_discriminator: false` (Laravel
    `config/openapi-contract-testing.php`) or
    `<parameter name="enforce_discriminator" value="false"/>` (the PHPUnit
    `OpenApiCoverageExtension`; `0` / `no` also work) to keep the old
    strip-without-enforce behaviour (now also warning-free).
  - **Malformed `discriminator`** blocks (missing/non-string
    `propertyName`, non-array `mapping`, non-string mapping value,
    unresolvable mapping pointer, non-object target) now surface as a loud
    validation failure under enforcement, instead of being silently
    dropped.
  - **Known limitation**: self-referential discriminator chains (a subtype
    that re-contains the same base discriminator via `allOf` + `$ref`) are
    enforced at the first recursion level; the inner re-appearance is
    stripped without re-lowering (the outer branch already enforces it).
    See `docs/supported-features.md` → "Schema features" → `discriminator`.

### From v1.3.0 → v1.4.0

- No source-code changes required.
- **New `AssertsNoEnumDrift` PHPUnit trait** (#186). Wraps
  `EnumDriftAsserter::assertNoDrift()` so drift tests increment PHPUnit's
  assertion counter and stop being flagged risky under PHPUnit 13's
  `beStrictAboutTestsThatDoNotTestAnything=true` default. Drop-in for
  existing drift tests:

  ```php
  use Studio\OpenApiContractTesting\PHPUnit\AssertsNoEnumDrift;

  final class EnumDriftTest extends TestCase
  {
      use AssertsNoEnumDrift;

      #[Test]
      public function no_drift(): void
      {
          $this->assertNoEnumDrift([StatusEnum::class, RoleEnum::class]);
      }
  }
  ```

  The static `EnumDriftAsserter::assertNoDrift()` API is unchanged —
  non-PHPUnit drift CI scripts keep working as-is.
- **Internal move**: `StackTraceFilter` moved from
  `Studio\OpenApiContractTesting\Laravel\Internal\` to
  `Studio\OpenApiContractTesting\Internal\`. The class is `@internal` and
  outside the SemVer surface; the move is mentioned only for the rare
  consumer who imported it directly (which the `@internal` marker said
  not to do).

### From v1.2.0 → v1.3.0

- No source-code changes required.
- **`auto_validate_request: true` now downgrades documented 4xx failures
  to `Skipped`** (#182). When request validation is enabled AND the
  response status matches `skip_request_validation_response_codes`
  (default `['422', '400']`) AND the spec documents that status for the
  operation, the request-validation `Failure` becomes `Skipped`. This
  removes false-fails for dataProvider tests that intentionally send
  invalid input to verify documented 4xx behaviour.

  - Undocumented 4xx responses still fail loudly (real spec gap).
  - Successful responses are never demoted.
  - Tests asserting that the request validator returns `Failure` for
    invalid input + documented 422 will need updating — assert
    `Skipped` (or `isSkipped() === true`) instead.
  - To restore strict pre-v1.3 behaviour, set
    `skip_request_validation_response_codes => []` in your Laravel
    config. The downgrade is gated on `auto_validate_request: true`, so
    suites that never enabled auto-validation are unaffected.
- **New `auto_inject_dummy_credentials` flag** (#180). Superset of the
  existing `auto_inject_dummy_bearer`: also fills dummy values for
  `apiKey` (header / cookie / query) schemes in the validator's view
  when the test did not supply a real credential. Off by default; the
  legacy bearer-only flag still works and is bypassed when the new flag
  is on. No migration required unless you opt in.

### From v1.1.0 → v1.2.0

- No source-code changes required.
- **New `enum_spec_base_path` PHPUnit extension parameter** (#171).
  Optional secondary root used only for `#[BoundToOpenApiEnum]` path
  resolution. Set it when per-enum JSON sources live outside
  `spec_base_path` (e.g. `openapi/_shared/...` while bundles live in
  `openapi/bundled/`). Single-root projects: omit it — behaviour is
  bit-for-bit identical to v1.1.x. See README → "Enum drift detection"
  for the bundled-external layout recipe.
- **Markdown coverage output formatting** (#176). The Markdown renderer
  now emits a blank line between each endpoint heading and its response
  table. Visual-only fix; only relevant if a downstream consumer parses
  the Markdown by line offsets.

### From v1.0.0 → v1.1.0

- No source-code changes required.
- **New enum drift detection surface** (#166). Static set-membership
  comparison between PHP backed enums and their bound OpenAPI `enum:`
  arrays — catches PHP-only cases the runtime never observes AND
  spec-only values the implementation cannot produce. New public symbols
  (all `final`, additive, covered by v1.x SemVer):

  - `Attribute\BoundToOpenApiEnum(string $specPath)` — bind a PHP enum
    to its spec file. Path resolves relative to
    `OpenApiSpecLoader::getBasePath()`.
  - `Schema\EnumDriftAsserter::assertNoDrift(array $enumFqcns, bool $failOnDrift = true)`
    — fatal by default; `failOnDrift: false` demotes to a single
    `E_USER_WARNING` per drifting binding.
  - `Schema\EnumDriftAsserter::detectAll()` — non-throwing inspection
    seam returning `EnumDriftReport[]`.
  - `Schema\EnumDriftReport`, `Exception\EnumDriftException`,
    `Exception\EnumBindingException` + `EnumBindingReason`.

  Adopting is opt-in — without `#[BoundToOpenApiEnum]` on any enum,
  nothing runs.
- **Opt-in auto-discovery via the PHPUnit extension** (#168). Three new
  parameters scan PSR-4 namespaces at bootstrap and run drift checks
  before any test executes:

  ```xml
  <parameter name="enum_drift_enabled" value="true"/>
  <parameter name="enum_drift_scan_namespaces" value="App\Enums,App\Domain\Enums"/>
  <parameter name="enum_drift_fail_on_drift" value="true"/>
  ```

  Defaults: `enum_drift_enabled=false` (master opt-in),
  `enum_drift_fail_on_drift=true` (FATAL + `exit(1)` on drift).
  Misconfiguration (unresolvable namespace, missing Composer
  `ClassLoader`, `EnumBindingException`) always FATALs regardless of
  `enum_drift_fail_on_drift` — setup errors must not hide drift signals.

## v0.x → v1.0.0

v1.0.0 is the API stability commitment. Anything not marked `@internal`
in v1.0.0 is covered by SemVer for the v1.x line.

### What's frozen by SemVer in v1.x

- Public class names and namespaces
- Public method signatures
- Public constants and their values
- Enum cases (additions are SemVer-minor; removals are SemVer-major)
- The `OpenApiValidationResult` shape
- The CLI surface of `bin/openapi-coverage-merge`
- The `OpenApiCoverageExtension` PHPUnit configuration parameters
- The Laravel `ValidatesOpenApiSchema` trait's public methods

### What's NOT frozen (will not break SemVer when changed)

- Anything marked `@internal`. This includes
  `OpenApiSpecLoader::clearCache/evict/reset`,
  `OpenApiCoverageTracker::reset/exportState/importState`,
  `ValidatesOpenApiSchema::resetValidatorCache`, and
  `OpenApiSchemaConverter::resetWarningStateForTesting`.
- The `@internal` PHP methods used to import and export paratest state are not
  frozen as PHP API. The versioned payloads accepted by the released merge CLI
  remain a compatibility surface; see
  [`docs/versioning.md`](docs/versioning.md#versioned-sidecar-compatibility).
- Internal helper classes under `Internal/`, `Validation/Support/` (the
  classes themselves are not user-callable).
- Error messages from validators (we may improve them).
- The set of `format` keywords delegated to opis (we follow opis).

### What's NOT covered by SemVer at all

- OpenAPI features explicitly marked "not supported" or "presence-only"
  in README "Supported features and known limitations"
- Behaviour of bug-fix releases that close a documented silent-pass case
  (a test that passed only because of the silent pass may start failing —
  that's the bug fix doing its job, not a SemVer break)

### Migration notes by source version

There are **no breaking source-code changes** from any v0.16+ release to
v1.0.0. v1.0.0 is a stability promotion of v0.19.0 — every fix from the
v0.16 → v0.19 dogfood cycle is in v1.0.0 unchanged. The behavioural
changes listed below ship as part of those minors and may surface when
upgrading; review the section that matches your starting version and
forward.

If you are on v0.14.0 or older, apply the v0.14.0 → v0.15.0 namespace
migration first (see the table below), then read this section top-to-bottom.

#### Common to all v0.x → v1.0 upgrades — new `E_USER_WARNING`s

The library uses `trigger_error(..., E_USER_WARNING)` as its v1.0 official
silent-pass channel (see README → "Warning channel"). Tests configured
with PHPUnit's `failOnWarning="true"` (the default in this repo's
`phpunit.xml.dist`) will fail on first encounter. The categories that
ship between v0.16.0 and v1.0.0 are:

| Category prefix | Source | Warns on |
|---|---|---|
| `[security]` | `SecurityValidator` | `oauth2`, `openIdConnect`, `mutualTLS`, `http-basic`, `http-digest` schemes (silently passed before) |
| `[OpenAPI Schema]` | `OpenApiSchemaConverter` | `unevaluatedProperties` / `unevaluatedItems` (Draft 07 has no equivalent), `discriminator.mapping` (stripped — mapping does not steer validation), unknown / malformed `format` values |

Each warning is dedup'd per-process and prefixed with the category tag so
you can filter them mechanically. To suppress one category, install a
`set_error_handler` that matches the prefix; do NOT blanket-suppress
`E_USER_WARNING`. To stay green without filtering, set
`failOnWarning="false"` in your project's `phpunit.xml.dist`.

#### From v0.15.0 → v1.0.0

- No source-code changes required.
- All warnings in the table above apply; previously these were silent passes.
- v0.15.0 already required updating `use Studio\OpenApiContractTesting\X`
  imports per the v0.14.0 → v0.15.0 migration table — that is unchanged.

#### From v0.16.0 → v1.0.0

- No source-code changes required.
- **`discriminator.mapping`** now warns on first encounter (#147). Specs
  with non-empty `mapping` previously silently dropped the keyword;
  validation behaviour is unchanged (the underlying `oneOf` / `anyOf` is
  still validated as a union).
- **Unknown / malformed `format` keywords** now warn (#151). A typo like
  `format: emial` previously silently passed every string; the converter
  now emits a one-shot warning per unknown format value.

#### From v0.17.0 → v1.0.0

- No source-code changes required.
- **Multi-JSON-per-status schema selection** behaves differently (#152).
  When a spec declares multiple JSON keys for the same status (e.g.
  `application/json` AND `application/problem+json`) and the response
  carries a JSON-flavoured `Content-Type`, the validator now prefers the
  spec key that exactly matches the actual `Content-Type` before falling
  back to the first JSON key. Pre-v0.17 behaviour was first-JSON-wins —
  problem-details bodies served as `application/problem+json` were judged
  against the success-shape `application/json` schema. Single-JSON specs
  and vendor `+json` suffixes the spec doesn't enumerate are unaffected.

#### From v0.18.0 → v1.0.0

- No source-code changes required.
- **`additionalProperties: false` cascade dedup** strips the pseudo-error
  that named declared properties as not-allowed when any sub-property
  failed (#159). A 1-error failure that previously inflated to 2 errors
  collapses back to 1. If a test was asserting the exact error count or
  the cascade message, update the assertion.

#### From v0.19.0 → v1.0.0

- No source-code changes required.
- **Cascade dedup now walks across array boundaries** (#161). Cascades
  through `{ data: [Item] }`-shaped envelopes — including the shape
  `OpenApiSchemaConverter` lowers OAS 3.1 `prefixItems` to — collapse the
  same way as the root-level dedup did in v0.18.0. Same assertion-update
  caveat as v0.18.0.

## v0.14.0 → v0.15.0

The "v1.0 prep" release. Twenty-two classes moved into focused
sub-namespaces. No compat shim — pre-1.0 breaking changes are the
contract for this release line.

See the v0.15.0 entry in `CHANGELOG.md` for the full migration table.
The mechanical fix is updating `use Studio\OpenApiContractTesting\X`
imports per the table.
