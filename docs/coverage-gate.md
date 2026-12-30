# Spec patch coverage gate

`gesso coverage:gate` fails a pull request when it changes an operation that no
test exercises. It is the OpenAPI counterpart of `diff-cover` / Codecov's patch
status: instead of "the whole spec must be 80% covered", it enforces "whatever
*this* change touched must be covered".

It needs three inputs:

| Input | Where it comes from |
|---|---|
| the base spec | `git show` for a single file, `git worktree` for a split spec (below) |
| the current spec | your working tree |
| a coverage document | [`coverage.report_output.json`](coverage-json-schema.md) from the test run |

```bash
git show origin/main:openapi.json > /tmp/base.json

vendor/bin/gesso coverage:gate \
  --base-spec=/tmp/base.json \
  --spec=openapi.json \
  --coverage=build/coverage.json
```

Both documents are loaded exactly like the runtime loader loads them, so local
`$ref`s resolve **relative to their own entry document's directory**. The
single-file `git show` redirect above only works for a spec that has no local
`$ref`. For a split spec, materialise the whole base tree instead:

```bash
git worktree add /tmp/base origin/main

vendor/bin/gesso coverage:gate \
  --base-spec=/tmp/base/openapi/root.yaml \
  --spec=openapi/root.yaml \
  --coverage=build/coverage.json
```

```text
[Gesso] 2 operations changed against the base spec:

  DELETE /pets/{id}
    204 (no content)        UNCOVERED [GSO401]
  PUT /pets/{id}
    200 application/json    covered

1 changed response is not covered by any test.
```

## What counts as a change

Both documents are resolved through the same loader the validators use, then
each operation is fingerprinted:

- **added** — the `(method, path)` is not in the base spec. Every declared
  response is in scope.
- **changed** — the operation exists in both, but its resolved tree differs.
  When only some responses changed, only those are in scope. When the
  operation's request contract changed, every response of that operation is in
  scope, because a changed request is worth re-exercising end to end. Those
  rows carry `scope: "request"` in the JSON report when the response itself is
  unchanged, and read `(request change)` in the text report and
  `changed (request)` in the Markdown report, so a report-only run can count
  how many uncovered rows a request change alone put in scope. A response that
  changed itself is `scope: "response"` even when the request changed too.
- **removed** — listed for information only. An operation or a response that
  no longer exists cannot be tested, so a removal never fails the gate. A
  change that only deletes a response still reports the operation, rendering
  the deleted row as `removed (not testable)`.

The request contract means the **effective** one, not just the operation
object:

- the parameters after the Path Item / operation merge — an operation-level
  entry replaces the Path Item entry with the same `in` + `name`, so changing
  an *already-overridden* Path Item parameter is not a change;
- the `servers` that actually apply. `servers` overrides rather than merges,
  so exactly one level is ever in force: operation, else Path Item, else root.
  A root `servers` change reaches every operation that inherits it, and never
  reaches one that declares its own;
- the security requirement that actually applies — operation-level if
  declared, otherwise the root default — together with the
  `components.securitySchemes` definitions it names;
- any remaining Path Item fields the operation inherits (`summary`,
  `description`, extensions).

Changing the OpenAPI family (3.0, 3.1, 3.2) puts every operation in
scope. A change to `jsonSchemaDialect` reaches only schema roots that
inherit it. A request schema puts all responses of its operation in scope,
a response header affects its status, and a media schema affects that
representation. A resource's own `$schema` takes precedence. Equivalent
dialect spellings, OpenAPI patch versions and `info.version` alone do not
require new coverage.

Tightening a path-level parameter to `required`, or swapping an API key from a
header to a query parameter, therefore puts every affected operation in scope
even though no operation object changed.

