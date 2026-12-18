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
| a coverage document | [`json_output`](coverage-json-schema.md) from the test run |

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
`components` and pointing a `$ref` at it is *not* a change.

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
A tuple passes only when its `response_state` is `validated`. A `skipped`
response is rendered as `SKIPPED` and fails the gate — a skip is a deliberate
hole, and a change is exactly the moment to revisit it. A tuple missing from
the coverage document entirely counts as `UNCOVERED`.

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

## Machine-readable output

`--format=json` prints one document with the keys `schema_version` (currently `2`), `tool`, `summary` (`operations`, `uncovered`), and `operations`. Each operation has `endpoint`, `change`, and `responses[]`, and each response has `status`, `content_type`, `change`, `scope` (`response` or `request`, see [What counts as a change](#what-counts-as-a-change)), `state`, `covered`, and the failure `code` and `docs_url` of an uncovered response (otherwise `null`). Additive changes keep `schema_version` at `2`; removals, renames, and type changes bump it. See the [CLI reference](cli.md#gate-json) for an example, and [`schemas/coverage-gate.v2.schema.json`](schemas/coverage-gate.v2.schema.json) for the JSON Schema.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | Every changed operation is covered, including "nothing changed". |
| `1` | A changed operation has a response no test validated. |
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
