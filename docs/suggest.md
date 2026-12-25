# Suggested spec fixes (`gesso suggest`)

> **Experimental.** `gesso suggest` may change or be removed in a 3.x minor release;
> see [Experimental surfaces](versioning.md#experimental-surfaces).

`gesso suggest` turns what the strict checks found in a test run into an
[OpenAPI Overlay 1.0.0](https://spec.openapis.org/overlay/v1.0.0.html). Each
action is one edit to the spec, with the tests that back it. Gesso only writes
the Overlay. It never applies one, and never changes your spec.

| Finding | Suggested edit |
|---|---|
| [Strict required](strict-required.md) (`GSO501`): a property is in every observed response but not in `required` | Add it to `required` |
| [Strict additional properties](strict-additional-properties.md) (`GSO502`): a response has a property the schema does not declare | Add it to `properties`, with an empty schema to fill in |

## Use

1. Turn on the checks, the [test index](coverage.md#test-index), and the JSON
   report in `gesso.php`:

   ```php
   return [
       'strict' => [
           'required' => ['run' => 'warn'],
           'additional_properties' => ['run' => 'warn'],
       ],
       'coverage' => [
           'test_index' => true,
           'report_output' => ['json' => 'build/coverage.json'],
       ],
   ];
   ```

2. Run the whole suite. A partial run writes no JSON report. With
   [parallel workers](parallel.md), use the JSON report of `coverage:merge`.

3. Write the Overlay:

   ```bash
   vendor/bin/gesso suggest \
     --spec=openapi.json \
     --coverage=build/coverage.json \
     --output-file=build/overlay.json
   ```

4. Review the actions, drop the ones you disagree with, and apply the rest with
   any tool that supports Overlay 1.0.0, or by hand.

`--spec` is the entry document as you wrote it, with its `$ref`s. The key under
`specs` in the coverage file defaults to its file name without the extension;
`--spec-name` sets another. `--extends=<uri>` fills in the Overlay's `extends`.

## An action

```json
{
  "target": "$['components']['schemas']['Pet']['required']",
  "description": "Add `name` to `required`: present in every observed response of GET /pets/{id} 200 application/json (3).",
  "update": "name",
  "x-gesso": {
    "kind": "strict-required",
    "applicability": "MaybeIncorrect",
    "applicability_reasons": ["shared-target"],
    "evidence": [
      {
        "code": "GSO501",
        "endpoint": "GET /pets/{id}",
        "status_key": "200",
        "content_type_key": "application/json",
        "pointer": "/",
        "keys": ["name"],
        "hits": 3,
        "tests": [{ "class": "App\\Tests\\PetTest", "method": "test_shows_a_pet", "data_provider": false }],
        "tests_truncated": false
      }
    ]
  }
}
```

- `target` is a JSONPath [Normalized Path](https://www.rfc-editor.org/rfc/rfc9535#section-2.7),
  so it selects one node. References inside the file are followed: the edit
  goes where the property is declared.
- When the schema has no `required` yet, one action adds the list with every
  suggested name.
- Findings that lead to the same edit share one action with several `evidence`
  entries.
- `tests` lists the tests that validated the response, up to 20. That can be
  more tests than the ones whose response showed the finding.

The [JSON Schema](cli.md#json-schemas) of the output is
[`suggest.v1.schema.json`](schemas/suggest.v1.schema.json).

## Applicability

The levels are the ones
[rustc](https://doc.rust-lang.org/rustc/json.html) uses. They assume you have
decided that the spec is what should change. A response that always has a
property does not prove the API promises it, whatever the level.

| `applicability` | Meaning |
|---|---|
| `MachineApplicable` | The edit changes only the response the evidence is about, and no evidence is missing. |
| `MaybeIncorrect` | The edit is valid, but one of the reasons below applies. |
| `HasPlaceholders` | You have to fill something in. Every `strict-additional-properties` action has this level: the new property's schema is `{}`. |
| `Unspecified` | Not written today. |

| `applicability_reasons` | Meaning |
|---|---|
| `shared-target` | The schema is referenced from another place too, so the edit reaches responses or requests the evidence does not cover. |
| `external-refs` | The spec refers to other files. They may refer back to this schema, which Gesso does not check. |
| `tests-truncated` | More than 20 tests validated the response. |
| `workers-missing` | A merged run had workers without a test index. |

There is no minimum number of responses. Filter on `hits` if one response is
too little for you.

## Findings without an action

A finding Gesso cannot turn into an edit is listed in `x-gesso.unplaced` and on
stderr, with a `reason`:

| `reason` | Meaning |
|---|---|
| `external-ref` | The schema is in another file. An Overlay edits one document. |
| `property-not-declared` | No schema declares the property, so `required` is not the place to start. |
| `already-in-spec` | The spec already has it. It changed after the run. |
| `not-found` | The location is not in the spec, or is inside an `anyOf` / `oneOf` or an array with `prefixItems`, where the finding does not say which schema applied. |
| `webhook-or-callback` | Webhook and callback operations are not supported. |
| `no-test-evidence` | The test index has no test for the response, for example because it was validated outside a test method, or, before PHPUnit 13.4, only by tests that [run in their own process](coverage.md#test-index). |

With no action at all, no Overlay is written, because one needs at least one
action. The exit code is still `0`. See [exit codes](cli.md#exit-codes).
