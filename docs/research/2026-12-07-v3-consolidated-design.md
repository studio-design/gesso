# v3 research: consolidated 3.0 design — scope, removals, internal architecture, agent loop (2026-12-07)

Inputs: `main` at `7bb9bc5` and `origin/2.x` at `7f34496`; a market and codebase survey made on 2026-12-07 (the facts this note relies on are listed in §1); four design reviews; ADR 0004, 0005, 0007; `docs/versioning.md`; the owner's decisions of 2026-12-07. Tracking issue: #874. It replaces the beta.4 and GA rows of [the 2026-11-15 work order](2026-11-15-v3-scope-and-order.md).

Paths are relative to the repository root. No test or benchmark was run for this note. Reproductions quoted from a review are marked as the review's.

## Summary

1. **Order of work:** 2.12.0 (deprecations) → beta.4 (bugs, verdicts, compatibility) → beta.5 (removals and internal restructuring) → beta.6 (the additive checks) → beta.7 (output freeze) → GA.
2. **Four public removals in 3.0**, each announced in a tagged 2.12.0 first:
   - `OpenApiValidationResult::failure()` without issues;
   - bare (non-`DecodedBody`) bodies passed to the validators;
   - four static coverage-tracker methods;
   - the two Pest expectation names.
3. **2.12.0 has its own correctness conditions.** The library, its stub generator, its examples and its docs must not use what they deprecate. The end-of-run deprecation count must survive PHPUnit's static backup, or a suite can read "nothing left to migrate" when that is false.
4. **Internal restructuring, by lifetime:** a `RunState` holder for run observations, a `SpecRepository` behind `OpenApiSpecLoader`, shared evaluator tails, one coverage-target predicate. The config round trip is left as it is.
5. **Agent loop:** code, location and reason first in the agent text; stdout left to the runner under `phpunit --json`, including when a gate fails; `gesso suggest` carries fix applicability; one skill.
6. **GA gates:** ADR 0007's existing gates plus green lanes on PHPUnit 12–13, Pest 4–5 and PHP 8.3–8.6.

## Decisions

| # | Decision | Source |
| --- | --- | --- |
| D1 | The additive checks that the 2026-11-15 work order put in beta.4 ship in 3.0, after the internal restructuring. GA waits for them | Owner, 2026-12-07 |
| D2 | OAS 3.2 cookie `explode: false` on arrays and objects is a spec error in doctor and at runtime | Owner |
| D3 | Cut 2.12.0 with deprecations, then remove in 3.0: `failure()` without issues, non-`DecodedBody` bodies, the static tracker facade methods, the old Pest expectation names | Owner |
| D4 | #784 is folded into #783: `gesso suggest` carries applicability. No `doctor --fix` | Owner |
| D5 | Strict recording without the extension stays **on** | Design choice. The removal takes static methods, not the `current()` slots. `StrictRequiredAsserter::detectAll()` (`src/Validation/Strict/StrictRequiredAsserter.php:99,176`) still reads the current tracker, and turning recording off would silently empty it |
| D6 | Green Pest 4 and 5 and PHP 8.3–8.6 lanes are GA gates | Owner |
| — | Internal restructuring is done in 3.0 | Owner; ADR 0007 rule 5 is amended (§9) |
| — | `OpenApiCoverageTracker::current()` becomes a documented public accessor, on 2.x in 2.12.0 and on `main` in beta.4 | Design choice, following the 2.7.0 precedent: `hasAnyCoverage()` was replaced by `OpenApiCoverageTracker::current()->hasAnyCoverageOn()` (`UPGRADING.md:458-467,587`) |
| — | `DecodedBody::fromLegacy()` stays public | Design choice. It is the one call that evaluates its argument once, keeps an existing envelope and maps `null` to "absent", which is what a mechanical migration needs |
| — | The config string round trip is not restructured | Design choice; reason in §5.6 |

## Work already in flight

On 2026-12-07 the `v3.0 beta.3 — coverage and sidecar formats` milestone is being finished
separately and is not changed by this note. It carries three items this design also needs:

- #858 (violation-baseline hits under static backup) through #866. Item A3 is done there.
- #857 (`array` and `property` schema-branch kinds) through #870. `enum` and `oneOf` / `anyOf`
  moved to #867, and more judged locations to #869; both are beta.6 items here.
- #777 (a JSON Schema per JSON document) through #873. The published schemas accept unknown
  properties, so every later item that adds a JSON field updates the matching schema in its own PR.

The design's milestones are therefore numbered from beta.4. Issues filed during that work are
placed as follows: #864 (coverage trackers under static backup) is item B6; #863, #868, #871 and
#872 are beta.4 bugs; #865 (process-isolated tests on PHPUnit 13.4+) is a beta.6 addition.

## Review response (design review 3)

| # | Finding | Result | Evidence and change |
| --- | --- | --- | --- |
| 1 | Without the extension, a class first loaded inside a test is treated differently by static backup: a `null`-default slot is not restored, while today's `[]`-default properties are reset | **Accepted** (reproduction is the review's) | `src/Internal/Deprecations.php:62` and `src/Spec/OpenApiSpecLoader.php:59` default to `[]`; the new slots default to `null`. Part of the named fixes F2 and F5 (§6). The characterization step tests both "first loaded in this test" and "already loaded". |
| 2 | Keeping helper bodies while re-keying their input breaks output-path diagnostics | **Accepted, and it ends the step** | The helper indexes `ConfigurationBridge::PHPUNIT[$name][0]` and passes `$name` to the step summary and the exception (`src/PHPUnit/OpenApiCoverageExtension.php:1002,1010,1018-1020`). The config translation is rejected (§5.6). |
| 3 | F3 cannot coexist with two merge tests asserting the loader's prefixes after `run()`; merging identical literals lowers a prefix total | **Accepted** | `tests/Unit/Coverage/CoverageMergeCommandTest.php:1108,3211`. `coverage:merge` is excluded from `using()`. The fixture policy (§7) allows a total to fall when identical literals are merged. |
| 4 | The sequential strict-required gate reads `current()`; the sidecar reads the pinned tracker | **Accepted** | `src/PHPUnit/CoverageReportSubscriber.php:163,349,631`. The tracker argument defaults to `current()`; the sequential gate keeps the default, merge passes its tracker. |
| 5 | `reset()` also clears the YAML test override | **Accepted, refined by review 4 #7** | `src/Spec/OpenApiSpecLoader.php:399`. See §5.4. |
| 6 | 19 properties move, not 21 | **Accepted** | Loader 10 + tracker slots 7 + deprecation arrays 2 = 19; two slots are added; 60 − 19 + 2 = 43. |

## Review response (design review 4)

