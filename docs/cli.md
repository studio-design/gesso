# CLI reference

`vendor/bin/gesso` is installed by Composer. This page covers the rules its
subcommands share. Each command's own page has its full option list.

## Commands

| Command | Purpose | Guide |
|---|---|---|
| `gesso doctor` | Check whether Gesso can load and enforce a spec. | [Doctor](doctor.md) |
| `gesso coverage:merge` | Combine parallel-runner sidecars into one coverage report. | [Parallel runners](parallel.md) |
| `gesso coverage:gate` | Fail when a spec change touches an operation that no test covers. | [Coverage gate](coverage-gate.md) |
| `gesso baseline:diff` | Fail when a baseline file gained entries against the base branch. | [Violation baseline](baseline.md#stopping-the-baseline-from-growing), [coverage baseline](coverage-baseline.md#stopping-the-baseline-from-growing) |
| `gesso traffic:check` ([experimental](versioning.md#experimental-surfaces)) | Fail when an exchange the suite recorded and the base spec accepted no longer holds. | [Recorded traffic check](traffic-check.md) |
| `gesso stubs` | Write test stubs for the responses that no test covers. | [Stubs](stubs.md) |
| `gesso suggest` ([experimental](versioning.md#experimental-surfaces)) | Write the spec fixes a test run found evidence for as an OpenAPI Overlay. | [Suggested spec fixes](suggest.md) |
| `gesso config:migrate` | Move a v2 or competitor validator setup to `gesso.php`. | [below](#migrate-a-configuration-configmigrate) |
| `gesso explain` | Explain a failure code such as `GSO212`. | [Failure codes](failure-codes.md) |
| `gesso fuzz:export` ([experimental](versioning.md#experimental-surfaces)) | Export generated request and response cases as JSON for non-PHP clients. | [SDK round trips](sdk-roundtrip.md#non-php-clients-export-the-cases) |
| `gesso phpstan:aliases` ([experimental](versioning.md#experimental-surfaces)) | Write PHPStan type aliases for a spec's schemas. | [PHPStan type aliases](phpstan-aliases.md) |

`gesso --help` lists the commands, and `gesso --version` prints the installed
version. `--help` on a subcommand prints that command's usage, including its exit codes.

## Memory limit

Gesso leaves PHP's `memory_limit` unchanged. With `128M`, `doctor` checked
[GitHub's 14 MiB REST API description](https://github.com/github/rest-api-description/blob/f95a79452bdf3101fda195f9f088f469158c705a/descriptions/api.github.com/api.github.com.json)
(1,307 operations) on PHP 8.4 and 8.5. A larger reference graph or parsing
YAML can need more memory. This command overrides `php.ini` for one run.

```bash
php -d memory_limit=256M vendor/bin/gesso doctor --spec=openapi/root.yaml
```

The [PHPUnit extension](setup.md#2-configure-the-phpunit-extension) shares
its memory budget with the application and test runner.

## Installed version

`gesso --version` and the `tool.version` field of every JSON document report
the same value, taken from Composer's pretty version:

| Installed from | Reported |
|---|---|
| a stable tag (`v3.0.0`) | `3.0.0` |
| a prerelease tag (`v3.0.0-beta.1`) | `3.0.0-beta.1` |
| a branch (`dev-main`, `3.x-dev`) | the branch name as Composer records it, such as `dev-main` |
| no Composer record of the package | `unknown` |

A tag is reported without its leading `v`, so the value matches the
Packagist version. A branch install carries no commit; run
`composer show studio-design/gesso` for the installed commit.

## Output: --format and --output-file

Every subcommand takes `--format` to choose how its primary report is rendered.
It also takes `--output-file` to write that report to a file instead of stdout.

| Subcommand | `--format` values | Default | What `--output-file` holds |
|---|---|---|---|
| `doctor` | `text`, `json` | `text` | the doctor report |
| `coverage:gate` | `text`, `markdown`, `json` | `text` | the gate report |
| `baseline:diff` | `text`, `json` | `text` | the diff report |
| `traffic:check` | `text`, `json` | `text` | the check report |
| `stubs` | `text`, `json` | `text` | the run summary (written, skipped, and not-stubbed files) |
| `suggest` | `json` | `json` | the OpenAPI Overlay |
| `explain` | `text`, `json` | `text` | the explanation, or the list of codes |
| `fuzz:export` | `json` | `json` | the exported cases |
| `phpstan:aliases` | `neon` | `neon` | the alias file |
| `coverage:merge` | `text`, `markdown`, `json`, `junit`, `html` | `text`; `markdown` when `--output-file` is given | the primary report |

These rules apply to all of them. `config:migrate` takes `--format=text|json`
but no `--output-file`: its file output is `gesso.php` itself, written by
`--write`.

- Without `--output-file`, the primary report goes to stdout. Its bytes are
  the same as the file would get.
- Any other `--format` value is a usage error: exit `2`, the message
  `Unsupported --format=<value>.`, then the usage text.
- The parent directory of `--output-file` must already exist. Gesso does not
  create it, and the other report sinks work the same way.
- An `--output-file` that cannot be written exits `2`. On `doctor`,
  `coverage:gate`, `baseline:diff`, `traffic:check`, `stubs`, `suggest` and
  `phpstan:aliases` the message is `[GSO010] Cannot write --output-file: <path>`,
  then the usage text. On `coverage:merge` the failure is reported as
  `[OpenAPI Coverage] FATAL: [GSO010] Failed to write … report to …`, the same as its
  other report files.
- `text` is the command's normal stdout rendering. On `coverage:merge` that
  is the console summary, and `--console-report` controls it.

### Merge output

| `--format` | `--output-file` | stdout | file |
|---|---|---|---|
| absent | absent | console summary | — |
| absent | given | console summary | Markdown |
| `text` | absent | console summary | — |
| `markdown` / `json` / `junit` / `html` | absent | that rendering instead of the console summary | — |
| any | given | console summary | that rendering (`text` writes the console summary) |

`--report=<format>:<path>` (repeatable) and `--github-step-summary` write
further reports alongside the primary one. When the merge
ends early with nothing to report, stdout stays empty under every `--format`
and the stderr line is the whole report. That happens when there are no
sidecars, or when the sidecars hold no observations.

### Gate JSON

```json
{
    "schema_version": 2,
    "tool": { "name": "studio-design/gesso", "version": "3.0.0" },
    "summary": { "operations": 1, "uncovered": 1, "not_directly_validated": 0 },
    "require_direct_validation": false,
    "require_spec_digest": false,
    "operations": [
        {
            "endpoint": "DELETE /pets/{id}",
            "change": "added",
            "responses": [
                { "status": "204", "content_type": "*", "change": "added", "scope": "response", "state": "uncovered", "covered": false, "code": "GSO401", "docs_url": "https://studio-design.github.io/gesso/3.x/failure-codes#gso401", "directly_validated": false }
            ]
        }
    ]
}
```

`change` is `added`, `changed`, or `removed`. `scope` says why the response is
in scope: `response` when the response itself was added, changed, or removed,
and `request` when its own definition is unchanged but the operation's
effective request contract changed (see
[What counts as a change](coverage-gate.md#what-counts-as-a-change)). `state` is `validated`,
`violated`, `skipped`, `uncovered`, or `removed`. A response that is not covered carries
the failure code [`GSO401`](failure-codes.md#gso401) in `code` and its page in
`docs_url`; both are `null` otherwise. Under `--require-direct-validation`, a
covered response that was validated only through another declaration carries
[`GSO411`](failure-codes.md#gso411) instead and is counted in
`summary.not_directly_validated`; `directly_validated` repeats the coverage
document's flag, `null` when it has none (see
[Stricter checks](coverage-gate.md#stricter-checks)). The text report prints the code after
the state, and the Markdown report links it. Both mark a `request` row: the
text report appends `(request change)` and the Markdown report shows
`changed (request)` in the Change column.

`require_spec_digest` says whether `--require-spec-digest` was given. With it,
the document also has `"report": { "spec_digest": { "status": …, "code": …,
"docs_url": … } }`; see
[Reports collected against another spec](coverage-gate.md#reports-collected-against-another-spec).

### baseline:diff JSON

```json
{
    "schema_version": 1,
    "tool": { "name": "studio-design/gesso", "version": "3.0.0" },
    "kind": "violations",
    "summary": { "base": 41, "head": 40, "added": 1, "removed": 2 },
    "allow_growth": false,
    "code": "GSO407",
    "docs_url": "https://studio-design.github.io/gesso/3.x/failure-codes#gso407",
    "added": [
        { "spec": "front", "method": "GET", "path": "/v1/pets", "status_code": "200", "content_type": "application/json", "category": "response.body", "parameter": null, "instance_path": "/data/*/id", "keyword": "type" }
    ],
    "removed": []
}
```

`kind` is `violations` or `coverage`. `added` and `removed` hold entries in the
shape of the baseline file they came from, after normalisation; `removed` is
shortened here. `summary` counts entries after duplicates collapse. `code` and
`docs_url` are set exactly when the command exits `1`, and are `null` otherwise,
including when `allow_growth` is `true`.

### traffic:check JSON

```json
{
    "schema_version": 1,
    "tool": { "name": "studio-design/gesso", "version": "3.0.0" },
    "spec": "pets",
    "summary": {
        "records": 3, "checked": 3, "findings": 1, "failing": 1, "skipped_redacted": 0,
        "not_checked": { "body_not_recorded": 0, "added_in_head": 0 }
    },
    "findings": [
        { "endpoint": "GET /pets/{id}", "kind": "response", "status": "200", "content_type": "application/json", "change": "undeclared_in_head", "fails": true, "exchanges": 1, "pointer": "/name", "messages": [], "code": "GSO418", "docs_url": "https://studio-design.github.io/gesso/3.x/failure-codes#gso418" }
    ]
}
```

`change` is `rejected_by_head`, `rejected_by_base`, or `undeclared_in_head`;
`fails` says whether the finding fails the command. `status` of a request
finding is the status the request was answered with. `pointer` is set on
`undeclared_in_head`, and `messages` holds up to three validation errors from
the spec that rejected the exchange. `code` and `docs_url` are set when `fails`
is `true`, and are `null` otherwise.
`summary.skipped_redacted` counts exchanges with a failure at a redacted value,
which is ignored; `not_checked` counts exchanges not compared. See
[Recorded traffic check](traffic-check.md#what-is-not-checked).

### explain JSON

`gesso explain GSO212 --format=json` prints one entry. Without a code, the
document has a `codes` list of the same entries instead.

```json
{
    "schema_version": 1,
    "tool": { "name": "studio-design/gesso", "version": "3.0.0" },
    "code": "GSO212",
    "title": "Response body value has the wrong type",
    "summary": "A response body value has a JSON type the schema does not allow.",
    "source": "Validator issue category `response.body` with keyword `type`.",
    "causes": ["A value is `null` but the schema is not nullable."],
    "fix": ["Implementation wrong: cast the value."],
    "do_not": "Do not add `#[SkipOpenApi]`, ...",
    "docs_url": "https://studio-design.github.io/gesso/3.x/failure-codes#gso212"
}
```

An unknown code exits `2` and prints the closest known codes on stderr.

### stubs JSON

```json
{
    "schema_version": 2,
    "tool": { "name": "studio-design/gesso", "version": "3.0.0" },
    "dry_run": false,
    "output_dir": "tests/Contract",
    "written": ["tests/Contract/GetPetsTest.php"],
    "skipped": [],
    "not_stubbed": [
        { "reason": "unreachable", "detail": "GET /things  200 application/*" }
    ]
}
```

`written` and `skipped` hold the same paths that the text summary prints.
`not_stubbed[].reason` is `unreachable`, `malformed`, or `unsupported`.

In these documents, `tool` follows the same `unknown` rule as the
[doctor](doctor.md#machine-readable-output) and
[coverage](coverage-json-schema.md) JSON. Each document has its own
`schema_version`: `2` for gate and stubs, `1` for `baseline:diff`, `traffic:check`, explain,
`config:migrate` and `fuzz:export`. Additive changes keep it. Removals, renames and type
changes increase it. For the [experimental](versioning.md#experimental-surfaces)
commands, a 3.x minor release may also change or remove them.

### JSON Schemas

Every versioned JSON document Gesso writes has a [JSON Schema](https://json-schema.org/draft/2020-12)
(draft 2020-12) in `docs/schemas/`, shipped with the Composer package and
served under `https://studio-design.github.io/gesso/3.x/schemas/`, each
schema's `$id`. The file name carries the `schema_version` it describes.

| Document | Schema | Written by |
|---|---|---|
| Coverage report | [`coverage.v3.schema.json`](schemas/coverage.v3.schema.json) | the PHPUnit extension's JSON report, `coverage:merge --report=json:<path>` and `--format=json` |
| Validation result | [`validation.v1.schema.json`](schemas/validation.v1.schema.json) | `JsonValidationResultRenderer` and the `json` failure output |
| Doctor | [`doctor.v2.schema.json`](schemas/doctor.v2.schema.json) | `doctor --format=json` |
| Gate | [`coverage-gate.v2.schema.json`](schemas/coverage-gate.v2.schema.json) | `coverage:gate --format=json` |
| Baseline diff | [`baseline-diff.v1.schema.json`](schemas/baseline-diff.v1.schema.json) | `baseline:diff --format=json` |
| Traffic check (experimental) | [`traffic-check.v1.schema.json`](schemas/traffic-check.v1.schema.json) | `traffic:check --format=json` |
| Stubs | [`stubs.v2.schema.json`](schemas/stubs.v2.schema.json) | `stubs --format=json` |
| Suggested spec fixes (experimental) | [`suggest.v1.schema.json`](schemas/suggest.v1.schema.json) | `suggest`; `schema_version` is in the Overlay's `x-gesso` |
| Explain | [`explain.v1.schema.json`](schemas/explain.v1.schema.json) | `explain [<code>] --format=json` |
| Config migration | [`config-migrate.v1.schema.json`](schemas/config-migrate.v1.schema.json) | `config:migrate --format=json`, `php artisan gesso:config-migrate --format=json` |
| Fuzz export (experimental) | [`fuzz-export.v1.schema.json`](schemas/fuzz-export.v1.schema.json) | `fuzz:export` |
| Laravel route parity | [`laravel-routes.v2.schema.json`](schemas/laravel-routes.v2.schema.json) | `php artisan gesso:routes --format=json` |
| Laravel rule parity (experimental) | [`laravel-rules.v1.schema.json`](schemas/laravel-rules.v1.schema.json) | `php artisan gesso:rules --format=json` |
| Symfony route parity | [`symfony-routes.v2.schema.json`](schemas/symfony-routes.v2.schema.json) | `bin/console gesso:routes --format=json` |

The schemas are open: an object accepts fields it does not declare, so a
document from a later release with an added field still validates. `required`
lists only the fields every release writing that `schema_version` emits; a
field added later is declared but not required. Additive changes update the
schema in place. A new `schema_version` adds a new file, and the old one stays.

## Migrate a configuration: config:migrate

`gesso config:migrate` reads the project in the current directory and prints
the root `gesso.php` equivalent to its v2 or competitor setup. Run it once
before upgrading, then use `--check` in CI until it passes. It reads:

- the Gesso extension `<parameter>` elements in `phpunit.xml`,
  `phpunit.dist.xml`, and `phpunit.xml.dist`;
- a v2 `config/gesso.php`: its flat keys (`default_spec`, `auto_assert`, …)
  and the `gesso.php` key paths 2.11 and later read there, which win over the
  flat ones;
- an existing `gesso.php`, which the proposal merges with. A legacy value wins,
  as it did in v2.9, and each override is reported as a warning;
- `composer.json`, `composer.lock`, `.github/workflows/*.yml`, and `Makefile`,
  for removed CLI flags, v2 environment variables and Artisan command names,
  PHPUnit 11 or Pest 3, and competitor packages;
- the PHP files under `app/`, `src/`, and `tests/`, for string literals naming
  a v2 flat Laravel key (`config('gesso.spec_base_path')`,
  `config()->set('gesso.skip_response_codes', …)`). A key a test sets makes
  Gesso throw once it reads its configuration in that test; a key that is
  never set reads as `null`. Keys built at runtime (`config('gesso.' . $key)`)
  and keys inside comments are not reported.

The old-to-new mapping is the same table the runtime uses to reject a v2
setting, so the command and the error message cannot disagree. Values written
as comma-separated XML strings become PHP lists, and booleans follow the
[one truth table](configuration.md) (`off` is `false`).

| Option | Effect |
|---|---|
| (none) | Print the proposed `gesso.php` on stdout and the report on stderr. Nothing is written. |
| `--write` | Write the proposal to `./gesso.php`. A `gesso.php` that already has content is not replaced. |
| `--force` | Let `--write` replace a non-empty `gesso.php`. |
| `--check` | Print only the report. Exit `1` while anything is left to migrate. |
| `--format=json` | Print one JSON document on stdout instead (see below). |

```bash
vendor/bin/gesso config:migrate                 # review the proposal and the plan
vendor/bin/gesso config:migrate --write         # write gesso.php
vendor/bin/gesso config:migrate --check         # CI: exit 1 until the migration is done
```

The proposal is a plain PHP array in the documented key order, with one
setting per line, so successive runs diff cleanly. Do not redirect stdout onto
an existing `gesso.php` (`> gesso.php`): the shell empties the file before the
command can read it. Use `--write --force` instead.

The command never edits `phpunit.xml`, `config/gesso.php`, scripts, or test
code. The report lists each remaining edit with its file and line: the
`<parameter>` to delete, the flag or environment variable to rename, the flat
`gesso.` key to rename, and the competitor call to replace. The first entry is step 0 when the project is on
PHPUnit 11 or Pest 3, which Gesso 3 does not support:

```bash
composer require --dev "phpunit/phpunit:^12.5" --with-all-dependencies
```

Where Gesso 3.0 changed a default, a v2 project keeps the v2 value as a line in
the proposal, with a warning: `validation.skip_response_codes` stays
`['5\d\d']` unless the project set it.

For a competitor package, the report adds a file-by-file plan for the files
under `tests/` and translates the settings it can map. See
[Migrating from other validators](migration/from-other-validators.md).

| Package | Translated into `gesso.php` |
|---|---|
| `hotmeteor/spectator` | `path_prefix` to `spec.strip_prefixes`, `sources.local.base_path` to `spec.base_path`, a single `Spectator::using()` name to `spec.default`, `error_format` to `validation.format`, and the `SpectatorExtension` `min_coverage` to `coverage.min_coverage.endpoint`; `laravel.auto_assert` and `laravel.auto_validate_request` set to `true`, because they replace `assertValidResponse()` and `assertValidRequest()` |
| `kirschbaum-development/laravel-openapi-validator` | `spec_path` to `spec.base_path` and `spec.default`, unless it is a URL; `api_prefix` to `spec.strip_prefixes`; `laravel.auto_assert` and `laravel.auto_validate_request` set to `true`, because that package validates every request and response; `validation.skip_response_codes` set to `['5\d\d']`, because it skipped 5xx responses |
| `osteel/openapi-httpfoundation-testing`, `league/openapi-psr7-validator` | a single literal `from{Yaml,Json}File()` path to `spec.base_path` and `spec.default` |

Config files are evaluated to read their values. An `env()` call or another
computed value becomes the literal it evaluates to, and the report warns about
it. Re-wrap the value by hand if it must stay environment-driven. `env()` is
not available when PHPUnit reads `gesso.php`, so use
`getenv('X') ?: 'default'`. A Laravel config that needs the application to
evaluate, such as one calling `base_path()`, is reported instead. In that case
run the Artisan variant:

```bash
php artisan gesso:config-migrate [--write] [--force] [--check] [--format=json]
```

It takes the same options and runs with the application booted, so `.env` and
Laravel helpers resolve. The service provider rejects v2 flat keys at boot for
every other command, but skips that check for this one so it can run.

### config:migrate JSON

```json
{
    "schema_version": 1,
    "tool": { "name": "studio-design/gesso", "version": "3.0.0" },
    "clean": false,
    "config": "<?php\n\ndeclare(strict_types=1);\n…",
    "written": false,
    "findings": [
        {
            "category": "phpunit-parameter",
            "file": "phpunit.xml",
            "line": 8,
            "message": "<parameter name=\"spec_base_path\"> was removed in Gesso 3.0.",
            "action": "delete it; the value moves to spec.base_path in gesso.php"
        }
    ],
    "warnings": []
}
```

`config` is the proposed file, or `null` when there is nothing to migrate.
`clean` is `true` when `findings` is empty, which is when `--check` exits `0`.
`findings[].category` is `test-runner`, `phpunit-parameter`, `laravel-config`,
`cli-flag`, `env-var`, `artisan-command`, `competitor-package`,
`competitor-config`, `competitor-usage`, or `invalid-value` (a legacy value
that `gesso.php` would reject). `line` is `null` when the finding is about a
whole file. The same `schema_version` rules apply as for the documents above.

## Defaults from gesso.php: --config

`doctor`, `coverage:merge` and `coverage:gate` take `--config=<path>`: a
[`gesso.php`](configuration.md) to default their options from. Without the
flag they read `./gesso.php` when it exists. An explicit flag wins over the
file. A `--config` that names a missing or invalid file, or `--config=` with no
path, exits `2`; an absent `./gesso.php` changes nothing. The message carries
`GSO010` when the file cannot be read and `GSO901` when a setting in it is wrong.

| Command | Options defaulted from the file | Guide |
|---|---|---|
| `doctor` | `--spec` (from `spec.base_path` + `spec.names` or `spec.default`), `--strip-prefix`, `--acknowledge-unvalidatable-scheme` | [Doctor](doctor.md#read-settings-from-gessophp) |
| `coverage:merge` | the `spec.*`, `coverage.*`, `strict.*.run`, `baseline.*`, `baseline_stale.coverage` and `baseline_stale.violations` options | [Parallel runners](parallel.md) |
| `coverage:gate` | `--coverage` (from `coverage.report_output.json`) | [Coverage gate](coverage-gate.md) |

## Removed flags

Gesso 3.0 removed the v2 spellings below ([ADR 0005](adr/0005-v3-configuration-and-cli-naming.md)).
Gesso 2.9 accepted them with a `[Gesso deprecation]` line on stderr. Gesso 3.0
rejects them as a usage error (exit `2`), and the message names the
replacement, for example
`Unknown argument(s): --specs (removed in Gesso 3.0; use --spec-name)`.

| Command | Removed v2 spelling | v3 spelling |
|---|---|---|
| `coverage:merge` | `--specs=<a,b>` | `--spec-name=<name>`, repeatable or comma-separated |
| `coverage:merge` | `--strip-prefixes=<a,b>` | `--strip-prefix=<prefix>`, repeatable or comma-separated |
| `coverage:merge` | `--json-output=<path>`, `--junit-output=<path>`, `--html-output=<path>` | `--report=json:<path>`, `--report=junit:<path>`, `--report=html:<path>`; repeatable |
| `coverage:merge` | `--console-output=<mode>` | `--console-report=<mode>` |
| `coverage:merge` | `--min-endpoint-coverage`, `--min-response-coverage`, `--min-sdk-exercise-coverage`, `--min-coverage-strict` | `--min-coverage="endpoint=…,response=…,sdk_exercise=…,strict"` |
| `coverage:merge` | `--baseline-file=<path>`, `--coverage-baseline-file=<path>` | `--baseline="violations=…,coverage=…"` |
| `coverage:merge` | `--coverage-baseline-stale=<mode>` | `--baseline-stale="coverage=…"` |
| `coverage:merge` | `--strict-required=<mode>`, `--strict-additional-properties=<mode>` | `--strict-required="run=…"`, `--strict-additional-properties="run=…"` |
| `stubs`, `gesso:stubs` | `--output=<dir>` | `--output-dir=<dir>` |

In the `name=value` flags, members are separated by commas; a comma that is not followed by a member name stays part of the value, so paths may contain one. A blank value is a usage error. Name only the
members you need. `strict` alone means `strict=true`. An unknown member, or a
member without a value, is a usage error. `--strict-*` also accepts
`per_call=off|warn`, which the merge validates but does not use, because the
workers check per-call findings. The PHPUnit extension does not accept this
`name=value` string: configure the workers with `strict.required` /
`strict.additional_properties` (`run`, `per_call`) in
[`gesso.php`](configuration.md). `--baseline-stale` takes `coverage` and
`violations`; `violations` sets the mode for the violation-baseline entries no
worker hit, evaluated against `baseline.violations` in `gesso.php`
([Ratcheting down under parallel runners](baseline.md#ratcheting-down-under-parallel-runners)).

Every command rejects an argument it does not recognise with exit `2`. Before
Gesso 3.0, `coverage:merge` ignored one with a warning.

## Exit codes

Every command uses `0` for success, `1` for a "no" answer, and `2` for a
usage error. What counts as `1` differs by command:

| Command | `0` | `1` | `2` |
|---|---|---|---|
| `doctor` | Every spec is compatible. Warnings may be present. | A spec cannot be loaded or enforced. | Invalid usage, or an unwritable `--output-file`. |
| `coverage:merge` | The merge completed. Warnings may be on stderr. | A gate failed (threshold, strict mode, baseline, or expected shard count), or a worker wrote a failure marker. | Invalid usage, or an I/O failure (see below). |
| `coverage:gate` | Every changed operation is covered. | A changed operation has a response that no test validated, or a --require-* check failed. | Invalid usage, an unreadable spec or coverage file, or an unwritable `--output-file`. |
| `baseline:diff` | The head baseline has no entry the base lacks, or `--allow-growth` was given. | The head baseline gained entries; each is listed. | Invalid usage, a baseline file that cannot be read or is not a valid baseline, two files of different kinds, or an unwritable `--output-file`. |
| `traffic:check` | No finding fails. | A recorded exchange the base spec accepted is rejected by this spec, a recorded response carries a property this spec no longer declares, or a recorded response the base spec rejects is accepted. | Invalid usage, an unreadable spec, a missing or empty traffic directory, no exchange recorded for the spec, an unreadable or other-version line, or an unwritable `--output-file`. |
| `stubs` | Stubs were written, or there was nothing left to stub. | Reserved; not returned. | Invalid usage, an unreadable input, or an output file that cannot be written. |
| `suggest` | The Overlay was written, or there was nothing to suggest. | Reserved; not returned. | Invalid usage, a spec or coverage file that cannot be read, a coverage file without the test index or the strict findings, or an unwritable `--output-file`. |
| `config:migrate` | Done. With `--check`, nothing is left to migrate. | With `--check`: a legacy setting, flag, test runner, or competitor package remains. | Invalid usage, a non-empty `gesso.php` without `--force`, a proposal that does not validate, or a `gesso.php` that cannot be written. |
| `explain` | The code was explained, or every code was listed. | Reserved; not returned. | An unknown code, invalid usage, or an unwritable `--output-file`. |
| `fuzz:export` | The cases were written. Skips are listed in the document. | Case generation failed, or the spec yields no case. stderr names the operation and the failed constraint. | Invalid usage, an unreadable spec, an `--operation-id` matching no exported operation, or an unwritable `--output-file` or temporary directory. |
| `phpstan:aliases` | The aliases were written, or `--check` found the file up to date. Schemas not generated are listed in the file. | With `--check`: the file is missing or out of date. | Invalid usage, a spec that cannot be read or loaded, or an `--output-file` that cannot be written or, with `--check`, read. |

An I/O failure of `coverage:merge` is a sidecar that cannot be read, a report
or baseline file that cannot be written, a coverage baseline that cannot be
loaded, or a sidecar directory that cannot be listed or inspected for cleanup.
It exits `2`, as in the other commands, even when the failed step also feeds a
gate. Gesso 2.x exited `1` for these. A failed gate, a worker failure marker,
and a shard-count mismatch exit `1`.
