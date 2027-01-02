# ADR 0005: v3 configuration and CLI naming

- Status: Accepted
- Date: 2026-08-06
- Issue: [#520](https://github.com/studio-design/gesso/issues/520)
- Related: [#501](https://github.com/studio-design/gesso/issues/501),
  [#502](https://github.com/studio-design/gesso/issues/502),
  [#504](https://github.com/studio-design/gesso/issues/504),
  [#507](https://github.com/studio-design/gesso/issues/507),
  [#508](https://github.com/studio-design/gesso/issues/508)
- Supersedes: none

## Context

[ADR 0004](0004-v3-consistency-policy-and-protected-core.md) fixed what may not
regress during v3 and what a reduction PR must prove. It deliberately decided no
name.

Four v3 issues then proposed concrete names. Each is coherent read alone, and
each was written without the others in view, so they disagree. Implementing them
in any order yields a v3 carrying the duplication v3 exists to remove — the
failure would land as shipped names, and renaming them again costs another major.

The disagreements, verbatim from the issue bodies:

**A. What holds a configuration value.** #501 makes a nested PHP array the source
of truth:

> `'coverage' => ['console_output' => 'default', 'output_file' => null, …, 'min_endpoint_coverage' => null, …]`

Issue #502 collapses the same settings into a string grammar:

> `min_coverage="endpoint=90,response=80,sdk-exercise=50,strict"`

Both landing leaves one setting reachable under two spellings.

**B. Report sinks on `coverage:merge`.** #502 keeps one list-valued flag:

> the CLI keeps `--min-coverage`, `--baseline`, `--baseline-stale`,
> `--report-output`, `--console-report`

Issue #507 splits format from destination:

> Format is `--format`. Destination is `--output-file`. Never the same flag.

`--report-output="markdown=a.md,json=b.json"` and `--format` + `--output-file`
answer the same question two ways.

**C. `console_output`.** #502 renames it:

> `console_output` → renamed `console_report` (it filters rows, it does not write
> a file); values unchanged

Issue #507 leaves the flag alone:

> `--console-output` stays; it is a verbosity mode.

Renaming the parameter but not the flag re-opens the parameter/flag split #501
closes.

**D. `enum_base_path`.** #501's `gesso.php` sketch carries
`'enum_base_path' => null` under `spec`. #508 deletes that setting outright —
`enum_spec_base_path`, `--enum-spec-base-path`, `OpenApiSpecLoader::configure()`'s
`$enumBasePath`, and `getEnumBasePath()`.

**E. Environment variables.** #501 states "the 3 environment variables are
unchanged" while defining the precedence chain. #504 renames all three to
`GESSO_*`.

## Decision

Four rules. Each resolution below is a consequence of one of them, not a
case-by-case preference.

1. **One setting has one name and one shape.** The shape is what PHP array syntax
   expresses. An input that can only carry a string — a `phpunit.xml` attribute, a
   CLI flag — carries an *encoding* of that shape, never a second name for it.
2. **A name describes the value, not the surface it arrives on.** `output` means a
   file is written. `format` selects a rendering. `report` names what is rendered.
   A key keeps its name across `gesso.php`, `phpunit.xml`, and the CLI.
3. **No key ships that another v3 change removes.** A setting on its way out is
   never introduced into a new schema, whatever the merge order.
4. **One issue owns each name.** Where two issues touch the same spelling, the one
   whose subject *is* that spelling decides it; the other names the role.

### A — the array is the value, the string is an encoding

`gesso.php` holds arrays. `phpunit.xml` and the CLI keep #502's collapsed
grammar, parsed by the single shared parser #502 already requires, producing the
same array.

```php
// gesso.php
'min_coverage' => ['endpoint' => 90, 'response' => 80, 'sdk_exercise' => 50, 'strict' => true],
```

```xml
<parameter name="min_coverage" value="endpoint=90,response=80,sdk_exercise=50,strict"/>
```

One grammar, not two: `name=value` pairs separated by commas, a bare token for a
flag-like sub-key, and sub-key names identical to the array keys. #502's draft
used `run:fail,per-call:warn` for the strict keys and `endpoint=90` for
thresholds; the colon form and the kebab-cased sub-key are dropped, so
`strict_required="run=fail,per_call=warn"` reads as the same grammar and
transcribes to `['run' => 'fail', 'per_call' => 'warn']` without a table.

Rule 1 also settles a question neither issue raised: `default_testsuite_as_full`
is genuinely PHPUnit-runner-specific — it interprets `<phpunit defaultTestSuite>`
(`src/PHPUnit/OpenApiCoverageExtension.php:699-708`). It gets a `phpunit` section,
mirroring #501's `laravel` section, so "the extension takes exactly one parameter,
`config`" stays true.

### B — `--format` and `--output-file`, never one flag

Issue #507 wins. `--report-output` is not added. The `report_output` config key
survives as the array form; on the CLI its entries are the repeatable
`--report=<format>:<path>`.

```sh
gesso coverage:merge --format=markdown --output-file=build/cov.md \
  --report=json:build/cov.json --report=junit:build/cov.xml
```

`--format` has no `gesso.php` counterpart, and that is not an inconsistency: it
selects what goes to **stdout** for one invocation, and a config file has no
stdout to configure. `report_output` maps to `--output-file` and `--report=`
only.

### C — `console_report` on both sides

Parameter and flag are both renamed: `console_report`, `--console-report`. Rule 2
decides it; #502 read the code correctly and #507's "it is a verbosity mode" is
the argument *for* the rename, not against it.

The same rule reaches one name neither issue listed. `validation_output` is a
format — its accepted values are `text|json` (`src/ValidationOutputFormat.php:17-18`)
and its own warning text already calls it one
(`src/PHPUnit/OpenApiCoverageExtension.php:362`, "Invalid validation_output
parameter … Falling back to the configured format"). It becomes
`validation.format`, and by rule 4 #504 owns the matching environment variable:
`GESSO_VALIDATION_FORMAT`, not `GESSO_VALIDATION_OUTPUT`. This adds one rename
to the three #504 already carries.

### D — `enum_base_path` is never introduced

Issue #501 drops it from the `gesso.php` schema. #508 then has nothing to remove
from a key set that never shipped, and the two issues can merge in either order.

### E — #504 owns the environment-variable spellings

The precedence chain #501 defines — explicit CLI flag → environment variable →
`gesso.php` → default — names the role. #504 names the variables. #501's "the 3
environment variables are unchanged" is scoped to *by #501*.

## The v3 `gesso.php` key set

29 extension parameters and 13 Laravel config keys — 42 declarations across two
files, 38 distinct settings once the four duplicated pairs are counted once —
become 26 keys in one file.

Both tables below are read by `V3RenameRegistryTest`, which compares the right
of each `→` byte-for-byte against `tests/fixtures/compatibility/v3-renames.json`.
Where one row replaces several spellings at once, write one `→` per old
spelling: without it the row says which key they all land on but not which of
them lands where, and the fixture can name the wrong member of the right key
with nothing to contradict it.

| v3 key | Replaces |
| --- | --- |
| `spec.base_path` | `spec_base_path` (extension + Laravel) |
| `spec.default` | Laravel `default_spec` |
| `spec.names` | `specs` (extension + Laravel) |
| `spec.strip_prefixes` | `strip_prefixes` (extension + Laravel) |
| `validation.format` | `validation_output` |
| `validation.max_errors` | Laravel `max_errors` |
| `validation.enforce_discriminator` | `enforce_discriminator` (extension + Laravel) |
| `validation.acknowledged_unvalidatable_schemes` | `acknowledged_unvalidatable_schemes` (same name, both surfaces) |
| `validation.skip_response_codes` | Laravel `skip_response_codes` |
| `validation.skip_request_validation_response_codes` | Laravel `skip_request_validation_response_codes` |
| `strict.required` = `['run' => …, 'per_call' => …]` | `strict_required` → `strict.required['run']`, `strict_required_per_call` → `strict.required['per_call']` |
| `strict.additional_properties` = `['run' => …, 'per_call' => …]` | `strict_additional_properties` → `strict.additional_properties['run']`, `strict_additional_properties_per_call` → `strict.additional_properties['per_call']` |
| `coverage.min_coverage` = `['endpoint' => …, 'response' => …, 'sdk_exercise' => …, 'strict' => …]` | `min_endpoint_coverage` → `coverage.min_coverage['endpoint']`, `min_response_coverage` → `coverage.min_coverage['response']`, `min_sdk_exercise_coverage` → `coverage.min_coverage['sdk_exercise']`, `min_coverage_strict` → `coverage.min_coverage['strict']` |
| `coverage.report_output` = `['markdown' => …, 'json' => …, 'junit' => …, 'html' => …]` | `output_file` → `coverage.report_output['markdown']`, `json_output` → `coverage.report_output['json']`, `junit_output` → `coverage.report_output['junit']`, `html_output` → `coverage.report_output['html']` |
| `coverage.console_report` | `console_output` (#502) |
| `coverage.sidecar_dir` | `sidecar_dir` |
| `baseline` = `['violations' => …, 'coverage' => …]` | `baseline_file` → `baseline['violations']`, `coverage_baseline_file` → `baseline['coverage']` |
| `baseline_stale` = `['violations' => …, 'coverage' => …]` | `baseline_stale` → `baseline_stale['violations']`, `coverage_baseline_stale` → `baseline_stale['coverage']` |
| `enum_drift.enabled` | `enum_drift_enabled` |
| `enum_drift.scan_namespaces` | `enum_drift_scan_namespaces` |
| `enum_drift.fail_on_drift` | `enum_drift_fail_on_drift` |
| `phpunit.default_testsuite_as_full` | `default_testsuite_as_full` |
| `laravel.auto_assert` | Laravel `auto_assert` |
| `laravel.auto_validate_request` | Laravel `auto_validate_request` |
| `laravel.auto_inject_dummy_credentials` | Laravel `auto_inject_dummy_credentials` → `laravel.auto_inject_dummy_credentials`, `auto_inject_dummy_bearer` → `laravel.auto_inject_dummy_credentials = 'bearer'` (the legacy key's behaviour becomes the value `bearer`) |
| `laravel.route_parity` | Laravel `route_parity` |
| — removed — | `enum_spec_base_path` (#508) |

Amendment, 2026-10-13: #485 adds the leaf
`laravel.route_parity.excluded_route_names` under the existing
`laravel.route_parity` section and bridges `spec.names` to the Laravel command
surface as `specs`; both are deleted by their existing rows. The Laravel v2 key
count above becomes 14 (43 declarations, five duplicated pairs), so the 38
distinct settings and 26 v3 keys are unchanged.

Amendment, 2026-11-01: `validation.redact_names` is a new leaf with no v2
spelling. It sets the field names whose values failure output redacts, which
v2 hard-coded.

Amendment, 2026-11-12: `fuzz.cache_memory_mb` (#734) is a new leaf with no v2
spelling, in a new `fuzz` section. It bounds the memory the explorers keep
parsed schemas in. It is not a `validation` leaf: those set what request and
response validation reports, and this one changes no result, only what a run
of the explorers costs. The unit is in the name because a bare integer of
memory says nothing about its scale, and megabytes are the scale the value is
chosen at.

Amendment, 2026-12-02: `baseline.enum_bindings` and
`baseline_stale.enum_bindings` (#661) are new leaves with no v2 spelling. They
join the existing `baseline` / `baseline_stale` keys, grouped by attribute like
the other two baselines, rather than an `enum_drift` leaf: the file records
which component each enum binds to, not accepted drift, and the stale mode
means what it means for the other baselines.

Amendment, 2026-12-02: `laravel.require_skip_reason` (#741) is a new leaf
with no v2 spelling: `off`, `warn` (the default), or `fail` for a
`#[SkipOpenApi]` without a `reason:`. It sits under `laravel` because only the
Laravel trait reads the attribute; under `validation` or `strict` a Symfony
user could set `fail` and get nothing. It is not a `strict.*` leaf, whose
leaves are run-level gates with `run` / `per_call` halves.

Amendment, 2026-12-07: `coverage.schema_branches` (#742) is a new boolean
leaf with no v2 spelling, default `false`. It adds a block to the coverage
reports naming the schema locations the validated responses only ever showed
one way. It sits under `coverage` rather than `strict` because it reports and
never gates.

Amendment, 2026-12-17: `coverage.min_coverage.constrained_response` (#856) is
a new percent member with no v2 spelling, default unset. It is the share of
validated response rows that are not unconstrained, so `100` fails on any
unconstrained row. It joins `coverage.min_coverage` because it is a threshold
gate with the same strict / warn-only behaviour, and `coverage:merge` takes it
as the `constrained_response` member of the existing `--min-coverage` flag, so
the flag count is unchanged. Under rule 2 the name describes the value, the
share of constrained responses, rather than the unconstrained rows it rejects.

Amendment, 2026-12-17: `validation.schema_cache_kb` (#1037) is a new leaf with
no v2 spelling: a non-negative integer, default `512`. It bounds the parsed
schemas request and response validation keeps for the process. It sits under
`validation` because validation is what reads it, the reasoning that puts
`require_skip_reason` under `laravel`. This narrows the 2026-11-12 amendment:
`fuzz.cache_memory_mb` is a `fuzz` leaf because only the explorers read it,
not because a `validation` leaf must change what validation reports. A cache
bound belongs to the section of the feature whose cost it bounds; there is no
`cache` section. The name carries no `memory`: the budget counts kibibytes of
serialized schema, of which a parsed schema retains up to 28 times, whereas
the explorers' budget counts measured memory. Kibibytes, because the default
is below one megabyte.

Amendment, 2026-12-17: `coverage.spec_digest` (#1014) is a new boolean leaf
with no v2 spelling, default `false`. It records in the coverage JSON which
spec the run validated against. It sits under `coverage` because it only
writes evidence; `coverage:gate --require-spec-digest` is what fails on it.
The opt-in checks of `coverage:gate` are `--require-<evidence>` booleans and
have no `gesso.php` key.

Amendment, 2026-12-17: `symfony.route_parity.external_operation_ids`,
`.external_openapi_paths` and `.excluded_route_names` (#781) are new leaves
with no v2 spelling, in a new `symfony` section. They mean for the Symfony
`gesso:routes` command what the `laravel.route_parity` leaves mean for the
Artisan one. They are not shared `route_parity` leaves: a project with both
adapters would then exclude Laravel route names from its Symfony routes.

Amendment, 2026-12-17: `laravel.rule_rejections` (#743) is a new leaf with no
v2 spelling: `off` (the default), `warn`, or `fail` for a spec-valid request a
Laravel validation rule with a schema equivalent rejected. It sits under
`laravel` for the reason `laravel.require_skip_reason` does: only the Laravel
trait sees the handled `ValidationException`, so under `validation` or
`strict` a Symfony user could set `fail` and get nothing.

Amendment, 2026-12-17: `coverage.traffic_dir` (#779) is a new path leaf with
no v2 spelling, default `null`. Setting it records the validated exchanges for
replay against another spec. It follows `coverage.sidecar_dir`: a directory
rather than a boolean plus a path, because the directory is the only thing to
choose, and under `coverage` because, like the sidecars, it is a by-product of
the run that a later command reads. It has no environment variable.

Amendment, 2026-12-17: `coverage.test_index` (#1015) is a new boolean leaf
with no v2 spelling, default `false`. It adds a block to the JSON coverage
report naming the test methods that validated each declared response. It sits
under `coverage` for the same reason as `coverage.schema_branches`: it reports
and never gates. `coverage:merge` takes no flag for it; a sidecar carries the
half only when its worker recorded.

Amendment, 2026-12-21: `baseline.rules` and `baseline_stale.rules` (#737) are
new leaves with no v2 spelling, next to the other baselines rather than under
`laravel`, because the file and its stale mode work the same way. Only the
Laravel `gesso:rules` command reads them; the PHPUnit extension does not.

Amendment, 2026-12-31: `symfony.auto_inject_dummy_credentials` (#1206) is a new
leaf with no v2 spelling. It takes the values of its `laravel` namesake, whose
name it keeps, and defaults to `true` like it. It covers the automatic validation
only: the explicit Symfony assertions never filled in credentials.

Amendment, 2027-01-01: `spec.cache` and `spec.cache_dir` (#1215) are new
leaves with no v2 spelling, default `true` and `null`. The decoded form of a
large YAML spec is kept on disk between processes, in the system's temporary
directory unless `spec.cache_dir` names another. They sit under `spec` by the
2026-12-17 rule that a cache belongs to the section whose cost it bounds. They
are two leaves, unlike `coverage.traffic_dir`, because the cache is on without a
directory: one leaf would have to be a path or `false`, a type no other key has.
There is no environment variable; `TMPDIR` already moves the default.

`baseline` and `baseline_stale` are top-level keys rather than a `baseline`
section with four leaves: under rule 1 the array must transcribe #502's two string
keys, and grouping by baseline instead of by attribute would make the array and
the string disagree about their own shape.

## The v3 CLI

`coverage:merge` goes from 22 flags to 17. No output format is removed and no
combination becomes unexpressible.

| v3 flag | Replaces |
| --- | --- |
| `--format=<name>` | (new on merge; hard-wired per sink today) |
| `--output-file=<path>` | `--output-file` (Markdown-only today) |
| `--report=<format>:<path>`, repeatable | `--json-output` → `--report=json:<path>`, `--junit-output` → `--report=junit:<path>`, `--html-output` → `--report=html:<path>` |
| `--console-report=<mode>` | `--console-output` |
| `--min-coverage="endpoint=…,response=…,sdk_exercise=…,strict"` | `--min-endpoint-coverage` → `--min-coverage="endpoint=…"`, `--min-response-coverage` → `--min-coverage="response=…"`, `--min-sdk-exercise-coverage` → `--min-coverage="sdk_exercise=…"`, `--min-coverage-strict` → `--min-coverage="strict"` |
| `--baseline="violations=…,coverage=…"` | `--baseline-file` → `--baseline="violations=…"`, `--coverage-baseline-file` → `--baseline="coverage=…"` |
| `--baseline-stale="violations=…,coverage=…"` | `--coverage-baseline-stale` → `--baseline-stale="coverage=…"` (the violations side has no flag today) |
| `--strict-required="run=…,per_call=…"` | `--strict-required` → `--strict-required="run=…,per_call=…"` |
| `--strict-additional-properties="run=…,per_call=…"` | `--strict-additional-properties` → `--strict-additional-properties="run=…,per_call=…"` |
| `--spec-name=<name>`, repeatable | `--specs=<a,b>` |
| `--strip-prefix=<p>`, repeatable | `--strip-prefixes=<a,b>` |
| `--config=<path>` | (new, #501) |
| `--spec-base-path`, `--sidecar-dir`, `--no-cleanup`, `--github-step-summary`, `--help` | unchanged |

`--format` and `--output-file` are accepted by all four subcommands per #507;
`stubs --output` becomes `--output-dir` because it names a directory. The shared
exit-code contract (`0` success, `1` the answer is "no", `2` usage or I/O)
belongs to #507 and is unchanged by this ADR.

Amendment, 2026-10-26: the `stubs` rename gets a row of its own, so the
rename registry can hold it to a deprecation like the merge flags above. It
covers `gesso stubs` and the `gesso:stubs` Artisan command alike; the merge
flag count above is unchanged.

| v3 flag | Replaces |
| --- | --- |
| `--output-dir=<dir>` | `--output` |

## What each issue changes

- **#501** — key set above replaces the sketch: no `spec.enum_base_path`,
  `validation.format` not `validation.output`, a `phpunit` section, and the
  collapsed keys from #502 rather than one key per threshold and baseline.
- **#502** — the collapse survives; its target is the array, and the string
  grammar is normalised to `name=value` with snake_case sub-keys. `--report-output`
  is withdrawn in favour of #507's `--format` / `--output-file` / `--report`.
- **#504** — gains `GESSO_VALIDATION_FORMAT`, and owns all environment-variable
  spellings named anywhere in the v3 set.
- **#507** — `--console-output` is renamed to `--console-report`, not kept; it
  gains the collapsed merge flags from #502.
- **#508** — unchanged in substance; it no longer needs to remove a `gesso.php`
  key, only the extension parameter, the CLI flag, and the loader surface.

## What this ADR does not decide

Deprecation mechanics — which spelling warns, in which release, with what text —
belong to #499, which stages every v3 rename behind a v2 deprecation channel. This
ADR fixes the target names so #499 has something fixed to deprecate toward.

It also decides no PHP symbol name. The `Studio\Gesso\Contract\` move in #503
and the envelope constants in #505 are namespace and wire-format decisions with
no configuration key in common with the four issues above.

## Consequences

The four issues can now be implemented in any order without a rename landing
twice. Their bodies are edited in the same change that adds this ADR, so an
implementer reading one issue is not reading a superseded name.

Two settings gain a rename they did not have before: `validation_output` →
`validation.format` (with `GESSO_VALIDATION_FORMAT`) and the `--console-output`
flag. Both follow from rule 2, and both are cheaper now than after v3.0 ships
them, since each would otherwise need its own major.

The cost is a fifth document to keep current. It is bounded: this ADR names v3
targets only, and once #501, #502, #507 and #508 have merged, the names live in
`docs/setup.md` and `docs/cli.md` and this record is history rather than
specification.

## Amendments

### 2026-10-13 — `--enum-spec-base-path` never shipped

The CLI table listed `--enum-spec-base-path` as a flag #508 removes. `gesso coverage:merge`
never accepted it: the merge step does not evaluate enum drift, and the only trace of the
name in `src/` is a comment recording that omission (`140e473`). A removal row for a flag
that does not exist can never stage its deprecation, so the ratchet in `v3-renames.json`
could never reach zero. The row is deleted; #508's CLI surface is empty. Section D and
"What each issue changes" above read accordingly.

### 2026-12-17 — opt-in `coverage:gate` checks

`coverage:gate`'s opt-in checks are boolean `--require-<evidence>` flags and have no `gesso.php` key. The first is `--require-direct-validation` (#1013).