| # | Finding | Result | Evidence and change |
| --- | --- | --- | --- |
| 1 | On 2.x, static backup erases the deprecation counts, so the end-of-run line and the sidecar half can read "none left" | **Accepted** (reproduction is the review's) | `origin/2.x:src/Internal/Deprecations.php:62-65` are plain static arrays. New item V0 keeps them in an unserializable holder on 2.x. V5's release condition includes a static-backup fixture suite. |
| 2 | The proposed ternary evaluates the body expression twice and re-wraps an existing envelope | **Accepted** | `array_shift($xs)` would be consumed twice; a variable holding `DecodedBody::absent()` would become a *present* body. The Rector rule now emits `DecodedBody::fromLegacy($x)` for any non-literal: one evaluation, envelope kept (`src/DecodedBody.php:115-122`). `fromLegacy()` is therefore not removed. Fixtures cover named arguments and a second run of the rule. |
| 3 | The library and its generated code would trip their own notices | **Accepted** | 2.x's Symfony fake calls `failure([$decodeError])` (`origin/2.x:src/Symfony/OpenApiHttpFake.php:94`). Both 2.x validators call `fromLegacy()` unconditionally (`OpenApiRequestValidator.php:196`, `OpenApiResponseValidator.php:173`). The stub renderer emits a bare body and the old Pest name (`origin/2.x:src/Stubs/StubRenderer.php:569,916`; `main` `:571,924`). V1, V2 and V4 now fix these in the same PR as the notice, and generated tests are run. |
| 4 | X3 missed one call site; a rewritten callable binds the tracker too early; `current()` must be public when 2.12 recommends it | **Accepted** | `src/Laravel/ValidatesOpenApiSchema.php:1248` calls the static `recordAttributeSkip()`. The Rector rule emits a closure for callables so the tracker is resolved at call time. The `@internal` tag comes off `current()` in V3 on 2.x (`origin/2.x:src/Coverage/OpenApiCoverageTracker.php:145`) and in beta.4 on `main`. |
| 5 | An explicit `unknown` issue is not the same as a synthesised one; a *static only* row cannot enter the JSON ledger | **Accepted** | `tests/Unit/Internal/FailureCatalogueTest.php:62-64` freezes `unknown → GSO001`. X1 now ends only the synthesis. The `unknown` category and its code stay. No *static only* row is needed. |
| 6 | A name-only Pest rule rewrites same-named methods elsewhere; the plugin picks its Laravel bridge by comparing against the old name; examples and docs still use removed surfaces | **Accepted** | `src/Pest/Expectations.php:147`; `examples/core/tests/PetContractTest.php:25`; `examples/pest/tests/TestCase.php:47,65`; `examples/pest/tests/Feature/PetsContractTest.php:55,57`; `docs/api-reference.md:35,57,415`; `docs/quickstarts/pest.md:35`. The rule is limited to calls chained from `expect(...)`. The bridge selection, the examples and the docs are updated in the same PRs. |
| 7 | `gesso:routes` inherits the YAML override today; clearing it there changes behaviour | **Accepted** | `src/Laravel/Commands/OpenApiRoutesCommand.php:76` only calls `configure()`. `using()` leaves the override alone by default; the commands that call `reset()` today ask for it to be cleared. |
| 8 | The old behaviour must be captured before the fixes that use it; a failing gate exits before PHPUnit writes its JSON | **Accepted** | Gates call `exit(1)` inside `ExecutionFinished` (`CoverageReportSubscriber.php:534,989-1000`). A1 now precedes the items that depend on it. A9 defers the failing exit until after PHPUnit has written its document. |

## 1. Verified facts this design rests on

| Fact | Evidence |
| --- | --- |
| 2.x can carry every notice | `Deprecations::notice($id, $subject, $replacement, $removedIn)` on `origin/2.x`; its ledger holds 82 entries (`tests/fixtures/compatibility/v2-deprecations.json`), each matched to a notice id in `src/` by `DeprecationRegistryTest` |
| 2.x already has every replacement | `failure()` has `issues`; `DecodedBody::present()`, `absent()`, `fromLegacy()`; `recordRequestOn`, `recordResponseOn`, `getCoveredOn`, `computeCoverageOn` (`git show origin/2.x:…`) |
| The four static tracker methods are the only non-`@internal` statics besides the slot accessors | `src/Coverage/OpenApiCoverageTracker.php:246,267,369,377` |
| Their call sites | `src/`: 4 for the public ones (`OpenApiResponseValidator.php:143`, `OpenApiRequestValidator.php:163`, `Psr7/OpenApiPsr7Validator.php:141,205`), plus the `@internal` `recordAttributeSkip()` at `Laravel/ValidatesOpenApiSchema.php:1248`. `tests/`: `recordRequest` 2, `recordResponse` 77, `computeCoverage` 33, `getCovered` 104 |
| `failure()` callers | 12 in `src/`; one passes no issues (`src/Symfony/OpenApiHttpFake.php:97`). Missing issues are synthesised with category `unknown` (`src/OpenApiValidationResult.php:219-237`) |
| Pest names | `toMatchOpenApiResponseSchema`, `toMatchOpenApiRequestSchema` (`src/Pest/Autoload.php:36,59`; same on 2.x) |
| `main`'s ledger is empty; the rename registry is ADR 0005-scoped | `"deprecations": {}`; `v3-renames.json` has `unstaged_count: 0` and, on 2.x, 60 entries with none for a PHP symbol |
| 60 mutable static properties in 30 files | `grep`; grouped in §5.1 |
| The subscriber pins five trackers and snapshots the loader config at construction | `CoverageReportSubscriber.php:162-168`; restore rule at `:1046-1051`, tested at `tests/Unit/PHPUnit/CoverageReportSubscriberThresholdTest.php:527-557` |
| Merge installs four trackers and keeps the rest local | `src/Coverage/CoverageMergeCommand.php:926-947,995` |
| A reused validator keeps a stale matcher | `src/Validation/Response/ResponseSchemaResolver.php:60,120` |
| Merge drops the strict-required `unwalkable` NOTE | `CoverageMergeCommand.php:1709` against `CoverageReportSubscriber.php:349,363-374` |
| In-process CLI calls reset the loader | `src/Internal/CliDocuments.php:79,86`; `src/Cli/DoctorCommand.php:512,554`; `src/Cli/FuzzExportCommand.php:188,220`; `gesso:routes` configures and never restores |
| PHPUnit 13.5.0 | `--json`, `--log-json`, `--compact`; `--details-limit <n>` cuts each message at n characters (https://github.com/sebastianbergmann/phpunit/releases/tag/13.5.0) |
| laravel/pao | Activates on a detected agent or `PAO_FORCE`; `PAO_DISABLE` turns it off; captured stdout goes into `raw` (https://github.com/laravel/pao/blob/1.x/src/Autoload.php) |
| OAS 3.2.1 cookies | §4.12.2.2: "`"explode": false` is invalid with `"in": "cookie"`"; for `style: cookie`, "any apparent percent-encoding MUST NOT be decoded" (https://spec.openapis.org/oas/v3.2.1.html) |
| Boost package resources | `resources/boost/guidelines/core.blade.php`, `resources/boost/skills/{name}/SKILL.md` (https://laravel.com/docs/13.x/boost) |

Not verified:

- the static-backup and callable reproductions (the reviews');
- `Configuration::outputIsJson()` and the order of JSON writing in PHPUnit 13.5;
- the Pest plugin on Pest 5;
- whether a HEAD request to a path documenting only `get` already fails on the response side;
- Overlay 1.1 and 1.2 feature lists.

## 2. Scope

| Item | Milestone |
| --- | --- |
| Deprecations for the four removals; deprecation counts that survive static backup; #798 | 2.12.0 |
| #860, #846, #843, #863, #868, #871, #872 + #809; OAS 3.2.1 cookies; audit bugs; Pest 5 and PHP 8.6 lanes; stdout under `--json`; characterization harness | beta.4 |
| The four removals with Rector rules; internal restructuring | beta.5 |
| #856, #867, #869, #865, #745, #696, #778, #779, #780, #781, #782, #737, #743, #738, #783 (with #784), #790 | beta.6 |
| Agent text reorder with #692; #694; schema updates for fields added after beta.3 | beta.7 |
| #785, #786 (shrunk), #787, #788, #789 | GA |
| #523 | v4 (unchanged) |

Rejected:

- **MCP server.** ADR 0004 non-goal.
- **Per-failure `likely_fix`, per-code `fix_targets`.** A static list is wrong for GSO101, GSO201, GSO313 and fake request failures (`src/Internal/FailureCatalogue.php:159-162,268-273,443-448`).
- **`doctor --fix`** (D4).
- **A Gesso failures file; reading `--details-limit`.** PHPUnit's JSON carries the message.
- **`context7.json`.** No evidence it is consumed.
- **Widening `HttpMethod`.** Its cases are the candidate set of `unsupported_method` (`src/Contract/ContractCheckPlan.php:974`).
- **A request value object; a `GessoException` interface; a coverage-tracker constructor parameter.** No request for any.
- **Removing `DecodedBody::fromLegacy()` or the `unknown` category.** Both are still needed (review 4 #2 and #5).
- **Coverage JSON key renames; sidecar key casing.** Churn.
- **PactFlow export, XML bodies, GitLab/SARIF.** Demand unmeasured.
- **Aligning skip-list defaults across entry points.** Moves Failure to Skipped with no spec reason.
- **Rejecting `form` + `explode: true` in Encoding Objects.** Only a release-note bullet supports it.
- **Honouring `$self`.** It changes where existing `$ref`s resolve.
- **Internal:** see §5.6.

## 3. Public removals (D3)

### 3.1 What exactly is removed

| # | Removed in 3.0 | Replacement (exists on 2.x) | 3.0 behaviour |
| --- | --- | --- | --- |
| X1 | `OpenApiValidationResult::failure()` called with no `issues` | Pass `issues:` — one `ValidationIssue` per error, same messages | An empty `issues` list throws `InvalidArgumentException`. `issues()` stops synthesising. The signature, `errors()`, the `unknown` category and its mapping to GSO001 all stay: an explicit `new ValidationIssue('unknown', …)` still works |
| X2 | A body argument that is not a `DecodedBody` in `OpenApiResponseValidator::validate()` and `OpenApiRequestValidator::validate()` | `DecodedBody::present($value)`, `DecodedBody::absent()`, or `DecodedBody::fromLegacy($value)` | The parameter type becomes `DecodedBody`; a bare value is a `TypeError` |
| X3 | `OpenApiCoverageTracker::recordRequest()`, `::recordResponse()`, `::getCovered()`, `::computeCoverage()` (static) | `OpenApiCoverageTracker::current()->recordRequestOn()` and the matching `…On()` methods | The four are deleted |
| X4 | Pest `toMatchOpenApiResponseSchema`, `toMatchOpenApiRequestSchema` | `toMatchOpenApiResponse`, `toMatchOpenApiRequest` (added in 2.12.0) | The old names are not registered |

Removed in the same PR as X3, with no deprecation because they are `@internal`:

- `OpenApiCoverageTracker::recordAttributeSkip`, `::reset`, `::exportState`, `::importState` (`:294,305,325,356`);
- `StrictRequiredTracker::record`, `::reset`, `::getObservations`, `::exportState`, `::importState` (`:200-273`).

Each tracker class is then left with exactly `current()`, `setCurrent()` and `resetCurrent()` as statics.

### 3.2 What 2.12.0 carries

One PR per row on the `2.x` branch. Each notice goes through `Deprecations::notice` with removal version `3.0`, adds its entry to `tests/fixtures/compatibility/v2-deprecations.json`, and adds its row to `UPGRADING.md` "Deprecations". Each PR also changes every caller the library owns, so a suite that only uses Gesso's adapters raises no notice.

| # | Notice | Library callers fixed in the same PR |
| --- | --- | --- |
| V0 | — (no notice) | `Deprecations` keeps its two arrays in an `@internal` holder object whose `__serialize()` throws, installed by the extension at boot. PHPUnit's static backup then leaves the counts alone |
| V1 | `failure()` reached with an empty `issues` list | The Symfony fake passes an explicit `ValidationIssue('unknown', $decodeError)`, which keeps today's category and message |
| V2 | A non-`DecodedBody` body reaching either validator | The validators call `fromLegacy()` only when the argument is not already a `DecodedBody`, and raise the notice on that branch. The stub renderer's PHPUnit template emits `DecodedBody::present(…)`. `examples/core` and `docs/api-reference.md` are updated |
| V3 | Each of the four static tracker methods, one id each | The four validator and PSR-7 call sites use the instance form. `current()` loses its `@internal` tag and is added to `docs/versioning.md`. `examples/pest` and `docs/api-reference.md` are updated |
| V4 | Each old Pest expectation name; the new names are registered beside them | The Laravel bridge is chosen by a set containing both names for each side (`Expectations.php:147` on 2.x). The stub renderer's Pest template emits the new name. `examples/pest` and `docs/quickstarts/pest.md` are updated |

`v3-renames.json` is scoped to ADR 0005's configuration and CLI names. The Pest rename follows the form of the 2.7.0 `hasAnyCoverage` ledger entry; if `V3RenameRegistryTest` requires an entry it is added with its `deprecation_id`, and `unstaged_count` stays 0.

**Release conditions for 2.12.0 (V5):**

- A fixture suite that uses each deprecated surface once prints all the new ids in the end-of-run line when run sequentially, under two workers plus `coverage:merge`, and with `backupStaticProperties="true"`.
- A fixture suite that uses only the adapters, the examples and freshly generated stubs prints no deprecation line.
- The tag exists and `composer require studio-design/gesso:^2.12` installs it.

### 3.3 ADR 0007 rule 3

- **(a) Deprecation shipped.** 2.12.0 is tagged before X1–X4 merge into `main`. `main`'s ledger stays empty: the removal PRs add no notice.
- **(b) Evidence.**
  - X1: the dual errors/issues guard and the synthesis path are a bug class (the Symfony fake).
  - X2: a bare `null` is read as "no body", so a literal JSON `null` cannot be validated without knowing `DecodedBody`.
  - X3: two APIs for one operation; the replacement expresses everything.
  - X4: naming consistency only. It rests on the owner's decision and is recorded as such.

### 3.4 Rector rules (in `GessoSetList::V3`)

| Removal | Rule |
| --- | --- |
| X1 | None. An issue needs a category; the notice and `UPGRADING.md` show the call |
| X2 | For `validate()` on the two validator classes, the body argument by position or by its name (`responseBody`, `requestBody`). A literal `null` becomes `DecodedBody::absent()`. Any other literal becomes `DecodedBody::present(<literal>)`. Any other expression `$x` becomes `DecodedBody::fromLegacy($x)`. An argument that is already a `DecodedBody::…()` call is left, so a second run changes nothing |
| X3 | `HasAnyCoverageToCurrentTrackerRector` generalised to the four names. A direct call becomes `OpenApiCoverageTracker::current()->…On(…)`. A callable form (`OpenApiCoverageTracker::recordRequest(...)`, `[OpenApiCoverageTracker::class, 'recordRequest']`, or the `'Class::method'` string) becomes `static fn (mixed ...$args) => OpenApiCoverageTracker::current()->recordRequestOn(...$args)`, so the tracker is looked up when the callable runs A callable inside a constant expression (class constant, property or parameter default, attribute argument) cannot become a closure on PHP 8.3; the rule leaves it and reports it for manual migration, and a fixture pins that |
| X4 | Renames the two methods only on a call chain that starts at `expect(…)` |

Fixtures for each rule: positional and named arguments, a second run, and for X3 a callable taken before a `setCurrent()` swap that must record into the new tracker.

## 4. Verdict and behaviour changes outside the removals

| # | Change | User benefit | Migration | Status |
| --- | --- | --- | --- | --- |
| C1 | 3.2 documents: `in: cookie` + `explode: false` on an array or object is a spec error in doctor and at runtime (D2) | Agrees with OAS 3.2.1 | UPGRADING row | ADR 0007 rule 2 |
| C2 | 3.2 `style: cookie` values from a raw `Cookie` header are not percent-decoded (`src/Validation/Support/ParameterStyleDeserializer.php:251-275` decodes today) | Same section of the spec | UPGRADING row | Rule 2 |
| C3 | Laravel validates HEAD, OPTIONS and TRACE requests | Closes the silent pass at `docs/supported-features.md:114` | UPGRADING row | `docs/versioning.md`, "closes a documented silent-pass case" |
| C4 | `OpenApiPsr7Validator` and Laravel's fake honour `validation.max_errors` | One setting, one meaning; no verdict moves | UPGRADING row | Bug fix |
| C5 | `OpenApiResponseValidator`'s tracker argument is optional | Shorter quickstart | None | Additive |
| C6 | Agent text reordered; under PHPUnit JSON output the console report goes to STDERR and a failing gate exits after the document is written | Survives `--details-limit`; `phpunit --json` parses | None | Outside SemVer |
| C7 | On `main`, the Symfony fake reports a JSON decode failure as `request.body` / `parse` (GSO116), not `unknown` (GSO001) | Correct `explain` text | None | Bug fix; must precede X1 |
| F0–F5 | The restructuring's named fixes | §6 | UPGRADING line each | Rule 5 amendment |

## 5. Internal architecture

### 5.1 Static state today and after

| Group | Count | Decision |
| --- | ---: | --- |
| Spec loader configuration and caches (`OpenApiSpecLoader.php:56-81`) | 12 | 10 move into `SpecRepository`; the two transport fields stay; one slot is added |
| Run-level tracker slots (seven classes) | 7 | Move into `RunState` |
| Deprecation counts (`Deprecations.php:62,65`) | 2 | Move into `RunState` |
| Per-test policy switches | 11 | Stay |
| Caches, pools, per-call memos | 14 | Stay |
| Warning dedup sets | 8 | Stay |
| Test seams | 6 | Stay |

19 properties move into two owned objects; with the two new slots, 43 remain.

### 5.2 Design rule

> State belongs to the object whose lifetime it shares. Run observations must survive what PHPUnit does between tests. Loaded specs must stay restorable between tests as they are today. Policy switches are per test and stay restorable.

Consequences:

- Observations and policy cannot share an object.
- An object that static backup must copy cannot hold anything unserializable, so the HTTP transport stays outside the repository.
- A tracker that a long-lived holder pins is not the slot a facade reads. Both exist today and both stay.

### 5.3 `Internal\RunState`: a holder of slots

```php
/** @internal The static slots a run records into. Excluded from PHPUnit's static backup. */
final class RunState
{
    private static ?self $instance = null;

    public ?OpenApiCoverageTracker $coverage = null;
    public ?StrictRequiredTracker $strictRequired = null;
    public ?StrictAdditionalPropertiesTracker $strictAdditionalProperties = null;
    public ?SchemaBranchTracker $schemaBranches = null;
    public ?SdkExerciseCoverageTracker $sdkExercise = null;
    public ?ViolationBaselineCollector $baselineCollector = null;
    public ?ViolationBaselineEnforcer $baselineEnforcer = null;
    /** @var array<string, int> */ public array $deprecationCounts = [];
    /** @var array<string, string> */ public array $deprecationRemovedIn = [];

    public static function slots(): self;       // self::$instance ??= new self()
    public static function install(): void;     // extension boot, before any test
    public function __serialize(): never;       // an unserializable value is left out of the snapshot
}
```

- **Membership** equals the sidecar envelope's halves (`src/Coverage/CoverageSidecarEnvelope.php:124-140`).
- **After X3 each tracker class has three statics.** `current()` reads its slot, creating a tracker on demand for the five ordinary slots and returning `null` for the two baseline slots. `setCurrent()` assigns the slot. `resetCurrent()` clears that one slot only. The overwrite warning stays in the three classes that have it.
- **Recording goes through the slot at validation time.** The five call sites that used removed statics (four record calls and the Laravel trait's attribute-skip call) call `OpenApiCoverageTracker::current()->…On()` when they run. A validator built early still records into whatever tracker is current.
- **Nobody receives a `RunState`.** The subscriber keeps pinning its five trackers at construction and exporting from them. Merge keeps its local trackers and its four installs.
- **Trait hooks are untouched.** The Laravel trait keeps passing `StrictRequiredTracker::current()` into the validators it caches (`src/Laravel/ValidatesOpenApiSchema.php:1273-1292`); the Symfony trait does the same (`src/Symfony/OpenApiAssertions.php:145,386`).
- **Sidecar formats and recording defaults do not change.**
- **On `main` this replaces V0's 2.x holder**, which exists only to make 2.12.0's count trustworthy.

### 5.4 `Spec\SpecRepository` behind `OpenApiSpecLoader`

```php
/** @internal One loader configuration and what was loaded under it. Holds nothing unserializable. */
final class SpecRepository
{
    public function __construct(
        ?string $basePath = null, array $stripPrefixes = [], bool $allowRemoteRefs = false,
        array $allowedRemoteRefHosts = [], int $maxRemoteRefBytes = …, array $remoteSpecs = [],
    );
    public function load(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $factory): array;
    public function serverBasePaths(string $specName, …): array;
    public function pathItems(string $specName, …): OpenApiPathItems;
    public function objectShapedComponentEnums(string $specName, …): array;
    public function pathMatcher(string $specName, …): OpenApiPathMatcher;
    public function basePath(): ?string;
    public function stripPrefixes(): array;
    public function setStripPrefixes(array $prefixes): void;   // keeps loaded specs, drops matchers
    public function clearCache(): void;
}
```

`OpenApiSpecLoader` keeps every public static method, its validation code and its messages. Its properties become `?SpecRepository $current`, `?ClientInterface $httpClient`, `?RequestFactoryInterface $requestFactory`.

- **Transport stays on the facade and is passed on each call.**
- **`basePath` is nullable**, so "prefixes set, no base path" stays representable (`:228-242`).
- **The repository owns the path matcher.** `ResponseSchemaResolver` keeps no memo of its own.
- **`exportConfiguration()` stays**, so the subscriber's rule and its test are untouched.

One `@internal` addition:

```php
public static function using(
    SpecRepository $repository, ?ClientInterface $client, ?RequestFactoryInterface $factory,
    Closure $work, bool $clearYamlOverride = false,
): mixed;
```

- It saves the repository, client and factory as one set and installs the given set.
- It clears the shared matcher and schema-location pools as `reset()` does today (`:330-338`).
- With `clearYamlOverride`, it also saves and clears the YAML test override for the closure.
- It runs the closure, then restores everything it saved and clears the pools again in `finally`. It nests.

Users:

| Caller | `clearYamlOverride` | Why |
| --- | --- | --- |
| `CliDocuments::loadSpec()`, `DoctorCommand`, `FuzzExportCommand` | `true` | They call `reset()` today, which clears the override |
| `OpenApiRoutesCommand` | `false` | It only calls `configure()` today, so the caller's override applies inside it |

Not users: `CoverageMergeCommand` keeps configuring the loader and leaving it (two tests assert that), and the subscriber keeps its own rule.

### 5.5 Evaluators and the coverage predicate

- `StrictRequiredAsserter::analyse()` and `reportsForSpec()` take an optional tracker, defaulting to `current()`. The sequential gate keeps the default; merge passes its tracker.
- One `@internal` method renders the `unresolved` and `unwalkable` NOTE strings; both shells call it.
- `CoverageBaselineEvaluator` gains one `@internal` method returning the verdict lines and a `failed` flag. The two shells repeat that tail today (`CoverageReportSubscriber.php:906-932`, `CoverageMergeCommand.php:1589-1611`). Each shell keeps its preconditions, its empty-results wording, its file I/O, and exit versus return versus exit 2.
- `Spec\OpenApiOperationResolver::isCoverageTracked(string $method, string $location): bool` replaces the three copies of "one of the six methods, or declared under `additionalOperations`" (`src/Stubs/StubGenerator.php:365`, `src/Cli/CoverageGateCommand.php:370`, `src/Coverage/OpenApiCoverageTracker.php:1130`). `HttpMethod` gains no case.

### 5.6 Internal work that is not done

| Proposal | Why not |
| --- | --- |
| Translating the config round trip to typed reads | The 37 v2 names are also diagnostic names: output-path errors, the step summary and an exception carry them. The helpers' string parsing also decides verdicts: `50.00000000000001` is stringified to `"50"` and passes a 50% gate (`src/PHPUnit/ExtensionParameters.php:81-88`). A translation keeps a name map and every helper body, so it removes about 30 lines of bridge and nothing else |
| One `Runtime` object | Observations must be left out of static backup; policy must stay in it |
| `RunState` passed to the subscriber and merge | The subscriber pins trackers on purpose; merge keeps three things local on purpose |
| The repository holding the HTTP client | An unserializable member removes the whole object from the snapshot |
| The subscriber or merge inside `using()` | Both have tests asserting what the loader holds afterwards |
| A `ValidationPolicy` threaded through validators | Laravel's two static writes are how per-test settings reach the fuzz explorer (`src/Fuzz/OpenApiResponseExplorer.php:160`) and `SecurityValidator` (`:352,554`) |
| A generic `RunGates` | The evaluators exist; the shells differ on purpose |
| Unifying the two opis caches | Different keys, budgets and published benchmarks |
| Moving `ConsoleOutput` or `CoverageMergeCommand`; splitting large functions; turning the Laravel trait into a delegate | Renames with no ownership change; the trait's private members are covered surface (`docs/versioning.md:18-19`) |

### 5.7 Lifecycle

| Moment | Tracker slots | Spec repository | Policy switches |
| --- | --- | --- | --- |
| Process start | holder created lazily | none until `configure()` or `setStripPrefixes()` | built-in defaults |
| Extension boot | holder installed; five fresh trackers set; baseline slots per mode | new repository only if `spec.base_path` is declared; prefixes replaced only if declared | written from the bridged settings, as today |
| Each test, static backup on | not copied, not restored | copied and restored | copied and restored |
| Process-isolated test | PHPUnit 13.4+: once the test first loads a Gesso class, the child applies the settings the parent resolved, and returns its observations in a file the parent folds in at execution finished (#865); earlier, PHPT, or a child that died: they do not return (the #858 NOTE covers baselines) | child reloads | PHPUnit 13.4+: as extension boot; earlier: child defaults |
| Execution finished | subscriber reads its pinned trackers; the sequential strict gate reads `current()` | whatever is configured, or the construction-time config if nothing is | — |
| paratest worker | exported through the unchanged envelope | as extension boot | as extension boot |
| `coverage:merge` | local trackers; four installed | configures the loader and leaves it | — |
| Other CLI commands | untouched | own repository inside `using()` | untouched |

## 6. Named fixes inside the restructuring

| # | Change | Item |
| --- | --- | --- |
| F0 | A validator reused after the loader is reconfigured matches paths with the current prefixes and base path | A6 |
| F1 | `coverage:merge` prints the strict-required `unwalkable` NOTE | A7 |
| F2 | With the extension booted, observations and deprecation counts survive `backupStaticProperties`. Side effects: a tracker swapped with `setCurrent()` inside a test, or a `setRecording()` call inside a test, lasts into later tests. Without the extension, state recorded in the first test that loads the holder is kept, where today the deprecation arrays are reset to `[]` | B6 |
| F3 | `doctor`, `stubs`, `coverage:gate`, `fuzz:export`, `gesso:stubs` and `gesso:routes` leave the suite's loader as they found it when run in-process. `coverage:merge` is unchanged. The YAML override behaves inside each command as it does today | B8 |
| F5 | Under static backup without a prior load, loader state set in the first test that loads `OpenApiSpecLoader` is kept as a whole, where today the base path is kept and the prefixes are reset | B7 |

(There is no F4.)

## 7. How "behaviour-identical" is measured

1. **Existing suite.** A restructuring PR may edit an existing test only where the test builds a deleted `@internal` member; the PR lists each edit. Removal PRs rewrite the tests that call the removed surface and say how many.
2. **Fixture policy.**
   - **Never edited by a restructuring PR:** `v2-public-api.json`, both sidecar envelope fixtures, `v3-coverage-report.json`, `v3-failure-codes.json`, the help fixtures, both conformance baselines.
   - **Edited by removal PRs:** `v2-public-api.json` only, for the removed or re-typed members. `v3-failure-codes.json` is not edited by X1.
   - **`v3-diagnostic-prefixes.json`** records occurrences per source file (`tests/Unit/Compatibility/DiagnosticPrefixesBaselineTest.php:53-78`).
     - A PR that moves an emission updates per-file counts and keeps each prefix's total.
     - A PR that merges two identical literals may lower a total by the number merged, and says so (B5 lowers `[Gesso]` by one).
     - A named fix may change a total and says so (#858 raises the subscriber's count from 18 to 20).
   - **Golden outputs** change only in the PR of a named fix or a verdict change, and only in the cases it names.
3. **Golden output (A1).** One fixture project run as a subprocess, with normalised stdout, stderr, exit code and written reports. Matrix:
   - sequential; two workers plus merge; `--filter`;
   - agent variable set and unset;
   - each strict mode at `warn` and `fail`; each baseline kind enforcing, generating and stale;
   - `doctor`, `coverage:gate`, `stubs`, `baseline:diff`, `explain`, `config:migrate` in text and JSON; `fuzz:export` in JSON.
4. **Characterization cases (A1).**
   - Static backup, each with "class first loaded in this test" and "already loaded": two tests recording different paths, checked in the final report and the sidecar; deprecation counts; loader state with no client, a serializable client, and a client holding a closure.
   - Loader A → B → A with a reused validator, nested, and through an exception; `setStripPrefixes()` with no base path.
   - In-process CLI: today's reset; the YAML override before, inside and after each command, with `gesso:routes` separately.
   - Per-slot reset; the three overwrite warnings; what merge installs; a callable to a tracker static taken before a `setCurrent()` swap.
   - The eight `?HttpMethod` declarations: a subclass overriding the five public or protected ones (`ValidatesOpenApiSchema.php:187,227,446,548,615`), reflection for the three private ones (`:711,758,1178`).
   - Value-level config cases: a float threshold with more than 14 significant digits, padded strings, lists with empty entries, relative paths.
5. **Generated code.** Stubs generated for PHPUnit and for Pest are written to a fixture project and run, on 2.x after V2 and V4 and on `main` after B2 and B4.
6. **Conformance.** Both baselines diff-empty against the merge base, except in the cookie PR, which follows ADR 0007 rule 2.
7. **Benchmarks.** A1 adds `benchmarks/validate-response.php`: request and response, 1,000 iterations, reused and fresh validator, extension booted and not; median µs per call over five runs; peak memory. A6, B6, B7 and B8 attach before and after numbers. Tolerances: ±3% per call, ±1% peak memory; for B7 also `benchmarks/spec-load-split.php` within ±3%. The figures in `docs/research/2026-10-26-v3-performance-and-pruning.md` come from a prototype; A1 records the real baseline.
8. **ADR 0004 verification table** green in every PR.

## 8. Agent loop

- **Failure text stays in the assertion message.** PHPUnit `--json`, `--compact` and PAO all carry it.
- **stdout under PHPUnit JSON output.**
  - Gesso's console report goes to STDERR instead of `echo` (`CoverageReportSubscriber.php:266`).
  - A failing gate must not call `exit(1)` inside the `ExecutionFinished` handler, because PHPUnit has not written its document yet. In that mode the gate writes its STDERR line, stops the remaining gate work as the exit does today, and registers a shutdown function that exits with status 1 after PHPUnit has finished.
  - The implementer confirms on PHPUnit 13.5 that a shutdown-time exit overrides PHPUnit's own exit status. If it does not, the fallback is a temporary file flag read by a second registered shutdown step. The acceptance test in A9 decides.
  - Outside JSON output nothing changes.
- **Under PAO**, captured stdout lands in `raw`. `PAO_FORCE` set truthy counts as an agent for the console mode, so `raw` gets the one-line summary.
- **Gate lines** keep the channel prefix first, then the code (as at `CoverageReportSubscriber.php:526`).
- **Agent text** is reordered, not redesigned. Each issue line leads with code, location and the validator's message; context tokens follow; the adapter header moves to a trailing `Context:` line; `Explain:` names the first code and lists the others:

  ```text
  [GSO212] [/0/name] The data (integer) must match the type: string | response GET /v1/pets 200 application/json schema=/items/properties/name/type actual=1 expected="string"
  Context: OpenAPI response validation failed for GET /v1/pets (spec: front)
  Reproduce: curl -X GET 'http://localhost/v1/pets'
  Explain: vendor/bin/gesso explain GSO212
  ```

- **JSON.** Under a detected agent the document is one line (#692). `spec`, `matched.method` and a per-issue `schema_origin` arrive with #790; `schema_origin` is `null` whenever the origin cannot be proven.
- **Which side to fix.** The catalogue's labelled `fix` entries and `gesso explain` say what can be wrong. `docs/agents.md` ships a two-line snippet for the consumer's `AGENTS.md` stating whether the spec or the code is authoritative. `gesso suggest` (#783) adds run-wide evidence for the spec side and marks each action's applicability, using an existing scheme (https://doc.rust-lang.org/rustc/json.html).
- **Skill.** One `resources/boost/skills/gesso-contract-testing/SKILL.md` under 500 lines and one `resources/boost/guidelines/core.blade.php` under 20 lines; non-Boost users copy the skill directory from `vendor/`. It tells the agent to finish with a full run, because strict-required, thresholds and the coverage baseline are not evaluated on a partial run while per-response failures and strict-additional-properties findings are.

## 9. ADR and policy amendments (substance)

**ADR 0007, amendment "2026-12-07 — 3.0 scope, late removals, internal restructuring".**

1. **Scope and order.** The additive checks that the 2026-11-15 work order put in beta.4 ship in 3.0 after the restructuring; GA waits for them.
2. **Late removals (rule 3).** Four surfaces are removed in 3.0 (X1–X4). Each merges into `main` only after 2.12.0 is tagged with its notice, ledger entry and UPGRADING row. 2.12.0 is released only when its own conditions hold (the two fixture suites in the research note). Rule 3(b) evidence is recorded per surface; X4 rests on the owner's decision.
3. **Rule 5, internal restructuring.** Authorized by owner decision without the benchmark-or-bug bar, for a closed list: the `RunState` holder; `SpecRepository` behind `OpenApiSpecLoader` with `using()` for the named commands; the evaluator methods; the coverage predicate. Conditions:
   - `@internal` only;
   - behaviour-identical as measured in the research note, with the fixture policy as part of the rule;
   - named exceptions F0, F1, F2, F3 and F5, each with a test and an UPGRADING line;
   - benchmark tolerances ±3% per call and ±1% peak memory;
   - sidecar and JSON formats byte-compatible.
4. **Still not authorized.** A package split; an `opis/json-schema` major without evidence; rewriting the validators or the coverage engine; changing how configured values are normalised; changing how Laravel's per-test settings reach the validators.
5. **Non-goals narrowed (owner decision 2 of 2026-11-01).** "Spec generation" becomes "automatic generation or application of a spec". "An Overlay merge engine" stands. `gesso suggest` may emit an OpenAPI Overlay whose actions are each backed by named observations and marked with an applicability level. It writes `overlay: 1.0.0` with `update` and `remove` actions unless a later decision needs more. It never applies an Overlay and never edits a spec.
6. **Release window, added gate.** CI is green on PHPUnit 12 and 13, Pest 4 and 5, PHP 8.3 to 8.6. The `phpunit/phpunit >=14` conflict is widened in a 3.x minor once a lane is green.

**`docs/versioning.md`:** `OpenApiCoverageTracker::current()` and the `…On()` methods listed as covered; the new Pest names listed; the agent layout named as not covered.

**`AGENTS.md`:** PHP 8.3–8.6; Pest 4 on PHPUnit 12 and Pest 5 on PHPUnit 13.

## 10. Work breakdown

One PR per item unless a row says otherwise. "∥" marks items that can run in parallel with their neighbours.

### 2.12.0 (branch `2.x`)

| # | Item | Issue | Order | Acceptance | Pins |
| --- | --- | --- | --- | --- | --- |
| V0 | Deprecation counts held in an unserializable holder installed at extension boot | #875 | first | With `backupStaticProperties="true"`, a notice raised in test 1 is still in the end-of-run line and in the sidecar's `deprecations` half | A two-test fixture suite; existing deprecation tests unmodified |
| V1 | Notice on `failure()` without issues; Symfony fake passes an explicit `unknown` issue | #876 | ∥ V2–V4 | A call without `issues:` raises one notice; the fake raises none and its failure text is unchanged | `DeprecationRegistryTest`; a fake test |
| V2 | Notice on bare bodies; validators normalise only non-envelopes; PHPUnit stub template, `examples/core`, `docs/api-reference.md` | #877 | ∥ | A bare array or `null` raises one notice per validator; a `DecodedBody` raises none; verdicts unchanged; a generated PHPUnit stub runs with no notice | Registry test; generated-stub run |
| V3 | Notices on the four static tracker methods; library call sites use the instance; `current()` public; `examples/pest`, docs | #878 | ∥ | Each static raises its notice; a suite using only validators raises none | Registry test; `v2-public-api.json` gains only `OpenApiCoverageTracker::current()` |
| V4 | New Pest names; notices on the old; bridge selection by name set; Pest stub template, `examples/pest`, `docs/quickstarts/pest.md`, `README.md`, the `pestphp/pest` entry of `composer.json` `suggest` | #879 | ∥ | Both names pass the same Laravel request and response cases; the old ones raise a notice; a generated Pest stub runs with no notice | Pest lane on 2.x; generated-stub run |
| V5 | #798 docs; release 2.12.0 | #798 | after V0–V4 | The release conditions in §3.2 | Release checklist |

### beta.4 — bugs, verdicts, compatibility (independent of 2.12.0)

| # | Item | Issue | Order | Acceptance | Pins |
| --- | --- | --- | --- | --- | --- |
| A0 | ADR 0007 amendment and milestones re-cut, with this note. The `versioning.md`, `AGENTS.md` and `@internal` edits land with the items that make them true (A2, V3 and B3, B4) | this note, #874 | first | Merged before A8 and before any beta.5 item | Docs lint |
| A1 | Characterization harness and benchmark baseline (§7.3, 7.4, 7.7); no `src/` change | #880 | first, ∥ A0 | Every case records today's behaviour, including the losses F0–F5 will fix | The harness itself |
| A2 | CI: Pest 5 lane (PHP 8.4, 8.5; PHPUnit 13) beside Pest 4; PHP 8.6; plugin fix if Pest 5 moved `TestCall` or `HigherOrderTapProxy` (`src/Pest/Expectations.php:8-9`) | #881 | ∥ | All lanes green | CI |
| A3 | Land #858 (done in beta.3 by #866) | #858 | — | As filed | Its tests; prefix fixture 18 → 20 |
| A4 | #860, #846, #843, #863, #868, #871, #872 + #809 (one PR each) | existing | ∥ | As filed; #809 adds the matrix-path case | As filed |
| A5a | Tracker argument optional (C5); docs and stub template | #882 | ∥ | `StrictRequiredValidatorIntegrationTest` unmodified | That test |
| A5b | `max_errors` in the PSR-7 validator and Laravel fake (C4) | #883 | ∥ | With the key absent, output unchanged; with `5`, five issues, including under `config()->set()` | One test per entry point |
| A5c | Extension keeps a bootstrap's remote-ref settings | #884 | ∥ | Bootstrap remote refs plus a declared `spec.base_path` boot | `tests/Integration/SharedConfigurationTest.php` |
| A5d | Symfony fake reports GSO116 (C7) | #885 | ∥ | Malformed JSON gives category `request.body`, keyword `parse` | Fake test |
| A5e | Laravel HEAD/OPTIONS/TRACE through a new `@internal` private path; every hook signature kept (C3) | #886 | after A1 | First commit pins today's HEAD-on-`get`-only outcome; a HEAD call with an invalid documented parameter fails; a lower-case custom method behaves as before | A1's hook fixture; Laravel integration tests |
| A6 | Matcher memo leaves `ResponseSchemaResolver`; the loader owns it and drops it on `configure()`, `setStripPrefixes()`, `clearCache()` (F0) | #887 | after A1 | A1's reused-validator case flips; benchmark within tolerance | A1 |
| A7 | Optional tracker through `analyse()` and `reportsForSpec()`; shared NOTE renderer; merge prints `unwalkable` (F1) | #888 | after A1 | Subscriber output byte-identical; the sequential gate still reads `current()` | Golden merge case; existing strict tests unmodified |
| A8 | OAS 3.2.1 cookies (C1, C2) | #889 | after A0 | Fixtures for `form` and `cookie` × scalar, array, object × `explode` true, false, omitted; doctor and runtime agree; 3.0 and 3.1 fixtures unchanged | Fixtures; both baseline diffs in the PR body |
| A9 | Under PHPUnit JSON output: console report to STDERR; failing gate exits after the document is written; `PAO_FORCE` rule (C6, part) | #890 | after A2 | On PHPUnit 13.5 with the extension on, for a passing run, a failing assertion and a failing gate: stdout decodes as one complete JSON document; exit codes 0, 1, 1; the gate line is on STDERR; no later gate output appears after the failing one. A human run is byte-identical | Integration test over the three cases; golden human-run cases unchanged |

### beta.5 — removals and restructuring

Removals need 2.12.0 tagged. Restructuring needs A1.

| # | Item | Issue | Order | Acceptance | Pins |
| --- | --- | --- | --- | --- | --- |
| B1 | X1: `failure()` requires issues; synthesis removed | #891 | after V5, A5d; ∥ B2–B4 | Empty `issues` throws; no `src/` call omits them; an explicit `unknown` issue still maps to GSO001 | `OpenApiValidationResultTest`; `FailureCatalogueTest` and `v3-failure-codes.json` unmodified; `v2-public-api.json` unchanged |
| B2 | X2: body parameters typed `DecodedBody`; Rector rule; `main`'s PHPUnit stub template, `examples/core`, docs | #892 | after V5; ∥ | A bare body is a `TypeError`; the rule's fixtures (positional, named, envelope in a variable, side-effecting expression, second run) pass; a generated stub runs | Rector lane; generated-stub run; public-API fixture updated for the two signatures |
| B3 | X3: four statics and the `@internal` twins removed; five call sites use the instance; Rector rule generalised; `examples/pest`, docs | #893 | after V5, A0; ∥; before B6 | A validator built before a `setCurrent()` swap records into the new tracker; `#[SkipOpenApi]` counts unchanged; a rewritten callable resolves the tracker at call time | A1's swap and callable cases; public-API fixture; about 216 test call sites rewritten, listed in the PR |
| B4 | X4: old Pest names removed; bridge selection by the new names; Rector rule limited to `expect(…)` chains; `main`'s Pest stub template, `examples/pest`, docs | #894 | after V5, A2; ∥ | Old names fail as unknown expectations; the Laravel response case uses the response bridge; a same-named method on another class is not rewritten; a generated stub runs | Both Pest lanes; Rector fixtures |
| B5 | Coverage-baseline verdict tail shared | #895 | after A1; ∥ B1–B4, B6, B7 | Both shells' output byte-identical | Golden cases; `[Gesso]` total falls by one |
| B6 | `RunState` holder behind the tracker and `Deprecations` facades; #858's two per-class guards removed (F2) | #864 | after B3, A3 | A1's static-backup cases flip as F2 states; per-slot reset, warnings and merge installs unchanged; benchmark within tolerance | A1 |
| B7 | `SpecRepository` behind `OpenApiSpecLoader`; transport on the facade; repository owns the matcher (F5) | #896 | after A6; ∥ B6 | A1's loader cases unchanged except the first-load case; `exportConfiguration()` output unchanged; all seven existing benchmark scripts within tolerance | A1; `CoverageReportSubscriberThresholdTest:527-557` unmodified |
| B8 | `using()`; `CliDocuments`, `doctor`, `fuzz:export` adopt it with the override cleared, `gesso:routes` without (F3) | #897 | after B7 | A1's in-process CLI cases flip; the YAML-override cases are unchanged for every command; the two merge tests at `CoverageMergeCommandTest.php:1108,3211` unmodified | A1 |
| B9 | `isCoverageTracked()` shared by its three sites | #898 | ∥ all | Coverage, gate and stubs agree on a custom `additionalOperations` method and on `HEAD` | One case per site |

### beta.6 — additive checks

All need beta.5 merged.

| # | Item | Issue | Order | Acceptance | Pins |
| --- | --- | --- | --- | --- | --- |
| C1 | Gate on unconstrained responses | #856 | after B5 | As filed, in the sequential path and in merge | As filed |
| C2 | `enum` and `oneOf` / `anyOf` schema-branch kinds (needs `SchemaBranchObserver::STOP_KEYWORDS` to change, `src/Coverage/SchemaBranchObserver.php:46-51`); more judged locations | #867, #869 | after B6 | As filed, one kind per PR | Their counterexample tests |
| C11 | Baseline and coverage inside process-isolated tests on PHPUnit 13.4+ | #865 | after B6 | As filed | As filed |
| C3 | Traffic against the base-branch spec | #779 | after B6 | As filed; a merge still reads sidecars without the new half | Sidecar fixtures plus one for the new half |
| C4 | Object-level authorization check | #778 | ∥ | As filed; existing check plans keep their defaults | `ContractCheck` default tests unmodified |
| C5 | Reduced failing case as a regression test | #780 | ∥ | As filed; the generated test uses only 3.0 surfaces | As filed; generated test run |
| C6 | Symfony route parity; Symfony automatic validation | #781, #782 | ∥; #782 after #781 | As filed | As filed |
| C7 | Laravel rule checks | #737, #743 | ∥ | As filed | As filed |
| C8 | `--fail-on-ambiguous`; spec examples in stubs; PHPStan aliases | #745, #696, #738 | ∥ | As filed; #738 first checked against ADR 0004's inclusion criterion | As filed |
| C9 | `spec`, `matched.method`, `schema_origin` in the validation JSON; line numbers only after the parsing cost is measured | #790 | ∥ | Origin `null` unless provable; contract documented before code | Renderer and provenance tests |
| C10 | `gesso suggest` with applicability | #783 (+ #784) | after A0 | As filed; each action names its evidence and applicability; the spec is never touched | As filed |

### beta.7 — output freeze

| # | Item | Issue | Order | Acceptance | Pins |
| --- | --- | --- | --- | --- | --- |
| D1 | Agent text reorder; single-line JSON under an agent | #692, #899 | ∥ D2 | Each agent issue line starts with code, location, message; text mode and non-agent JSON byte-identical | `tests/Unit/Internal/FailureOutputTest.php` |
| D2 | Remaining GSO codes, including the gates and commands added in beta.6 | #694 | ∥ D1 | As filed; channel prefix stays first | `DiagnosticPrefixesBaselineTest` |
| D3 | Final check of the published JSON Schemas (#777, shipped in beta.3) against every document's last shape | — | after D1, D2, C9 | Each schema validates its document's current output closed | The #873 ledger test |

After beta.7 only fixes merge. One downstream suite installs it.

### GA

| # | Item | Issue | Acceptance | Pins |
| --- | --- | --- | --- | --- |
| G1 | Skill and Boost guideline | #785 | The three #511 tasks, rerun with the skill, use the CLI where it applies | Drift test against `v3-gesso-help.txt`; `PackageArchivePolicyTest` |
| G2 | `llms.txt`, `docs/agents.md` | #786 | As filed, without `context7.json` | Sidebar test |
| G3 | Comparison, benchmark, README; supported-runner table | #787, #788, #789 | As filed | — |
| G4 | Release gates checked: every removal against a tagged v2 deprecation, `unstaged_count` 0, runner matrix green, ADR 0004 table green, no removed surface left in current usage guidance | — | ADR 0007 window | Release checklist; a `grep` for the removed names over `README.md`, `composer.json`, `examples/`, the stub templates and `docs/` excluding `docs/research/`, `docs/adr/` and `docs/migration/` (records and migration guides keep the old names on purpose) |

## 11. Open points

1. **X1 keeps the redundant `errors` argument**, so code that is clean on 2.12 works on 3.0. An issues-only constructor is a v4 candidate.
2. **X3 makes `current()` public rather than adding constructor injection.** If the owner prefers injection, it needs a constructor parameter on both validators in 2.12.0 as well, so the notice can name it.
3. **A9's deferred exit rests on PHP's shutdown-time exit overriding PHPUnit's status.** It has not been run; the item's acceptance test is the check, and the fallback is described in §8.
4. **B7 is the only large change on the load and match path.** If beta.5 runs long, B7 and B8 move together to 3.1; nothing in beta.6 depends on either.
5. **The float-threshold difference between the extension and `coverage:merge` is left as it is.**
