# Doctor command

`gesso doctor` answers one focused question before the test suite starts: can this package load and enforce the selected OpenAPI contract as configured?

It is not a replacement for a semantic or style linter such as Spectral or Redocly.

## Scope

`gesso doctor` is a preflight for a local OpenAPI file. It confirms Gesso can load and enforce the document — version and dialect, references, warned-about keywords, structurally valid operations — and exits non-zero when it can't. It also warns about examples that drifted from their schema, and about enum components no operation references. It does not fetch a deployed spec URL, and it does not compare the checked-in spec against what a running service returns. `--allow-remote-refs` only covers `$ref` targets from the local entry document.

## Basic usage

```bash
vendor/bin/gesso doctor \
  --spec=openapi/front.yaml \
  --strip-prefix=/api
```

The command checks file readability and parser availability, the declared OpenAPI version and JSON Schema dialect, internal and external references, schema keywords that the validator warns about, and structurally valid operations, request bodies, and response definitions. It also reports recognized features that are intentionally not enforced.

Every `$ref` that cannot be resolved is reported, not only the first. The checks
of structure, schemas and examples need the whole document, so they run once
every reference resolves.

Request-body checks share the runtime validator's structural rules for
`requestBody`, `content`, media-type entries, `schema`, `itemSchema`, and request
`encoding` maps and entries. Doctor reports all malformed nodes as `structure`
errors, including media types a particular request would not select and
operations without responses in OpenAPI 3.1/3.2. These checks do not turn doctor
into a complete OpenAPI linter: for compatibility, missing or null request-body
and request-content nodes retain the runtime behavior, and response-side
`encoding` is not inspected.

Parameter declarations are merged and checked by the runtime validator's
collector, so each error it raises on every request to an operation (a
parameter without `name` or `in`, both or neither of `schema` and `content`, a
`content` map without exactly one media type, a misused `in: querystring`, a
`style` the parameter's location does not allow (such as `style: matrix` on a
header, or `style: cookie` outside OpenAPI 3.2), a non-string `style` or
non-boolean `explode`, or in an OpenAPI 3.2 document an array or object
`in: cookie` parameter with `explode: false`) is also a doctor `structure`
error.

A response header declared with `schema` whose `style` is not `simple` (the only
style a Header Object allows), whose `style` is not a string, or whose `explode`
is not a boolean is a `structure` error too, as response header validation
rejects it. So are a response `headers` value or header definition that is not
an object, a required header with neither `schema` nor `content`, and a header
whose `content` map does not hold exactly one media type or sits alongside
`schema`.

## Features runtime validation does not enforce

Doctor reports each part of the contract that runtime validation accepts
without checking as a `skipped` issue in the `feature` category, so a clean
report means what the test suite will actually enforce:

- parameters declared with `content` whose media type is not JSON but declares a
  `schema`, except the OpenAPI 3.2 `in: querystring` parameter, and response
  headers declared the same way, whose presence alone is checked;
- request or response media types using `itemSchema` whose items are not
  decoded: anything but an exact OpenAPI 3.2 `application/jsonl`,
  `application/x-ndjson`, `*json-seq`, or `text/event-stream` key, unless a
  JSON media type also declares `schema`;
- non-JSON media types that declare a `schema`, except form request bodies
  (`application/x-www-form-urlencoded`, `multipart/form-data`) and
  `application/x-www-form-urlencoded` responses (an `application/*` or `*/*`
  range is reported too: it validates JSON bodies only);
- `multipart/form-data` responses with a `schema`;
- callbacks nested in a webhook or callback operation, which no target
  address reaches, and `webhooks` in an OpenAPI 3.0 document.

Webhooks and callbacks under `paths` are inspected with the same structure
checks as `paths` and counted in `operations` and `responses`; see
[Webhooks and callbacks](webhooks-and-callbacks.md). An `in: path` parameter
on one of them is a `structure` error: it has no path template to fill it, so
every request fails at runtime.

Media types are reported only when the surrounding body structure is valid;
a malformed node is a `structure` error instead. These issues never change the
exit code.

JSON and YAML are supported. YAML requires the optional `symfony/yaml` package, just like runtime validation.

## Examples that do not match their schema

