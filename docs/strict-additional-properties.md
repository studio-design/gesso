# Undocumented response-property detection (`strict.additional_properties`)

JSON Schema treats an object as open when `additionalProperties` is omitted.
That default is useful for schema evolution, but it also means a response can
return fields that are absent from the OpenAPI contract and still pass
validation. Generated clients and API consumers cannot rely on those fields.

`strict.additional_properties` is an opt-in response gate that reports such
fields after ordinary conformance validation succeeds.

## Configuration

Set `strict.additional_properties['run']` in the root `gesso.php` the extension
reads (see [Shared configuration](configuration.md)):

```php
// gesso.php
return [
    'spec' => ['base_path' => 'openapi/bundled', 'names' => ['front', 'admin']],
    'strict' => ['additional_properties' => ['run' => 'warn']],
];
```

The v2 `strict_additional_properties` /
`strict_additional_properties_per_call` PHPUnit parameters were removed in 3.0.

| Value | Behaviour |
|---|---|
| `off` | Default. No report and no exit-code change. |
| `warn` | Write one aggregated diagnostic to STDERR and GitHub Step Summary; exit zero. |
| `fail` | Write the same diagnostic and exit non-zero when findings exist. |

Only conformance-passing responses contribute. Skipped or invalid responses do
not create findings.

Each finding names the property, its JSON pointer, the operation/status/content
type that returned it, and the number of observations. Arrays use the same
`[*]` pointer notation as [`strict.required`](strict-required.md#how-it-works):

```text
[OpenAPI Strict Additional Properties] WARNING: [GSO502] 1 undocumented response property was observed.

  - /items[*]/internal_score (internal_score) — spec 'front', GET /catalog, 200, application/json; observed in 3 response(s)
```

The [JSON coverage report](coverage-json-schema.md#strict-findings) lists the same findings under `specs.<name>.strict_additional_properties`. [`gesso suggest`](suggest.md) writes them as an OpenAPI Overlay.

## Declaration rules

At every observed object node, Gesso combines declarations from the effective
schema:

- exact names in `properties` are declared;
- names matching `patternProperties` are declared;
- `allOf` branches contribute declarations independently. A name matched by
  `properties` or `patternProperties` in one branch does not suppress a
  schema-form `additionalProperties` that applies in another branch;
- an explicit `additionalProperties` keyword means the object intentionally
  documents its open/closed policy, so the dynamic property itself is not
  reported;
- `unevaluatedProperties` has the same effect only when the selected JSON
  Schema dialect supports it. The document-level `jsonSchemaDialect` and local
  `$schema` overrides are honored. Draft 06/07 and OpenAPI 3.0 do not treat it
  as an open policy.

Child schemas collected from an `allOf` embedded schema resource retain that
resource's effective dialect across `properties`, `patternProperties`, open
property schemas, and array item schemas.

`additionalProperties: false` remains ordinary conformance enforcement: a
response with an extra property fails validation before this gate runs.
`additionalProperties: true` and schema forms document an open object. For a
schema form, Gesso continues walking the dynamic property's value, so an
undeclared nested field can still be reported:

```yaml
type: object
additionalProperties:
  type: object
  properties:
    id: {type: string}
```

Here `user-42` is a documented dynamic key, while
`/user-42/internal_score` is a finding if its value returns that undeclared
field.

When `additionalProperties` and `unevaluatedProperties` occur at the same
schema location, `additionalProperties` evaluates the dynamic property first.
The inspector therefore does not reapply `unevaluatedProperties` to that
property.

`anyOf`, `oneOf`, `if`/`then`/`else`, and `dependentSchemas` nodes are skipped
conservatively when those keywords are active in the selected dialect.
Disjunctions nested inside `allOf` branches trigger the same conservative
skip.
Selecting the effective runtime branch would require retaining branch-level
validator output; guessing could produce false positives.

For arrays, Draft 2020-12 and the OpenAPI base dialect apply each
`prefixItems` schema only to its matching index and apply `items` only after
that prefix. Draft 06/07 and 2019-09 use their dialect-specific `items` tuple
semantics.

## Per-call mode

`strict.additional_properties['per_call'] = 'warn'` emits an `E_USER_WARNING`
immediately for each passing response with a finding:

```php
// gesso.php
return [
    'strict' => ['additional_properties' => ['per_call' => 'warn']],
];
```

```xml
<phpunit failOnWarning="true">
    <extensions>
        <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
    </extensions>
</phpunit>
```

Per-call mode is warn-only. Use PHPUnit's `failOnWarning="true"` to turn it
into a per-test failure, or use `strict.additional_properties['run'] = 'fail'` for the
aggregated run-level gate.

Unlike `strict.required`, this check does not infer an invariant from an
intersection. One observation is enough to prove that a returned field is
undocumented, and partial runs can report the findings they actually observe.

## Interaction with `strict.required`

The two gates catch different omissions and can run together:

- `strict.required` finds a declared property that appears in every response
  but is missing from `required`;
- `strict.additional_properties` finds a returned property absent from both
  `properties` and `patternProperties` when the object has no explicit open
  policy.

For a closed, exact object contract, declare its complete `properties`, add
invariant fields to `required`, and set `additionalProperties: false`.

## Parallel test runners

A worker records strict additional-properties evaluations and findings, and
exports them in the coverage sidecar, when its own
`strict.additional_properties['run']` or `['per_call']` in `gesso.php` is not
`off`. Evaluate the merged gate after paratest or Pest parallel runs:

```bash
vendor/bin/gesso coverage:merge \
  --spec-base-path=openapi/bundled \
  --spec-name=front,admin \
  --strict-additional-properties=fail
```

Fail mode exits non-zero when no worker sidecars exist because the gate cannot
be evaluated. When sidecars do exist, the strict gate is evaluated independently
of whether the requested `--spec-name` values produce any coverage-report rows.

The `gesso.php` setting controls sequential PHPUnit, whether a worker
records, and the merge's default mode. The merge CLI flag overrides the mode,
so changing warn/fail does not require rerunning workers.

With both `strict.additional_properties['run']` and `['per_call']` off, the
extension skips the inspection and records nothing, in a worker as in a
sequential run, and the worker's sidecar carries no strict
additional-properties half. A gate requested only through the merge flag then
cannot be evaluated: `fail` exits `1` and `warn` prints a WARNING, each with
the number of workers that did not record.
