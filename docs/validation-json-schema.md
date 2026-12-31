# Validation JSON Schema

`Studio\Gesso\JsonValidationResultRenderer::render()` turns any
`OpenApiValidationResult` into a machine-readable JSON document for consumers
that need more than the flat assertion text — CI ingestion, IDE annotations,
scripted triage, or AI-assisted remediation. This page documents the schema so
downstream consumers can rely on a stable shape.

A sample document is committed at [`samples/validation.json`](samples/validation.json).
The JSON Schema is [`schemas/validation.v1.schema.json`](schemas/validation.v1.schema.json); see
[JSON Schemas](cli.md#json-schemas).

```php
use Studio\Gesso\JsonValidationResultRenderer;

$json = JsonValidationResultRenderer::render($result);
// Optionally embed a reproduction command (redact secrets first — the
// built-in curl reproduction output is already redacted by default):
$json = JsonValidationResultRenderer::render($result, $curlCommand);
```

The document is deliberately timestamp-free: rendering the same result twice
produces byte-identical output, so snapshot tests and CI diffing work without
masking.

## Selecting json failure output in adapters

Every framework adapter (Laravel, Symfony, Pest, PSR-7) can emit this document
in its assertion failure message instead of the plain text shape. One
process-wide switch selects the mode everywhere, resolved in priority order:

1. the `GESSO_VALIDATION_FORMAT` environment variable (`text` | `json` |
   `agent` | `auto`);
2. `ValidationOutput::use(ValidationOutputFormat::Json)` — call it from your
   test bootstrap, or set `validation.format` in the root `gesso.php` read
   by the PHPUnit extension, which calls it for you:

   ```php
   return [
       'spec' => ['base_path' => 'openapi/dist'],
       'validation' => ['format' => 'json'],
   ];
   ```

3. `auto` (the default): `text`, or the compact
   [agent shape](setup.md#agent-failure-output) under a detected coding agent.

An unrecognised value warns on STDERR and never changes the selection:
resolution falls through to the next source (so an invalid `GESSO_VALIDATION_FORMAT`
value keeps a format already selected via `ValidationOutput::use()`).

In json mode a failing assertion message is one human-readable header line
followed by this document (the curl reproduction moves into
`reproduce_command`, so no separate `Reproduce:` line is emitted):

```
OpenAPI schema validation failed for GET /v1/pets (spec: front):
{
    "schema_version": 1,
    ...
}
```

Under a detected [coding agent](setup.md#agent-failure-output) the document in
the failure message is a single line with the same content.
`JsonValidationResultRenderer::render()` itself always pretty-prints.

Everything after the first line parses as JSON. The one exception is the PSR-7
exchange assertion (`assertOpenApiExchange()`), which
validates two results at once: it emits one `[request]` / `[response]` label
line plus document per *failing* side, each block parseable on its own and all
blocks sharing the same `reproduce_command`.

## Top level

| Field | Type | Description |
|-------|------|-------------|
| `schema_version` | `integer` | Bumped on incompatible contract changes. The current version is `1`. Consumers SHOULD reject unknown values. |
| `tool` | `object` | `{ "name": "studio-design/gesso", "version": "<installed version or 'unknown'>" }`. The version is the release tag without its leading `v` (`3.0.0`, `3.0.0-beta.1`), or the branch name for a branch install (`dev-main`); see [Installed version](cli.md#installed-version). `"unknown"` is emitted when Composer's `InstalledVersions` metadata is unavailable; the field is always a string. |
| `outcome` | `string` | One of `"success"`, `"failure"`, `"skipped"` — the result's `outcome()` enum value. |
| `spec` | `string \| null` | The spec name the validator checked against (`front` for `front.json`). `null` for a result built without one, such as a custom `OpenApiValidationResult::failure()` call that does not pass `specName:`. |
| `matched` | `object` | Operation context the validator resolved. See [matched fields](#matched-fields). |
| `skip_reason` | `string \| null` | Human-readable reason for `"skipped"` outcomes; `null` otherwise. |
| `reproduce_command` | `string \| null` | The command passed as the second `render()` argument, verbatim. It is `null` when omitted, including when an assertion cannot build the [bounded reproduction](setup.md#reproduction-commands-in-failure-output). Pass a pre-redacted command. The built-in curl formatter redacts sensitive headers, cookies, query parameters, form fields and nested JSON fields by default. For malformed JSON it omits the body. |
| `issues` | `array` | One entry per structured issue, in the same order as `errors()`. Empty for `"success"` and `"skipped"` outcomes. See [Issue](#issue). |
| `truncated` | `boolean` | `true` when the validator may have stopped collecting schema violations at its `validation.max_errors` cap, so more may exist than `issues` lists — the result's `isTruncated()`. The cap applies to each object, array, and `required` list on its own, so `issues` can hold more entries than the cap and still be truncated. It is `true` whenever one of them reached the cap, including when exactly that many violations were all there was. Always `false` with a cap of `0`. |

## Matched fields

| Field | Type | Description |
|-------|------|-------------|
| `method` | `string \| null` | HTTP method as passed to the validator — the same value as each issue's `method`, not normalized (OpenAPI 3.2 `additionalOperations` methods are case-sensitive). `null` for a result built without one (`matchedMethod:` not passed to the factory). |
| `path` | `string \| null` | Matched spec path template (e.g. `/v1/pets/{petId}`), or the address of the webhook or callback Path Item the validation targeted (e.g. `#/webhooks/newPet`, see [Webhooks and callbacks](webhooks-and-callbacks.md#addresses)); `null` when no path matched. |
| `status_code` | `string \| null` | Spec response key (`"200"`, `"5XX"`, `"default"`) or the literal status for skipped responses; `null` for request-side results and unresolved lookups. |
| `content_type` | `string \| null` | Spec media-type key (spec author's casing) the body was checked against; `null` when no body lookup occurred. |

## Issue

Each entry serialises one `ValidationIssue` field-for-field (snake_case). The
`category` slugs and null-ness semantics are the same as the PHP API — see
[api-reference.md](api-reference.md#openapiresponsevalidator) and
[versioning.md](versioning.md#whats-covered-by-semver).

| Field | Type | Description |
|-------|------|-------------|
| `code` | `string \| null` | Stable [failure code](failure-codes.md) derived from `category` and `keyword` (`GSO212` for a `response.body` `type` violation). `gesso explain <code>` explains it. `null` only for a category the installed version does not know. |
| `docs_url` | `string \| null` | Documentation page of `code`; `null` when `code` is. |
| `category` | `string` | Stable slug naming the producing validator (`request.body`, `response.header`, …). Results built by code that predates the structured API derive `"unknown"`. |
| `message` | `string` | Exact human-readable error text. **Not** a compatibility surface — assert on `category` and context instead. |
| `instance_path` | `string \| null` | RFC 6901 JSON Pointer: `""` is the document root and `"/"` is the property whose name is the empty string. (The human-readable `message` prefix renders the root as `[/]` for historical reasons; `instance_path` is the unambiguous form.) Set on schema violations — for body issues it points into the validated body, for parameter / response-header issues into the named value; `null` for structural and spec-malformation errors. |
| `keyword` | `string \| null` | JSON Schema keyword that failed (`type`, `required`, `enum`, …). Set on schema violations, and additionally as a synthetic violation kind: `"required"` when a required parameter / header / security credential is missing, `"format"` when a credential is present but unusable, `"parse"` when the PSR-7 adapter could not read or JSON-decode a body. `null` otherwise. |
| `schema_pointer` | `string \| null` | RFC 6901 JSON Pointer into the schema the validator ran, ending at the failing keyword: `"/properties/name/type"`. That schema is built from the operation's schema for the body, parameter, or header: `$ref`s are inlined, and OpenAPI 3.0 schemas are the converted form Gesso enforces (`nullable: true` reads as `type: [..., "null"]`). A schema that is not inlined is kept under `$defs`, so the pointer may run through `/$defs/<name>`; neither the names nor which schemas are kept there are part of this contract. To locate the failing schema in the spec, use `schema_origin`; where it is `null`, `method`, `path`, `status_code`, and `content_type` identify the operation's schema. Set on schema violations; `null` otherwise. |
| `actual` | `string \| null` | JSON encoding of the failing value (`"42"`, `"\"maybe\""`, `"null"`), cut at 80 characters with `…`. `null` when the value is an object or an array, and on issues that are not schema violations. `"<redacted>"` when the value sits under a credential-like name (`password`, `token`, `secret`, `api_key`, …, the same rule as the reproduce command) or a `format: password` schema. |
| `expected` | `string \| null` | JSON encoding of the failing keyword's value (`"\"string\""`, `"[\"id\",\"name\"]"`, `"8"`), cut the same way. `null` when that value is a subschema (`oneOf`, `items`, …) and on issues that are not schema violations. |
| `schema_origin` | `object \| null` | Where the failing schema node was declared before `$ref` inlining: `{ "file": string \| null, "pointer": string }`. `file` is relative to the spec base path (`/`-separated), the redacted URL for an HTTP(S) reference, or `null` when the root document's location is unknown. `pointer` is the RFC 6901 pointer inside that document (`"/components/schemas/Pet"`, without `#`); `""` is a reference to a whole file. The origin is the nearest `$ref` target or `components.schemas` entry enclosing the failing node, and a discriminator subtype names its own. `null` when the origin cannot be established: a schema written inline outside any referenced one, a schema merged with its `$ref` siblings (OpenAPI 3.1+) or written in those siblings, a discriminator subtype outside `components.schemas`, and issues that are not schema violations. |
| `properties` | `object \| null` | The object members the issue is about: `{ "kind": string, "names": string[], "truncated": boolean }`. `kind` is `"missing"` for a schema `required` issue and `"unexpected"` for `additionalProperties: false` or `unevaluatedProperties: false`; a minor release may add kinds. `names` are exact property names of the object at `instance_path`, not JSON Pointer escaped, in the validator's order. `truncated` is `true` when `names` may be incomplete: over 20 names, a name over 80 characters or not valid UTF-8 (left out, never shortened), a `required` list cut at `validation.max_errors`, or unexpected names withheld because the object sits under a credential-like name. `null` on every other issue, including a missing required parameter, whose name is in `parameter`. |
| `parameter` | `string \| null` | Name of the spec object a non-body issue is about: the request parameter (`request.parameter.*`), response header (`response.header`), or security scheme (`request.security`). `null` for body issues and for errors not attributable to one named object (structural spec errors, error-boundary captures). |
| `method` | `string \| null` | HTTP method of the validated operation. |
| `path` | `string \| null` | Matched spec path template, or a webhook / callback address. |
| `status_code` | `string \| null` | Spec response key. Always `null` on request-side issues. |
| `content_type` | `string \| null` | Resolved spec media-type key. Set only on body issues and on the `response.content_type` note (where it is still the key the body was validated against — the undeclared Content-Type that triggered the note appears in `message`). |

## Versioning

The document shape is covered by the [versioning policy](versioning.md):

- Adding a new field is a minor change — consumers MUST ignore fields they do
  not recognise.
- Removing or renaming a field, changing a field's type, or changing the
  meaning of an existing value is a major change and bumps `schema_version`.
- New `category` slugs and new `keyword` values may appear in minor releases.
- New failure codes may appear in minor releases. A minor release may also
  give a `category` / `keyword` pair that fell back to its category's generic
  code a more specific code; an existing code never changes meaning.

## Security notes

- The renderer itself adds no absolute filesystem paths or environment
  details — every field is derived from the validation result plus the
  caller-supplied `reproduce_command`, and `schema_origin.file` holds only a
  path relative to the spec base path (or a redacted URL). `message` and
  `reproduce_command` are emitted verbatim, so anything they embed (request/response fragments, absolute paths in test
  payloads or commands) passes through: treat the document with the same
  sensitivity as your test payloads and redact before rendering if needed.
  `actual` redacts credential-like names and leaves objects and arrays out,
  but a secret under an ordinary property name is printed like any other
  scalar. `properties.names` prints the names of unexpected members, so a
  secret used as a property name appears there and in `message`.
- Invalid UTF-8 byte sequences inside messages are replaced with U+FFFD so the
  document always renders instead of masking the original validation failure.
