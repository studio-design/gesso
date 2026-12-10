# Design: shipping Arazzo workflow support in the v3 line (2026-12-10)

Basis: `origin/main` at `733dd654`, `origin/archive/arazzo` at `464400a1`, #874, #430, ADR 0002, ADR 0007. Nothing was run for this note; the "44 of 103 tests error, 7 PHPStan errors" figures are quoted from #430 and not reproduced. The 28 / 9 / 19 import counts were re-checked against `tests/fixtures/compatibility/v2-public-api.json`.

## Summary

1. **"Ship in v3" means `studio-design/gesso-arazzo` 0.1.0, released alongside core 3.1.0**, the first minor after GA. It does not go into 3.0 GA.
2. **A separate Composer package in its own repository**, namespace `Studio\Gesso\Arazzo\`. Only one of #430's three reasons survives re-validation: the compatibility promise.
3. **The seam is public core API only.** Of the 19 non-public symbols the runner imports: 8 are promoted (9 baseline entries with the `RuntimeExpressionFailure` enum), 7 move into the Arazzo package, 4 are replaced. One loader method is added.
4. **No core API has to land before 3.0 GA.** Every addition is additive, so it is a minor change.
5. **MVP is the archive's subset plus acceptance of `arazzo: 1.0.x`**, with no framework adapters. Reuse the archive; do not rewrite.
6. **Ten PRs**: one docs PR now, four core PRs for 3.1.0, five in the new repository.

## 1. What "ship in v3" means

**Standard practice:** a feature that misses a major's scope cut ships in the next minor. ADR 0007 says this directly: an item not ready when the gates hold "moves to v3.1 (additive) or v4.0 (breaking); it does not extend the window" (`docs/adr/0007-v3-scope-and-release-window.md:108`).

**Recommendation:** follow it. Arazzo ships during the v3 line as a 0.x package requiring core `^3.1`.

Why not 3.0 GA:

- #874 has 22 of 62 sub-issues done. The 2026-12-07 amendment fixed 3.0's scope and order (`0007:174`).
- beta.5 rewrites what the runner sits on. #896 (`SpecRepository`) moves the loader's configuration, including `remoteSpecs`, and it is still open. Two of the three drift causes in #430 are loader and URI-builder methods.
- After beta.7 "only fixes merge" (`docs/research/2026-12-07-v3-consolidated-design.md:507`).

What putting Arazzo into GA would require:

- Reversing ADR 0007 rule 5 (`0007:83`) and its Acceptance entry, or adding the package release as a GA gate.
- New sub-issues in beta.6, after #896.
- If in-core: 18 Arazzo classes in the public-API baseline for all of v3, and Arazzo failure text inside the beta.7 output freeze.

**Faster variant, if Arazzo must be installable on GA day:** add the core seam PRs K1, K2 and K4 below to beta.6. They are additive and gate nothing. K3 cannot join them without a cost: it depends on #896 (B7), and the consolidated design lets B7 slip to 3.1 because "nothing in beta.6 depends on either" (`docs/research/2026-12-07-v3-consolidated-design.md:523`). Putting K3 in beta.6 removes that escape. The price is three or four more PRs before GA, and a public API frozen before its only consumer has been ported against a release. Not recommended, but it is the only change #874 would need. In the default plan too, if B7 slips, K3 follows it within 3.1.

## 2. Package boundary

**Standard practice** splits two ways:

- A satellite that uses only its host's public API lives in its own repository with its own version (Pest plugins, PHPStan extensions).
- Monorepo with lockstep versions is for packages released together. Redocly's Arazzo runner is this: `@redocly/respect-core` 2.89.0 pins `@redocly/openapi-core` to exactly 2.89.0, and `@redocly/cli` pins both (`packages/respect-core/package.json` and `packages/cli/package.json` in https://github.com/Redocly/redocly-cli).

| Tool | How Arazzo ships | Source |
| --- | --- | --- |
| Spectral | Lint ruleset inside the core rulesets package (`packages/rulesets/src/arazzo`) | https://github.com/stoplightio/spectral |
| Speakeasy | Inside the main CLI (`speakeasy test`), Beta; `simple` criteria with `==` and `!=` only | https://www.speakeasy.com/docs/sdks/sdk-contract-testing/custom-contract-tests |
| Schemathesis | No Arazzo; stateful testing uses OpenAPI Links, in core | https://schemathesis.readthedocs.io/en/stable/guides/stateful-testing/ |
| Itarazzo (Java) | Separate library with a JUnit 5 extension, 0.1.0 | https://github.com/leidenheit/itarazzo-library |
| Redocly Respect | Separate package, lockstep with core; "No support for XPath" | https://redocly.com/docs/respect |

**Recommendation:** a separate package in its own repository, `studio-design/gesso-arazzo`. This differs from Redocly's lockstep model on purpose: lockstep would give the runner a 3.x version number and with it the promise it is meant to avoid.

Re-validation of #430's reasons:

| Reason in #430 | Verdict | What breaks without a separate package |
| --- | --- | --- |
| AsyncAPI and later protocols need transport dependencies | **Dropped** | Nothing. The runner dispatches through a caller-owned callback, and core already keeps optional packages in `suggest`. The real issue is scope: AsyncAPI is a second spec family, and core is defined as OpenAPI validation (`AGENTS.md:10`). |
| Demand is thin | **Dropped as a reason to separate** | Nothing. Packagist still shows one real match, `hskrasek/arazzo-parser` with 2 downloads. Thin demand argues for the cheapest packaging and a small MVP (section 4). |
| Compatibility promise | **Holds, and is sufficient alone** | Everything not `@internal` is covered by SemVer for the whole major (`docs/versioning.md:15`), and there is no experimental tier. A partial runner in core would be frozen for v3 while the spec moves: 1.1.0 renamed the Criterion Expression Type Object and lists gRPC, GraphQL, SOAP, MCP and A2A next (https://www.openapis.org/blog/2026/05/19/announcing-arazzo-specification-1-1/). A 0.x package may change freely. |
| Nothing in core consumes the runner | **Holds** (enabling condition) | `git grep Arazzo origin/main -- src` finds only comments in the runtime-expression files. |

Why not a monorepo split: once the seam is public API (section 3), core's own baseline test guards it, so atomic cross-package PRs buy little. A monorepo would add split tooling, a second release-please component and changes to core's package-archive checks during the GA crunch. The cost of a separate repository is that a seam change takes two PRs, core first.

## 3. The seam

**Standard practice:** a satellite depends on public API only. ADR 0002's amendment left two options open: public API, or pinning the core to one minor (`docs/adr/0002-arazzo-workflow-execution.md:290`).

**Recommendation:** public API. Pinning does not work here: `@internal` code may change in any release, so the pin would have to be exact, and a thin-demand package would then block every core upgrade for its users.

The runner imports 28 core symbols (`git grep '^use Studio\\Gesso\\' origin/archive/arazzo -- src/Arazzo`); 9 are public, 19 are not.

### The 9 public symbols

`DecodedBody`, `OpenApiRequestValidator`, `OpenApiResponseValidator`, `OpenApiValidationResult`, `OpenApiValidationOutcome`, `OpenApiSpecLoader` (`load`, `getBasePath`), `StrictRequiredTracker`, `InvalidOpenApiSpecException`, `SpecFileNotFoundException`.

Effect of 3.0 on them:

- #892 types the body parameter as `DecodedBody`. The runner already passes one (`origin/archive/arazzo:src/Arazzo/ArazzoWorkflowExecution.php:326-337`).
- #882 (closed) made the tracker argument optional, so the `StrictRequiredTracker::current()` call and its import go away.
- #896 keeps every public loader static.
- #864 (`RunState`) and the shared evaluators do not touch the seam. The runner records coverage only through the validators.

### The 19 non-public symbols

Rule: **promote** core policy that must not diverge between the runner and the validators or Links; **move** pure spec-defined helpers, copying only the methods the runner calls; **replace** where a dependency's public API already does the job.

| Symbol | Used for | Decision |
| --- | --- | --- |
| `Internal\RuntimeExpression` | parse, `isExpression`, `parseEmbedded` | Promote |
| `Internal\RuntimeExpressionEvaluator` | `evaluate`, `evaluateValue` | Promote |
| `Internal\RuntimeExpressionContext` | evaluation context | Promote |
| `Internal\RuntimeExpressionException` | failure type | Promote, with the `RuntimeExpressionFailure` enum it exposes |
| `Internal\RuntimeExpressionFamily` | preflight family checks | Promote |
| `Internal\ObservedResponse` | normalising the dispatch result; member of the context | Promote |
| `Internal\OperationIndex` | `operationId` and `operationPath` lookup | Promote |
| `Internal\CurlCommandFormatter` | replayable curl with secret redaction | Promote `format()` only |
| `Internal\RequestUriBuilder` | path and query serialisation | Move (take the archive's copy, which still has `openApiQuery`) |
| `Internal\SpecDocumentDecoder` | JSON and YAML decoding | Move (`json_decode` plus optional `symfony/yaml`). The runner passes `['payload']` as verbatim keys (`origin/archive/arazzo:src/Arazzo/ArazzoDescription.php:90-91`), so `payload` values keep their decoded `stdClass`/list shape; the copy must keep that |
| `Spec\OpenApiRefResolver` | `normaliseDotSegments`, `resolveRelativeUrl`, `unescapePointerSegment` | Move (RFC 3986 and RFC 6901 helpers) |
| `Validation\Request\ParameterCollector` | merging path-item and operation parameters | Move |
| `Validation\Support\HeaderNormalizer` | lower-casing header names | Move (inline) |
| `Validation\Support\ContentTypeMatcher` | JSON media-type test | Move (only the methods used; the file is 222 lines) |
| `Internal\SpecPath` | base-path containment | Move. The package keeps its own realpath, containment and extension checks, because its tests assert distinct reasons (`SourceOutsideBasePath`, `AmbiguousSourceFile`, `SourceNotConfigured`, …) that one `null` from `specNameFor()` cannot carry |
| `Validation\Support\SchemaValidatorRunner` | validating workflow `inputs` | Replace with `opis/json-schema` directly |
| `Validation\Support\ObjectConverter` | same call | Replace (same) |
| `Validation\Support\ValidationPolicyDefaults` | `maxErrors()` for the same call | Replace (own constant) |
| `Spec\OpenApiSchemaDialect` | the 2020-12 URI | Replace with the literal |

Why these choices hold up:

- **The promoted classes are stable.** Between the archive and `origin/main` (156 commits), the evaluator, `OperationIndex` and `ObservedResponse` changed only in docblock lines that #656 reworded. `CurlCommandFormatter::format()` kept its signature.
- **Promotion keeps one evaluator**, as ADR 0002 decided. The core evaluator handles only `$url`, `$method`, `$statusCode`, `$request`, `$response`, `$inputs` and `$steps` (`src/Internal/RuntimeExpressionEvaluator.php:48-59`). The other families (`$workflows`, `$components`, `$outputs`, `$message`, `$sourceDescriptions`, `$self`) stay in the package: `RuntimeExpression::parse()` exposes the family, and the package handles those before delegating.
- **The helpers that drifted most are the ones avoided.** `SchemaValidatorRunner` changed by +395/−248 lines and `RequestUriBuilder` was rewritten in #956. Neither is promoted.
- **`ExploredCase` is not reused as the step request.** Its `HttpMethod` has six cases and no HEAD, OPTIONS or TRACE (`src/HttpMethod.php:12-17`), and widening it was rejected (`2026-12-07-v3-consolidated-design.md:123`).

### One new core method

`OpenApiSpecLoader::specNameFor(string $pathOrUrl): ?string` returns the spec name that `load()` would use for a local file or a configured `remoteSpecs` URL, or `null`.

- It replaces the three methods #656 removed (`resolvedSpecFile`, `remoteSpecNameForUrl`, `isRemoteSpecName`). The failure reasons of `origin/archive/arazzo:src/Arazzo/ArazzoSourceResolver.php:83-146` stay in the package (see `SpecPath` above); `specNameFor()` only maps an accepted source to the name `load()` uses.
- It is the only seam item the 3.0 restructuring changes. It must be written after #896, against `SpecRepository`.

### Core API before GA

None is required. Adding public classes and methods is a minor change, and moving a class out of `Internal\` is free at any time (`docs/versioning.md:295`).

PHPStan's `@internal` rules use the root namespace as the boundary (`docs/versioning.md:304`), so a package under `Studio\` would not be flagged for importing core internals (inferred; not run). The port PR therefore adds a test that fails on any imported core symbol marked `@internal`.

## 4. MVP scope

**Standard practice:** runners ship a declared subset. Speakeasy supports `simple` criteria with two operators; Respect has no XPath.

**0.1.0 is the archive's subset plus one addition.** In (already implemented, `origin/archive/arazzo:docs/arazzo.md`, "Supported subset"):

- Synchronous OpenAPI steps by `operationId` or `operationPath`; multiple sources.
- Parameters in path, query, header and cookie; JSON request bodies.
- `simple` criteria; step and workflow `outputs`; `inputs` validated as JSON Schema 2020-12.
- `end` and `goto` actions on success and failure.
- `components.parameters`, `successActions`, `failureActions`.
- `$self` base URI; local sources; remote sources only when already configured under `remoteSpecs`.
- Everything else fails preflight before any request is sent.

Added: **accept `arazzo: 1.0.x`.** The archive accepts only 1.1.x (`origin/archive/arazzo:src/Arazzo/ArazzoDescription.php:165`), and all six official 1.0.0 examples declare `1.0.0`. Unverified: that no 1.0-to-1.1 difference beyond the announcement's list affects the supported subset; that check is part of the PR.

Out of 0.1.0, in the order the official examples need them:

1. `$ref` to `components.inputs` (pet-coupons).
2. `regex` criteria.
3. `application/x-www-form-urlencoded` bodies (oauth, FAPI-PAR).
4. `workflowId` steps with `$workflows` and `$outputs` (oauth, pet-coupons).
5. `jsonpath` criteria (bnpl, oauth), after a dependency review.
6. `retry`, `dependsOn`, `timeout`, Selector Objects.

AsyncAPI has no plan until someone asks; it needs an AsyncAPI loader and message validator that do not exist here.

**Test-framework integrations: none in 0.1.0.** The runner returns a result; PHPUnit use is `assertTrue($result->isSuccessful(), $result->failureMessage())`. Laravel, Symfony and PSR-18 get documented dispatch closures, each run in CI as an example test. Add a Laravel trait when a user asks.

**Reuse, not rewrite.** The archive has 3,050 source lines and about 70 call sites that touch core; roughly 45 are namespace-only changes for the promoted classes, the loader sites collapse into `specNameFor()`, and about 300 lines of helpers are copied in. All three drift causes in #430 are removed by the seam decisions.

## 5. Versioning, constraint, docs, CI

- **Version:** 0.x, starting at 0.1.0. Move to 1.0 when every official 1.0.0 example has a "runs" verdict and one outside project uses the package.
- **Constraints:** `studio-design/gesso: ^3.1`, `opis/json-schema: ^2.6.2` (same as core), `php: ^8.3`. `symfony/yaml` stays in `suggest`.
- **Docs:** the guide lives in the package repository, seeded from the archived `docs/arazzo.md`. Core gets one link after 0.1.0 exists. Core's `docs/versioning.md` lists only the promoted symbols.
- **CI:**
  - PHP 8.3 to 8.6, lowest and latest core, PHPStan level 6 and the same CS config.
  - A nightly job against core `dev-main`, to catch drift before a core release.
  - The no-`@internal`-import test.
  - A conformance lane over the official example documents (the six Arazzo documents in `examples/1.0.0` of https://github.com/OAI/Arazzo-Specification, Apache-2.0, all `arazzo: 1.0.0`; `examples/1.1.0` holds only an AsyncAPI document; there is no official test suite), pinned by commit SHA like core's corpora (`docs/conformance.md`), with a committed per-document verdict baseline.

## 6. Work breakdown

One PR each. None is a #874 sub-issue or a GA gate.

**Core, any time (docs only)**

| # | Item | Acceptance |
| --- | --- | --- |
| K0 | ADR 0002 amendment recording this design; #430 re-scoped to the package | Docs lint |

**Core, after 3.0.0 GA, for 3.1.0**

| # | Item | Depends on | Acceptance |
| --- | --- | --- | --- |
| K1 | Move the six runtime-expression classes and `ObservedResponse` to a public namespace | — | Baseline gains exactly these; Links tests unmodified |
| K2 | Public operation index (`build`, `find`, `findByPointer`) | — | Baseline gains one class; `LinkFollower` unchanged in behaviour |
| K3 | `OpenApiSpecLoader::specNameFor()` | #896 | Cases ported from the archive's `ArazzoSourceResolverTest` |
| K4 | Public `format()` on the curl formatter | — | Existing formatter tests unmodified |

Namespace and class names for K1, K2 and K4 are still open and are decided in those PRs: ADR 0005 "decides no PHP symbol name" (`docs/adr/0005-v3-configuration-and-cli-naming.md:299`). K1's baseline also gains the `RuntimeExpressionFailure` enum, so K1, K2 and K4 add 9 entries in all.

**New repository `studio-design/gesso-arazzo`**

| # | Item | Depends on | Acceptance |
| --- | --- | --- | --- |
| Z1 | Bootstrap: `composer.json`, CI, release-please at 0.x, archive tree imported from `464400a1` | — | CI runs; tests may be red |
| Z2 | Port to the public seam; helpers moved in; `inputs` validated through opis; no-internal-import test | K1–K4 on `dev-main` | The 103 archived tests pass; zero `@internal` imports |
| Z3 | Accept `arazzo: 1.0.x` | Z2 | 1.0 fixtures; the version-2 rejection test unchanged |
| Z4 | Conformance lane and baseline | Z3 | A verdict for all six official 1.0.0 documents |
| Z5 | Guide plus Laravel, Symfony and PSR-18 dispatch examples run as tests | Z2 | Examples green |

Release 0.1.0 after core 3.1.0 is tagged, then add the link from core's docs.

## Not verified

- The 44/103 and 7-error figures (from #430; not re-run).
- Arazzo 1.0 versus 1.1 differences beyond the announcement.
- The location of an official Arazzo 1.1 JSON Schema.
- Whether Respect supports AsyncAPI steps.