Doctor validates every inline example against the schema it illustrates and
reports each one the schema rejects as a `warning` in the `example` category
([`GSO314`](failure-codes.md#gso314)). The spec stays enforceable, so the exit
code does not change, but generated docs, mocks, and fakes that serve the
example drifted from the contract. Checked:

- `example` and every `examples.<name>.value` on Media Type, Parameter, and
  Header objects;
- `example` on Schema objects and, in OpenAPI 3.1/3.2, every entry of the
  `examples` array, including nested property and composition schemas.

Examples are checked with the runtime validation pipeline: the same schema
conversion (`nullable`, the document's JSON Schema dialect, discriminator
enforcement) and the same validator, so doctor and runtime agree on what a
value is. A request body or parameter example is checked as a request, so a
`readOnly` property in it is rejected; a response or header example is checked
as a response. A Schema-level example describes both directions and may carry
`readOnly` and `writeOnly` properties. `externalValue` is never fetched, and
media types runtime validation does not evaluate (non-JSON, non-form) are not
checked. An example shared through a `$ref` within the document is reported
once, where it is defined; an example copied by hand is reported at every
place it appears.

In YAML, an unquoted date or date-time is read as a string in canonical form
(`2024-01-01`, `2024-01-01T12:00:00Z`). Quote a value whose exact spelling
matters: `example: 2024-01-01 12:00:00` is read as `2024-01-01T12:00:00`.

A recursive schema is read once: a finding inside it is reported once, not
once per level.

## Enum components no operation references

[Enum drift](enum-drift.md) binds a backed enum to any `components.schemas`
entry with an `enum` array, whether or not the API uses it. Doctor reports each
such component that no operation reaches as a `warning` in the `enum` category
([`GSO315`](failure-codes.md#gso315)), with its pointer in `pointer`. The exit
code does not change.

A component is referenced when a `$ref` under `paths` or `webhooks` leads to
it, directly or through other components, request bodies, responses,
parameters, headers, path items, or callbacks. A component referenced only by
another unreferenced component is reported too. A `$ref` inside `example`,
`examples`, `default`, `enum`, or `const` is data, not a reference. References
into other local files are followed the way the loader follows them; a
component that is itself a `$ref` counts as referenced when the operations
reference its target directly.

A dereferenced document has a copy in place of each `$ref`. A component
therefore also counts as referenced when an operation holds an identical copy
of it.

## Multiple specs

Repeat `--spec`, or provide comma-separated paths:

```bash
vendor/bin/gesso doctor \
  --spec=openapi/front.yaml \
  --spec=openapi/admin.json \
  --strip-prefix=/api
```

`--phpunit-snippet` prints the equivalent extension configuration when all entry documents share one directory: the bare `<bootstrap>` XML, followed by the same `gesso.php` that [`--emit-config`](#generate-a-gessophp) writes. The snippet uses each entry document's filename without its extension as the configured spec name.

Local external references are confined to each entry document's directory by
default. If an entry and its shared schemas use sibling directories, pass their
narrowest trusted common parent:

```bash
vendor/bin/gesso doctor \
  --spec=openapi/bundled/front.yaml \
  --local-ref-root=openapi \
  --phpunit-snippet
```

The generated PHPUnit snippet then uses `'base_path' => 'openapi'` and the
spec name `bundled/front`. Targets that escape the canonical root through
`../`, an absolute path, or a symlink are rejected; those forms remain valid
when their canonical targets stay inside the root.

## Generate a gesso.php

`--emit-config` prints the same settings as a [`gesso.php`](configuration.md)
file on stdout, so it can be redirected straight into place:

```bash
vendor/bin/gesso doctor \
  --spec=openapi/front.yaml \
  --spec=openapi/admin.json \
  --strip-prefix=/api \
  --emit-config > gesso.php
```

The file sets `spec.base_path`, `spec.names`, and, when given,
`spec.strip_prefixes` and `validation.acknowledged_unvalidatable_schemes`.
The base path is relative to the working directory, which is where
`gesso.php` resolves it from when the file is written there. The report goes
to stderr (or `--output-file`) so stdout carries only the PHP source. Nothing
is printed to stdout when a spec is rejected, and, as with
`--phpunit-snippet`, every entry document must share one directory unless
`--local-ref-root` names a common one; otherwise the command exits `2`.

## Read settings from gesso.php

The doctor reads `./gesso.php`, or the file named by `--config=<path>` (relative
to the working directory), and defaults these options from it:

| Option | `gesso.php` key |
|---|---|
| `--spec` | `spec.base_path` + `spec.names` (`spec.default` when `names` is absent), the same specs the PHPUnit extension loads |
| `--strip-prefix` | `spec.strip_prefixes` |
| `--acknowledge-unvalidatable-scheme` | `validation.acknowledged_unvalidatable_schemes` |

Each name resolves to the entry document the runtime loader picks
(`<base_path>/<name>.json`, then `.yaml`, then `.yml`), and `spec.base_path` is
the local-ref root unless `--local-ref-root` is given. Specs taken from the file
always stay inside it, as at runtime: a `spec.names` entry with a `..` segment
or an absolute path is an error. An explicit `--spec` under `spec.base_path`
uses it too; one outside it keeps its own directory as the root, without
affecting the others. Writing `--emit-config > gesso.php` over the conventional file works: the
empty file the shell creates is not read as a configuration. Once the file from
`--emit-config` is in place, run the doctor without flags:

```bash
vendor/bin/gesso doctor
```

The report is the same as the run that emitted the file. An explicit flag wins
over the file. A `--config` file that is missing (`GSO010`) or invalid
(`GSO901`) exits `2`; an absent `./gesso.php` changes nothing.

## Acknowledged unvalidatable security schemes

When the test suite acknowledges an unvalidatable security scheme by name (see [Acknowledging an unvalidatable security scheme](setup.md#acknowledging-an-unvalidatable-security-scheme)), set it once in [`gesso.php`](configuration.md) and the doctor reads it from there (see [Read settings from gesso.php](#read-settings-from-gessophp)):

```php
'validation' => [
    'acknowledged_unvalidatable_schemes' => ['ClientBasicAuth'],
],
```

`--acknowledge-unvalidatable-scheme=<name>` (repeatable) overrides the file for one run.

The scheme is still listed as a skipped feature, marked as acknowledged instead of prompting for a separate authentication test. A name that is not defined in `components.securitySchemes`, or that names a scheme the validator can enforce, is reported as a `configuration` warning so the acknowledged list cannot rot.

## HTTP references

Remote references remain opt-in because diagnostics must not access the network unexpectedly:

```bash
vendor/bin/gesso doctor \
  --spec=openapi/root.yaml \
  --allow-remote-refs \
  --remote-ref-host=specs.example.com \
  --remote-ref-max-bytes=10485760
```

The command automatically uses an installed Guzzle (`guzzlehttp/guzzle` plus `guzzlehttp/psr7`) or Symfony HttpClient PSR-18 implementation. Every permitted host must be listed with `--remote-ref-host`; repeat the option when a trusted contract intentionally spans hosts. A nested `$ref` that switches to an unlisted host is rejected before any request is sent. Each remote document is limited to 10 MiB by default; use `--remote-ref-max-bytes=<positive integer>` only when a trusted contract requires a larger bound. Without `--allow-remote-refs`, an HTTP(S) `$ref` is reported as a reference error with an actionable hint. Network failures, oversized or malformed remote documents, content-type mismatches, and reference cycles also exit non-zero.

## Installed version

`gesso --version` is a global flag on the binary, matched before any subcommand:

```bash
$ vendor/bin/gesso --version
gesso 3.0.0
```

It writes to STDOUT, writes nothing to STDERR, and exits `0`. When Composer's `InstalledVersions` metadata cannot be read it prints `gesso unknown` — the same sentinel the JSON documents emit — and still exits `0`, so a CI script or an agent probing for the version always gets an answer rather than a usage error. `gesso --help` lists it under `Global options:`.

## Machine-readable output

Use `--format=json` for CI and tooling. The top-level `schema_version` is currently `2` and will change if the machine-readable contract requires an incompatible revision.

Add `--output-file=<path>` to write the report, in either format, to a file instead of stdout. The file gets the same bytes stdout would.

```json
{
    "schema_version": 2,
    "tool": {
        "name": "studio-design/gesso",
        "version": "3.0.0"
    },
    "status": "ok",
    "summary": {
        "specs": 1,
        "operations": 4,
        "responses": 7,
        "errors": 0,
        "warnings": 0,
        "skipped": 0
    },
    "specs": [],
    "issues": [],
    "phpunit": null
}
```

`tool` is `{ "name": "studio-design/gesso", "version": "<installed version or 'unknown'>" }`, the same block the [coverage JSON](coverage-json-schema.md) and [validation JSON](validation-json-schema.md) documents carry, in the format described under [Installed version](cli.md#installed-version). `"unknown"` is emitted when Composer's `InstalledVersions` metadata is unavailable; the field is always a string.

Additive changes — a new field such as `tool`, or a new `category` slug — keep `schema_version` at `2`. Removals, renames, and type changes bump it. Version `2` (3.0) renamed the v2 `schemaVersion` key to `schema_version`. The JSON Schema is [`schemas/doctor.v2.schema.json`](schemas/doctor.v2.schema.json); see [JSON Schemas](cli.md#json-schemas).

Every issue has a stable `severity`, `category`, `spec`, `message`, and nullable `suggestion` field, plus the [failure code](failure-codes.md) of its category in `code` (for example `GSO306` for `structure`) and that code's page in `docs_url`. An `example` issue also carries `pointer`, the RFC 6901 pointer to the example in the spec (an `enum` issue carries the component's), and `schema_pointer`, the pointer to the failing keyword in the example's schema (in the schema the validator ran; it may run through `/$defs/<name>`, whose names are not part of the contract, as in [validation JSON](validation-json-schema.md)) or `null`. The text report prints the code before the category: `ERROR [GSO306] [structure] openapi.json: …`. `gesso explain <code>` prints the same entry in the terminal. Severities are:

- `error`: the contract cannot be loaded or enforced as configured;
- `warning`: validation can proceed, but the package detected a compatibility limitation;
- `skipped`: a recognized contract feature is not currently enforced and needs a separate test.

Categories currently emitted are `io`, `parser`, `version`, `dialect`, `references`, `structure`, `keyword`, `feature`, `dependency`, `configuration`, `spec`, `compatibility`, `internal`, `example`, and `enum`. Consumers should branch on `severity` and `category`, not the human-readable message.

## Exit codes

| Code | Meaning |
|---:|---|
| `0` | All selected specs are compatible. Warnings and skipped features may still be present. |
| `1` | At least one diagnostic error prevents reliable contract enforcement. |
| `2` | The command-line invocation is invalid, such as a missing `--spec` or unknown format. |

An `--output-file` that cannot be written also exits `2`. Shared conventions: [CLI reference](cli.md#exit-codes).

Treat both `1` and `2` as CI failures. Always inspect warnings and skipped features even when the exit code is `0`.
