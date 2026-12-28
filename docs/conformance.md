# Conformance

Gesso is measured against two corpora nobody here maintains, both pinned by
commit SHA in `composer.json` and asserted on every CI run:

| Corpus | Question it answers | Result |
| --- | --- | --- |
| [OAI/learn.openapis.org][learn] | Does Gesso understand the documents the OpenAPI Initiative itself publishes? | 22 of 22 files load without error; one document reports three not-enforced security schemes |
| [JSON Schema Test Suite][suite] | What does Gesso's schema rewriting change about a schema's meaning? | 35 of 3,784 verdicts change, including 24 corrections to the suite verdict |

Both results are committed as machine-readable baselines, so a number can only
move when someone updates the record.

The test suite also feeds a
[comparison with `league/openapi-psr7-validator`](#measured-against-leagueopenapi-psr7-validator),
which is repeated every quarter instead of on every CI run.

## OpenAPI example documents

Corpus: [`OAI/learn.openapis.org`][learn] at
`43756549c27cbf84107b190b82c65e0336f2f09f` (CC-BY-4.0) — the example API
descriptions published by the OpenAPI Initiative alongside the specification.

Every document for OAS 3.0, 3.1, and 3.2 is loaded through `OpenApiSpecLoader`
and diagnosed by `gesso doctor`, in **both** its JSON and its YAML form: 11
documents, 22 files. The `examples/v2.0` directory is Swagger 2.0, which this
package does not accept by design, and is not measured.

| Document | OAS | Operations | Responses | Diagnosis |
| --- | --- | ---: | ---: | --- |
| `v3.0/api-with-examples` | 3.0.0 | 2 | 4 | clean |
| `v3.0/callback-example` | 3.0.0 | 2 | 3 | clean — the callback's operation and responses are counted |
| `v3.0/link-example` | 3.0.0 | 6 | 6 | clean |
| `v3.0/petstore` | 3.0.0 | 3 | 6 | clean |
| `v3.0/petstore-expanded` | 3.0.0 | 4 | 8 | clean |
| `v3.0/uspto` | 3.0.1 | 3 | 5 | clean |
| `v3.1/non-oauth-scopes` | 3.1.0 | 1 | 0 | clean |
| `v3.1/tictactoe` | 3.1.0 | 3 JSON / 5 YAML | 5 JSON / 8 YAML | `warning` — 3 security schemes and 2 `text/html` responses reported as not enforced |
| `v3.1/webhook-example` | 3.1.0 | 1 | 1 | clean — the webhook's operation and response are counted |
| `v3.2/3.2-query-example` | 3.2.0 | 1 | 1 | clean |
| `v3.2/3.2-tags-example` | 3.2.0 | 4 | 0 | clean |

Nothing here produces an error: `gesso doctor` exits `0` on all 22 files and
reports `status: ok` for ten of the eleven documents. `tictactoe` is at
`status: warning`, from `skipped` diagnostics only: its HTTP Basic and OAuth2
schemes and `text/html` error bodies are recognized, then reported as not
enforced rather than silently passed — the same parts runtime validation
skips. Webhooks and callbacks are validated through a target
([Webhooks and callbacks](webhooks-and-callbacks.md)), so the doctor inspects
them like `paths` and counts their operations and responses. "Clean" in the
table above means no issue of any severity.

Recorded in `tests/fixtures/compatibility/v1-oas-example-documents.json` and
asserted by `tests/Integration/Conformance/OasExampleDocumentTest.php`. Issues
are pinned as `severity/category` pairs, not prose: message wording is not a
compatibility surface (see [versioning](versioning.md)) and is pinned by the
doctor's own unit tests.

Four things the table is deliberately not hiding:

- **`webhook-example` has no `paths`.** The document describes only
  `webhooks`; its one operation is the webhook, which a test reaches with
  `OpenApiPathItem::webhook('newPet')`, never through a request path.
- **`tictactoe` counts 3 operations and 5 responses as JSON, 5 and 8 as
  YAML.** That difference is upstream, not in the pipeline: the YAML form
  declares a `202` on `POST /board/{row}/{column}` that the JSON form omits,
  plus a callback and a webhook the JSON form does not have.
- **`3.2-query-example` writes its dates unquoted in YAML.** Its YAML form has
  `example: 2026-06-15` and similar date and date-time values. symfony/yaml
  follows YAML 1.1 and reads those as timestamps, so the loader turns them back
  into the strings the JSON form carries. Every document other than `tictactoe`
  is diagnosed identically in both serializations, and the test asserts that.
- **The YAML forms are copied out of the corpus before they are read.** The
  corpus ships `petstore.json` and `petstore.yaml` side by side, and the loader
  resolves a bare spec name to the JSON sibling first — the doctor reports that
  shadowing as a configuration error rather than diagnosing a file the runtime
  would not have loaded. Copying the YAML forms into a tree of their own
  exercises the YAML pipeline for real instead of pinning that diagnostic.
- **Three of these documents used to fail.** `webhook-example`,
  `non-oauth-scopes`, and `3.2-tags-example` omit `paths` or an operation's
  `responses`, which OAS 3.1 made optional; the doctor reported all three as
  structure errors until [#479](https://github.com/studio-design/gesso/pull/479)
  made the check version-aware. That is what this corpus is for.

## JSON Schema conversion delta

Gesso rewrites your OpenAPI Schema Objects before validating anything: OAS 3.0
is lowered to Draft 07, `discriminator` becomes `if`/`then` conditionals,
`nullable` becomes a type array, annotation keywords are stripped, and
`readOnly` / `writeOnly` become boolean subschemas. That rewriting is the part
of a contract-testing tool most likely to quietly change what your spec means.

This section measures exactly where it does. Of 3,784 official test-suite cases
put through both pipelines, conversion changes 35 verdicts. For 24 cases
it recovers the result expected by the official suite from a parser error.
Every change is listed with a reason.

### What is measured

3,784 of the 3,824 cases in the [official JSON Schema Test Suite][suite] are
validated twice:

1. **bare** — the schema exactly as the suite wrote it, through
   [opis/json-schema][opis] with the parser options Gesso's validators use;
2. **converted** — the same schema after
   `Studio\Gesso\Spec\OpenApiSchemaConverter::convert()`, through the same
   validator.

The remaining 40 are outside this converter-only comparison. 4 are
excluded outright (see below) and 36 have a boolean root. The OpenAPI
3.1 and 3.2 loader handles boolean media schemas before the array-based
`convert()` step. `BooleanMediaSchemaTest` separately checks the 18 cases
in the pinned `draft2020-12/boolean_schema.json` on requests and responses,
inline and by reference. OpenAPI 3.0 requires a schema object. Both
exclusion counts remain in the baseline.

Only the cases where the two verdicts differ are recorded. The recorded set is
committed as
`tests/fixtures/compatibility/v1-json-schema-conversion-delta.json`
and asserted by `tests/Integration/Conformance/JsonSchemaConversionDeltaTest.php`
on every CI run. A new entry fails the build; so does a disappeared one.

**This does not claim that Gesso is a conformant JSON Schema validator.**
That claim belongs to opis, and it is measured independently by
[Bowtie][bowtie] via the `php-opis-json-schema` harness — a report Gesso has no
hand in producing. What is measured here is the delta Gesso adds on top of
opis, because that is the part no external report covers.

### Current result

Corpus: [`json-schema-org/JSON-Schema-Test-Suite`][suite] at
`cf2e5e0ff2e3d90239c3b59e68ac4c080bd4ac92` (MIT), pinned by commit SHA in
`composer.json`. `composer.lock` is not committed for a library, so
`composer.json` is the pin.

| Suite | OAS pipeline | In corpus | Excluded | Boolean root | Compared | Verdict changed |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| `draft7` | 3.0 → Draft 07 | 1,657 | 0 | 18 | 1,639 | 12 |
| `draft2020-12` | 3.1 / 3.2 → 2020-12 | 2,167 | 4 | 18 | 2,145 | 23 |
| **Total** | | **3,824** | **4** | **36** | **3,784** | **35** |

Required and `optional/` cases are both included, `optional/format/` among
them. The suite's `remotes/` directory is served at `http://localhost:1234/` as
the suite expects, so remote `$ref` cases genuinely resolve instead of failing
identically on both sides.

The parser options are opis' compliant set, with one exception: `dependencies`
is still enforced under 2020-12, as the suite's
`optional/dependencies-compatibility.json` expects (14 of its 36 cases need
it). Both runs read it the same way, so the delta cannot show that choice;
`SchemaValidatorRunnerTest` pins it.

OAS 3.2 shares the 3.1 conversion pipeline, so running it would reproduce the
3.1 numbers exactly and it is not run twice.

#### The 35 differences

Each case cites one of three keys in the baseline's `reasons` map.

**`integral-count` (24 cases)**. Draft 07 and 2020-12 each have a valid
and an invalid example for six decimal-valued bounds. JSON Schema
[defines an integer by its value](https://json-schema.org/draft/2020-12/json-schema-validation.html#section-6.1.1).
For example, `2.0` as `maxLength` arrives as a PHP float and bare opis
raises `InvalidKeywordException`. The converter passes an exact integer
for these bounds. All 24 converted results agree with the suite.

**`unsupported-dialect` — 9 cases** (`vocabulary.json`,
`format-assertion.json`). These declare a custom metaschema URI in `$schema`.
`OpenApiSchemaDialect::assertSupported()` rejects unknown dialects with
`InvalidOpenApiSpecException` instead of falling back to one with different
semantics. Deliberate, and documented in
[supported features](supported-features.md#openapi-30-31-and-32).

**`stripped-annotation-ref` — 2 cases** (`refOfUnknownKeyword.json`). The
schema points `$ref` at `#/examples/0`. The converter strips `examples` as an
OAS annotation keyword, so the reference target no longer exists and opis
reports an unresolved reference. A spec that references into an `examples`
array is unsupported; the outcome is a loud error, never a silent pass.
Referencing annotation internals is not something OpenAPI sanctions, so this is
documented rather than fixed.

#### The 4 exclusions

`unevaluatedItems with $dynamicRef` and `unevaluatedProperties with $dynamicRef`
(2020-12) are skipped before they run. Bare opis recurses without bound on them
and exhausts the stack — the conversion layer is not involved, and the
resulting fatal error is not catchable from PHP, so the groups have to be
excluded statically. They are listed in the baseline with that reason so the
exclusion stays visible instead of silently shrinking the corpus.

## Expected verdicts for unevaluated members

A shared parser error can leave the conversion delta unchanged.
`UnevaluatedMembersTest` checks the expected result of each applicable
2020-12 `unevaluatedProperties.json` and `unevaluatedItems.json` case
through both body validators under OpenAPI 3.1 and 3.2. The test preserves
object, array and null values and checks for schema violations on invalid
data. A skip or a malformed spec cannot stand in for an expected rejection.

The pinned files contain 200 cases. The test runs the 152 standalone cases
and 44 with local references rebased into `components.schemas`, the recursive
`#` of `unevaluatedProperties + single cyclic ref` among them. It excludes the
four `$dynamicRef` cases described above.

## Recursive schemas

The upstream suite says little about recursion through OpenAPI components, so
`tests/Unit/Spec/RecursiveSchemaComparisonTest.php` draws random recursive
documents from fixed seeds and compares Gesso's verdicts with two references:
opis reading the original document with its `$ref`s in place, and the same
document written out to a fixed depth, validated through the public validators.
Each comparison also runs against a converted schema damaged on purpose, to show
that it notices. It runs with the unit tests; a failure prints the seed and the
document.

## Measured against league/openapi-psr7-validator

[`league/openapi-psr7-validator`][league] also checks PSR-7 messages against an
OpenAPI document. Here both libraries get the same documents and the same
response bodies, and each verdict is compared with the one the
[JSON Schema Test Suite][suite] expects.

<!-- correctness-league: versions -->

Measured on 2026-12-28 with Gesso 3.0.0-beta.8 and league/openapi-psr7-validator 0.24, on PHP 8.5.

<!-- /correctness-league -->

<!-- correctness-league: totals -->

| OpenAPI | Cases | Gesso correct | Gesso wrong | Gesso error | league correct | league wrong | league error |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 3.0 | 457 | 438 | 12 | 7 | 397 | 32 | 28 |
| 3.1 | 1,313 | 1,238 | 33 | 42 | 842 | 242 | 229 |

<!-- /correctness-league -->

- **Correct** is the verdict the suite expects.
- **Wrong** is the opposite verdict: a bad body accepted, or a good one rejected.
- **Error** is no verdict. league threw something other than its `InvalidBody`
  for a schema mismatch, or Gesso returned a failure that names no schema
  keyword, which is how it reports a schema it cannot use. An error never counts
  as a rejection.

[`correctness-league.json`](benchmarks/correctness-league.json) lists every case
that one of the two does not get right, with both outcomes.

league's [README][league-readme] names OpenAPI 3.0.x. Its parser also
[reads 3.1 documents][league-31], so both versions are measured.

### How the cases are run

- Each schema of the suite becomes one OpenAPI document. `GET /probe` has a `200`
  `application/json` response with the schema `#/components/schemas/Case`, and
  the `#` references inside the schema move there with it.
- Both libraries read the same file and the same body, through their public
  PSR-7 response API and with their default settings.
- The suite decides what is right, also where Gesso differs on purpose.
- OpenAPI 3.1 runs the `draft2020-12` files. OpenAPI 3.0 runs the `draft4` files,
  because its Schema Object builds on
  [draft 5, which kept the draft 4 meta-schemas][draft-5]. Only schemas that
  OpenAPI 3.0 allows are used.
- Rows with `optional/` are tests that the suite itself calls optional. Its
  optional `format` tests are left out.
- A schema that is left out is left out for both. That depends on the schema,
  never on a verdict; the reasons are [counted below](#left-out-for-both).
- Before it measures, the script checks that both libraries accept a good body
  and reject bad ones, also through a moved reference.
- The [script][harness] is public. If it treats a library unfairly, please
  [open an issue][issues].

### OpenAPI 3.0

<!-- correctness-league: 3.0 -->

| Suite file | Cases | Gesso correct / wrong / error | league correct / wrong / error |
| --- | ---: | ---: | ---: |
| `additionalProperties` | 7 | 7 / 0 / 0 | 7 / 0 / 0 |
| `allOf` | 20 | 20 / 0 / 0 | 20 / 0 / 0 |
| `anyOf` | 13 | 13 / 0 / 0 | 13 / 0 / 0 |
| `default` | 5 | 5 / 0 / 0 | 5 / 0 / 0 |
| `enum` | 45 | 45 / 0 / 0 | 40 / 5 / 0 |
| `format` | 36 | 36 / 0 / 0 | 36 / 0 / 0 |
| `items` | 7 | 7 / 0 / 0 | 3 / 0 / 4 |
| `maxItems` | 4 | 4 / 0 / 0 | 3 / 0 / 1 |
| `maxLength` | 5 | 5 / 0 / 0 | 4 / 0 / 1 |
| `maxProperties` | 8 | 8 / 0 / 0 | 5 / 1 / 2 |
| `maximum` | 14 | 14 / 0 / 0 | 12 / 0 / 2 |
| `minItems` | 4 | 4 / 0 / 0 | 3 / 0 / 1 |
| `minLength` | 5 | 5 / 0 / 0 | 4 / 0 / 1 |
| `minProperties` | 8 | 8 / 0 / 0 | 4 / 1 / 3 |
| `minimum` | 17 | 17 / 0 / 0 | 14 / 0 / 3 |
| `multipleOf` | 11 | 11 / 0 / 0 | 10 / 0 / 1 |
| `not` | 17 | 17 / 0 / 0 | 16 / 1 / 0 |
| `oneOf` | 21 | 21 / 0 / 0 | 21 / 0 / 0 |
| `pattern` | 9 | 9 / 0 / 0 | 4 / 0 / 5 |
| `properties` | 15 | 15 / 0 / 0 | 15 / 0 / 0 |
| `ref` | 8 | 8 / 0 / 0 | 8 / 0 / 0 |
| `required` | 17 | 17 / 0 / 0 | 11 / 2 / 4 |
| `type` | 43 | 43 / 0 / 0 | 42 / 1 / 0 |
| `uniqueItems` | 43 | 43 / 0 / 0 | 41 / 2 / 0 |
| `optional/bignum` | 9 | 9 / 0 / 0 | 7 / 2 / 0 |
| `optional/ecmascript-regex` | 57 | 39 / 11 / 7 | 41 / 16 / 0 |
| `optional/float-overflow` | 1 | 1 / 0 / 0 | 0 / 1 / 0 |
| `optional/non-bmp-regex` | 7 | 7 / 0 / 0 | 7 / 0 / 0 |
| `optional/zeroTerminatedFloats` | 1 | 0 / 1 / 0 | 1 / 0 / 0 |

<!-- /correctness-league -->

Where league differs from the suite:

- **Keywords without a `type`.** Most schemas of the suite state no `type`. When
  `maxLength` then meets a number, JSON Schema ignores the keyword and league
  throws `InvalidSchema`. The same goes for `items` without `type: array`. All
  errors in this table are of this kind, and stating the `type` avoids them.
- **`null` without a `type`.** It passes, whatever else the schema says.
- **Objects and arrays.** league reads both as PHP arrays. `[]` passes as
  `type: object`, and `required`, `minProperties` and `maxProperties` also apply
  to arrays.
- **Equality.** `enum` treats `0` and `0.0` as different, and `uniqueItems` treats
  two objects as different when their keys are in another order.
- **Large numbers.** One beyond PHP's integer range is not a `type: integer`.
- **Patterns**, as described next.

Where Gesso differs from the suite:

- **Patterns.** Both libraries hand them to PCRE. There `\d`, `\w` and `\s` follow
  Unicode, not ECMA-262, so `^\d$` accepts a Bengali digit. PCRE does not know
  `\p{Letter}`: Gesso refuses the schema, and league rejects every string. The
  short form `\p{L}` works in both.
- **`1.0` as an integer.** Gesso accepts it, as [OpenAPI 3.0.4][oas-304-types]
  says. The `draft4` test expects a rejection, as [OpenAPI 3.0.3][oas-303-types]
  does.

### OpenAPI 3.1

<!-- correctness-league: 3.1 -->

| Suite file | Cases | Gesso correct / wrong / error | league correct / wrong / error |
| --- | ---: | ---: | ---: |
| `additionalProperties` | 21 | 21 / 0 / 0 | 18 / 3 / 0 |
| `allOf` | 30 | 28 / 0 / 2 | 26 / 1 / 3 |
| `anyOf` | 18 | 18 / 0 / 0 | 15 / 0 / 3 |
| `boolean_schema` | 18 | 18 / 0 / 0 | 0 / 0 / 18 |
| `const` | 54 | 54 / 0 / 0 | 22 / 32 / 0 |
| `contains` | 21 | 21 / 0 / 0 | 10 / 7 / 4 |
| `content` | 18 | 18 / 0 / 0 | 18 / 0 / 0 |
| `default` | 7 | 7 / 0 / 0 | 7 / 0 / 0 |
| `dependentRequired` | 20 | 20 / 0 / 0 | 14 / 6 / 0 |
| `dependentSchemas` | 20 | 20 / 0 / 0 | 10 / 10 / 0 |
| `enum` | 51 | 45 / 0 / 6 | 40 / 6 / 5 |
| `exclusiveMaximum` | 4 | 4 / 0 / 0 | 2 / 2 / 0 |
| `exclusiveMinimum` | 4 | 4 / 0 / 0 | 2 / 2 / 0 |
| `format` | 133 | 114 / 19 / 0 | 133 / 0 / 0 |
| `if-then-else` | 30 | 30 / 0 / 0 | 20 / 10 / 0 |
| `infinite-loop-detection` | 2 | 2 / 0 / 0 | 0 / 0 / 2 |
| `items` | 29 | 29 / 0 / 0 | 3 / 0 / 26 |
| `maxContains` | 14 | 14 / 0 / 0 | 7 / 7 / 0 |
| `maxItems` | 6 | 6 / 0 / 0 | 3 / 0 / 3 |
| `maxLength` | 7 | 7 / 0 / 0 | 4 / 0 / 3 |
| `maxProperties` | 10 | 10 / 0 / 0 | 5 / 1 / 4 |
| `maximum` | 8 | 8 / 0 / 0 | 7 / 0 / 1 |
| `minContains` | 28 | 24 / 0 / 4 | 14 / 14 / 0 |
| `minItems` | 6 | 6 / 0 / 0 | 3 / 0 / 3 |
| `minLength` | 7 | 7 / 0 / 0 | 4 / 0 / 3 |
| `minProperties` | 10 | 10 / 0 / 0 | 4 / 1 / 5 |
| `minimum` | 11 | 11 / 0 / 0 | 9 / 0 / 2 |
| `multipleOf` | 11 | 11 / 0 / 0 | 10 / 0 / 1 |
| `not` | 40 | 40 / 0 / 0 | 19 / 1 / 20 |
| `oneOf` | 27 | 25 / 0 / 2 | 19 / 0 / 8 |
| `pattern` | 12 | 9 / 0 / 3 | 5 / 2 / 5 |
| `patternProperties` | 25 | 23 / 0 / 2 | 15 / 10 / 0 |
| `prefixItems` | 11 | 11 / 0 / 0 | 9 / 2 / 0 |
| `properties` | 28 | 28 / 0 / 0 | 21 / 3 / 4 |
| `propertyNames` | 22 | 22 / 0 / 0 | 17 / 5 / 0 |
| `ref` | 33 | 33 / 0 / 0 | 10 / 3 / 20 |
| `required` | 18 | 18 / 0 / 0 | 12 / 2 / 4 |
| `type` | 80 | 80 / 0 / 0 | 76 / 4 / 0 |
| `unevaluatedItems` | 69 | 69 / 0 / 0 | 31 / 23 / 15 |
| `unevaluatedProperties` | 127 | 127 / 0 / 0 | 49 / 35 / 43 |
| `uniqueItems` | 69 | 69 / 0 / 0 | 57 / 2 / 10 |
| `vocabulary` | 5 | 0 / 0 / 5 | 2 / 0 / 3 |
| `optional/bignum` | 9 | 9 / 0 / 0 | 5 / 4 / 0 |
| `optional/dependencies-compatibility` | 36 | 36 / 0 / 0 | 22 / 14 / 0 |
| `optional/ecmascript-regex` | 74 | 46 / 14 / 14 | 49 / 25 / 0 |
| `optional/float-overflow` | 1 | 1 / 0 / 0 | 0 / 1 / 0 |
| `optional/format-assertion` | 4 | 0 / 0 / 4 | 2 / 2 / 0 |
| `optional/no-schema` | 3 | 3 / 0 / 0 | 2 / 0 / 1 |
| `optional/non-bmp-regex` | 12 | 12 / 0 / 0 | 10 / 2 / 0 |
| `optional/refOfUnknownKeyword` | 10 | 10 / 0 / 0 | 0 / 0 / 10 |

<!-- /correctness-league -->

Where league differs from the suite, besides the points above:

- **Keywords it does not check**: `const`, `contains`, `dependentRequired`,
  `dependentSchemas`, `dependencies`, `if` / `then` / `else`, `maxContains`,
  `minContains`, `patternProperties`, `prefixItems`, `propertyNames`,
  `unevaluatedItems`, `unevaluatedProperties`, and `exclusiveMinimum` and
  `exclusiveMaximum` when they hold a number.
- **`true` or `false` as a schema**, in `properties`, `items`, `allOf` and so on.
  The document does not load. `additionalProperties: false` does load, but is
  only checked when the schema also has `properties`.
- **References.** A `$ref` into `$defs` is an error; one to `components.schemas`
  works. Keywords next to a `$ref` are ignored, and a `$ref` inside `enum` is
  followed.
- **Types.** `type: "null"` rejects `null`, `1.0` is not an integer, and `{}`
  passes as `type: array`.
- **`format`** is checked only next to a `type`.
- **Decimal counts** such as `maxLength: 2.0` end in a `TypeError`.

Where Gesso differs from the suite, besides patterns:

- **`format`.** Gesso checks it. In JSON Schema 2020-12 it is an annotation by
  default, and that is what the suite expects.
- **A custom `$schema`.** Gesso refuses a dialect it does not know
  ([supported features](supported-features.md#openapi-30-31-and-32)).
- **Schemas that contradict themselves.** Gesso refuses `enum: []`, a
  `minContains` above `maxContains`, `allOf` with a `false` branch and `oneOf`
  with two `true` branches. The suite expects it to reject the body instead.

### Where league is right and Gesso is not

<!-- correctness-league: only-league -->

| OpenAPI | Suite file | Groups | Cases |
| --- | --- | --- | ---: |
| 3.0 | `optional/ecmascript-regex` | patterns always use unicode semantics with pattern; pattern with non-ASCII digits | 2 |
| 3.0 | `optional/zeroTerminatedFloats` | some languages do not distinguish between different types of numeric value | 1 |
| 3.1 | `format` | email format; idn-email format; regex format; ipv4 format; ipv6 format; idn-hostname format; hostname format; date format; date-time format; time format; json-pointer format; relative-json-pointer format; iri format; iri-reference format; uri format; uri-reference format; uri-template format; uuid format; duration format | 19 |
| 3.1 | `pattern` | pattern with Unicode property escape requires unicode mode | 1 |
| 3.1 | `patternProperties` | patternProperties with Unicode property escape | 2 |
| 3.1 | `vocabulary` | ignore unrecognized optional vocabulary | 2 |
| 3.1 | `optional/ecmascript-regex` | patterns always use unicode semantics with pattern; pattern with non-ASCII digits; patterns always use unicode semantics with patternProperties; patternProperties with non-ASCII digits | 7 |
| 3.1 | `optional/format-assertion` | schema that uses custom metaschema with format-assertion: false; schema that uses custom metaschema with format-assertion: true | 2 |

<!-- /correctness-league -->

- `format`: league does not check it here, because these schemas state no `type`.
- The pattern groups: league rejects every string for a `pattern` it cannot
  compile and accepts every property for `patternProperties`, so it is right
  where the suite expects just that.
- `1.0` and the custom `$schema`: as described above.

### Left out for both

The first reason that applies is counted.

<!-- correctness-league: excluded -->

| Reason | OpenAPI 3.0 | OpenAPI 3.1 |
| --- | ---: | ---: |
| `$anchor` or `$dynamicRef` | 0 | 12 |
| `$id` together with a `$ref` | 0 | 111 |
| not in OpenAPI 3.0: `$comment` | 4 | 0 |
| not in OpenAPI 3.0: `additionalItems` | 26 | 0 |
| not in OpenAPI 3.0: `default` of another type | 2 | 0 |
| not in OpenAPI 3.0: `definitions` | 32 | 0 |
| not in OpenAPI 3.0: `dependencies` | 29 | 0 |
| not in OpenAPI 3.0: `id` | 21 | 0 |
| not in OpenAPI 3.0: `items` as a list | 26 | 0 |
| not in OpenAPI 3.0: `patternProperties` | 56 | 0 |
| not in OpenAPI 3.0: `type: array` without `items` | 7 | 0 |
| not in OpenAPI 3.0: `type: null` | 24 | 0 |
| not in OpenAPI 3.0: `type` as a list | 22 | 0 |
| optional format | 215 | 706 |
| remote `$ref` | 12 | 25 |

<!-- /correctness-league -->

### Repeating the measurement

```bash
composer install
composer install --working-dir=benchmarks/correctness
php benchmarks/correctness/run.php
```

This rewrites the tables of this section and the JSON file. A workflow does the
same every quarter and fails when the committed result is out of date.

### Other libraries

- `osteel/openapi-httpfoundation-testing` v0.15 ([`composer.json`][osteel]) and
  `kirschbaum-development/laravel-openapi-validator` 3.0.0
  ([`composer.json`][kirschbaum]) leave the validation to
  `league/openapi-psr7-validator`, so they are not run separately.
- [`hotmeteor/spectator`][spectator] v3.0.4 has no PSR-7 API, so it is not
  measured.

## Running it

```bash
composer install   # fetches both pinned corpora into vendor/
vendor/bin/phpunit tests/Integration/Conformance
```

Both corpora are normal dev dependencies, declared as inline `repositories`
entries in `composer.json` because neither is published to Packagist and
neither carries usable upstream tags. `composer.lock` is not committed for a
library, so `composer.json` is the pin.

## Updating a pinned corpus

1. Bump `dist.url`, `dist.reference`, and `source.reference` in the
   `composer.json` repository entry to the new commit SHA, and bump the
   package `version` (Composer will not refresh a package repository unless the
   version changes).
2. `composer update json-schema-org/json-schema-test-suite` or
   `composer update oai/learn.openapis.org`.
3. Run the test. It will report the new counts and anything that moved.
4. Update `corpus.commit` and the moved entries in the corresponding baseline,
   and update the tables above.
5. For the JSON Schema Test Suite, also
   [repeat the measurement against league](#repeating-the-measurement).

For the conversion delta, every entry must cite a key in the baseline's
`reasons` map. A delta citing an unknown reason, or a published reason no
longer cited by anything, fails a second assertion, so an unexplained
regression cannot be papered over by regenerating the file.

If a newly added JSON Schema group triggers the same unbounded opis recursion,
the test process will die with a fatal error rather than fail cleanly. Add the
group to `EXCLUDED_GROUPS` in the test and to `excluded_groups` in the baseline.

A newly added OpenAPI example document simply appears as an extra entry, and a
removed one as a missing entry; both fail until the baseline records the change.

[suite]: https://github.com/json-schema-org/JSON-Schema-Test-Suite
[learn]: https://github.com/OAI/learn.openapis.org
[opis]: https://opis.io/json-schema
[bowtie]: https://bowtie.report
[league]: https://github.com/thephpleague/openapi-psr7-validator/tree/0.24
[league-readme]: https://github.com/thephpleague/openapi-psr7-validator/tree/0.24#openapi-psr-7-message-http-requestresponse-validator
[league-31]: https://github.com/thephpleague/openapi-psr7-validator/pull/185
[draft-5]: https://json-schema.org/specification-links#draft-5
[harness]: https://github.com/studio-design/gesso/blob/main/benchmarks/correctness/run.php
[issues]: https://github.com/studio-design/gesso/issues
[oas-303-types]: https://spec.openapis.org/oas/v3.0.3.html#data-types
[oas-304-types]: https://spec.openapis.org/oas/v3.0.4.html#data-types
[osteel]: https://github.com/osteel/openapi-httpfoundation-testing/blob/v0.15/composer.json
[kirschbaum]: https://github.com/kirschbaum-development/laravel-openapi-validator/blob/3.0.0/composer.json
[spectator]: https://github.com/hotmeteor/spectator/tree/v3.0.4