The comparison is **structural, not semantic**. The gate does not classify a
change as breaking or non-breaking — that is the job of a dedicated diff tool
such as [oasdiff](https://github.com/oasdiff/oasdiff) or
[pb33f/openapi-changes](https://github.com/pb33f/openapi-changes). Because the
comparison happens after reference resolution, moving a schema into
`components` and pointing a `$ref` at it is *not* a change. Neither is renaming
a schema in `components`, unless a `discriminator` selects by its name: through
its `mapping`, or because the schema is an entry of the `oneOf` or `anyOf`
beside it. Inside a recursive schema, moving a part that leads back to it into a
component of its own, or the other way round, is reported as a change.

## Which operations are gated

The gate covers the methods a coverage document can actually contain: `GET`,
`POST`, `PUT`, `PATCH`, `DELETE`, `QUERY`, and OpenAPI 3.2
`additionalOperations`. `OPTIONS`, `HEAD`, and `TRACE` are skipped, because
the [coverage tracker](coverage.md) never records them — gating them would
demand coverage no report can ever show.

Webhook and callback operations are gated under their address, the path the
coverage report gives them (`POST #/webhooks/newPet`). A callback is declared
inside its parent operation, so a change to that declaration also puts every
response of the parent operation in scope. A malformed webhook or callback node
is left out of the comparison with a warning on stderr. See
[Webhooks and callbacks](webhooks-and-callbacks.md#coverage).

## What counts as covered

The gate joins each in-scope `(method, path, status, content-type)` tuple
against the coverage document at the same granularity coverage is measured at.
A tuple passes only when its `response_state` is `validated`. A `violated`
response was checked and never passed; it is rendered as `VIOLATED` and fails
the gate. A `skipped`
response is rendered as `SKIPPED` and fails the gate — a skip is a deliberate
hole, and a change is exactly the moment to revisit it. A tuple missing from
the coverage document entirely counts as `UNCOVERED`.

`validated` is the aggregate state the [coverage report](coverage.md#direct-validation)
shows: one observation can mark several rows of an operation, because a `200`
response also matches the `2XX` and `default` declarations. Only the declaration
the validator selected had its schema checked — an explicit status before a
range, a range before `default` ([OAS 3.1.1 §4.8.16](https://spec.openapis.org/oas/v3.1.1.html#responses-object)).
So a changed `default` schema passes the default gate as long as any `200` was
validated. Add `--require-direct-validation` (below) to also demand that the
changed declaration itself was selected.

## Stricter checks

Each `--require-*` flag adds one check and is off by default. A check that fails, or that cannot find its evidence in the coverage document, exits `1` with its own failure code. Exit `2` stays for a document the gate cannot read at all.

### `--require-direct-validation`

A changed or added response that is `validated` only through another
declaration fails with [GSO411](failure-codes.md#gso411):

```text
[Gesso] 1 operation changed against the base spec:

  GET /pets
    default application/json    covered, NOT DIRECT [GSO411]

All changed responses are covered.
1 changed response has no direct validation on record.
```

The evidence is the coverage document's per-row
[`directly_validated`](coverage-json-schema.md#response-row) flag. To pass,
add a test whose response selects the declaration: for `default`, a status no
explicit code or range of the operation declares; for `2XX`, a `2xx` status
without an explicit entry. A response that sends a `Content-Type` the
operation does not declare selects no media type, so it never counts as
direct.

The check leaves alone what cannot have retested a response schema anyway:
rows in scope only because the request changed (`scope: "request"`), and
removed rows. `summary.uncovered` and the `covered` field keep their aggregate
meaning; the extra failures are counted in `summary.not_directly_validated`.

A coverage document from a Gesso version before this check has no
`directly_validated`. Every row the check applies to then fails with GSO411
and the report says to rebuild the document with this version.

The flag is evaluated against the spec the coverage document was collected
against. Add `--require-spec-digest` to also check that this is the `--spec`
given ([below](#reports-collected-against-another-spec)).

### Reports collected against another spec

The gate trusts the coverage document to come from a test run against `--spec`. A report restored from a CI cache, or written before a file the spec `$ref`s changed, can mark a response `validated` that the current schema would reject, and the gate passes it. Checking the entry file alone misses this: the entry can be byte-identical while a referenced file changed.

With [`coverage.spec_digest`](configuration.md) on, the test run records a digest of the spec it validated against in the [coverage JSON](coverage-json-schema.md#spec-digest). `--require-spec-digest` compares it with the digest of `--spec`:

| Report | Result |
|---|---|
| Same digest as `--spec` | Passes on to the usual coverage check. |
| A different digest | Fails with [GSO412](failure-codes.md#gso412). |
| Parallel workers that recorded different digests | Fails with [GSO412](failure-codes.md#gso412). |
| No digest: setting off, an older Gesso, a worker that did not record one, another digest version | Fails with [GSO413](failure-codes.md#gso413). |
| No digest because no test touched the spec | Passes on to the usual coverage check. |

The text and Markdown reports name the failure in one line above the summary; the per-response rows keep their own [GSO401](failure-codes.md#gso401) codes. The JSON report carries it as `report.spec_digest`.

The digest is a hash of exactly what this gate compares: the fingerprint of every operation's effective request contract and of every response tuple, after `$ref` resolution, together with the OpenAPI family and the default schema dialect. Two specs therefore share a digest exactly when the gate would see no change between them. That means:

- a split spec and the same spec inlined into one file have the same digest, and so do two checkouts in different directories (with the same exception inside a recursive schema);
- a change in any referenced file, an inline change, an OpenAPI family change or a `jsonSchemaDialect` change gives a new digest;
- file paths, file contents outside the resolved operations (unused `components`, `info`), and timestamps play no part.

The test run computes the digest once per spec at the end of the run, from the spec as the loader resolved it, never per assertion. It is off by default because it walks the whole resolved spec once: about 34 ms for 2,000 operations ([benchmark](benchmarks/spec-digest.md)). A parallel worker records it in its sidecar, and `gesso coverage:merge` copies the workers' values without reading the spec files again, so a merge step cannot produce evidence the workers did not see.

**CI caches.** Keep the cache key of a reused coverage report tied to every spec file, `$ref` targets included, and gate with `--require-spec-digest`: a report from a different spec then fails with GSO412 instead of approving a response the current spec rejects. Comparing the digest is the safety net, not the cache key: recompute coverage when the gate fails.

## Options

| Flag | Description |
|---|---|
| `--base-spec=<path>` | Spec as it looks on the base branch. Required. |
| `--spec=<path>` | Spec as it looks on this branch. Required. |
| `--coverage=<path>` | Coverage JSON, `schema_version` 3. Required unless `gesso.php` sets `coverage.report_output.json`, which it then defaults to. |
| `--spec-name=<name>` | Key under `specs` in the coverage document. Defaults to the `--spec` filename without its extension. |
| `--format=text\|markdown\|json` | `markdown` renders a table for `$GITHUB_STEP_SUMMARY`; `json` is for tooling (below). Default `text`. |
| `--output-file=<path>` | Write the report there instead of stdout. The parent directory must exist. |
| `--config=<path>` | [`gesso.php`](configuration.md) to default `--coverage` from. Defaults to `./gesso.php` when present. `--spec-name` still follows `--spec`. |
| `--require-direct-validation` | Also fail when a changed response was validated only through another declaration ([GSO411](failure-codes.md#gso411)). See [Stricter checks](#stricter-checks). |
| `--require-spec-digest` | Also fail when the coverage document was collected against a different spec than `--spec`, or does not record which spec it was collected against. See [Stricter checks](#stricter-checks). |

## Machine-readable output

`--format=json` prints one document with the keys `schema_version` (currently `2`), `tool`, `summary` (`operations`, `uncovered`, `not_directly_validated`), `require_direct_validation` and `require_spec_digest` (whether each flag was given), and `operations`. With `--require-spec-digest` it also has `report.spec_digest` with `status` (`match`, `mismatch`, `mixed`, `missing` or `unobserved`), `code` (`GSO412`, `GSO413` or `null`) and `docs_url`. Each operation has `endpoint`, `change`, and `responses[]`, and each response has `status`, `content_type`, `change`, `scope` (`response` or `request`, see [What counts as a change](#what-counts-as-a-change)), `state`, `covered`, the failure `code` and `docs_url` of a failing response (otherwise `null`), and `directly_validated` — the coverage document's flag for the row, or `null` when the document does not record it, has no such row, or the response was removed. Additive changes keep `schema_version` at `2`; removals, renames, and type changes bump it. See the [CLI reference](cli.md#gate-json) for an example, and [`schemas/coverage-gate.v2.schema.json`](schemas/coverage-gate.v2.schema.json) for the JSON Schema.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | Every changed operation is covered, including "nothing changed". |
| `1` | A changed operation has a response no test validated successfully, or a `--require-*` check failed. |
| `2` | Command-line usage is invalid, a spec / coverage file cannot be read, or `--output-file` cannot be written. |

Shared conventions: [CLI reference](cli.md#exit-codes).

## In CI

See [CI integration](ci.md#spec-patch-coverage-gate) for a complete
`on: pull_request` workflow.

## Related

- [Coverage](coverage.md) — how coverage is measured and reported.
- [Coverage baseline](coverage-baseline.md) — ratchet the *existing* uncovered
  set instead of gating on the diff. The two compose: the baseline stops
  regressions from growing, the gate stops new work from arriving uncovered.
- [Coverage JSON schema](coverage-json-schema.md) — the document this command
  reads.
