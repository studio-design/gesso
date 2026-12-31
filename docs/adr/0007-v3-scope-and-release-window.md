# ADR 0007: v3 scope and release window

- Status: Accepted (2026-10-26)
- Date: 2026-10-26
- Issue: none
- Related: [ADR 0004](0004-v3-consistency-policy-and-protected-core.md),
  [ADR 0005](0005-v3-configuration-and-cli-naming.md) (names, unchanged),
  [docs/versioning.md § Deprecation policy](../versioning.md#deprecation-policy)
- Supersedes:
  [ADR 0004](0004-v3-consistency-policy-and-protected-core.md) **in part**:
  its Decision section, the 2026-08-07 #508 amendment, and the two release
  amendments (2026-08-07 sequencing, 2026-08-12 condition-gated window). It
  retains ADR 0004's protected core (both tables), inclusion criterion,
  non-goals, and the scope boundary against splitting the package.

The supporting research is recorded under `docs/research/` (internal, not
shipped in the package): `2026-10-26-v3-release-plan.md` (branch mechanics, the
deprecation ordering this ADR depends on, the consolidated roadmap, and the
open decisions), `2026-10-26-v3-competitive-landscape.md`,
`2026-10-26-v3-gap-verification.md`, `2026-10-26-v3-performance-and-pruning.md`,
and `2026-10-26-v3-adoption.md`.

## Context

ADR 0004 limited v3 to "shape, not capability" and gated its release on v1 EOL
(2027-07-01), plus a dated trigger, plus an amendment. Both rules assumed that
v3.0's payload was only deletion, so a major had nothing to offer adopters and
no reason to come early.

The owner changed that premise (2026-10-26). v3 is also the
release that adds capability, closes measured gaps against competing tools,
and removes features, settings, and code that cost memory or time without
matching demand. A major with adopter value does not need a trigger to justify
it, and waiting for v1 EOL only delays that value. What stays is everything
that protected adopters: the protected core, the deprecation-first rule, and
v2's support floor.

## Decision

1. **v3 may add.** A new capability is in scope if it passes ADR 0004's
   [inclusion criterion](0004-v3-consistency-policy-and-protected-core.md#inclusion-criterion)
   (no resident process; part of checking an implementation against its spec).
   New surfaces carry ADR 0005 names from their first commit. A
   [non-goal](0004-v3-consistency-policy-and-protected-core.md#non-goals) stays
   out unless an amendment to this ADR argues it back in.
2. **v3 may change verdicts.** A change to what Gesso decides about a request,
   response, or schema is allowed in v3 when it makes Gesso agree more closely
   with the OpenAPI / JSON Schema specification, pinned by a fixture. A
   conformance baseline may move in such a PR. The PR states the reason, puts
   the `git diff origin/main...HEAD` of both baseline files in its description,
   and keeps every row of ADR 0004's verification table green. The
   [reduction-PR acceptance rule](0004-v3-consistency-policy-and-protected-core.md#reduction-pr-acceptance-rule)
   still applies unchanged to PRs that claim only to remove surface.
3. **Removal rule.** A surface covered by `docs/versioning.md` is removed in
   v3.0 only if **both** hold:
   - (a) *Deprecation shipped.* Its deprecation is in a tagged v2 release
     before the removal merges (the standing rule, unchanged). Surfaces that
     cannot raise a runtime notice (enum cases, Composer constraints,
     wire-format cutoffs) count as deprecated when a tagged v2 release carries
     a docblock `@deprecated` (where a declaration exists) **and** an
     `UPGRADING.md` "Deprecations" row; enum-case and Composer-constraint rows
     are marked *static only*, because the zero-notice upgrade guarantee in
     `docs/versioning.md` does not cover them. A wire-format cutoff
     additionally emits a `[Gesso deprecation]` notice from the reader that
     would reject it.
   - (b) *Evidence.* The removal cites either a **measured cost** (a benchmark
     delta in time or peak memory, a bug class it carries, or lines and
     branches that have to be maintained twice) **or** **no demand** (no
     measured downstream use, and no open issue asking for it). Measured use
     beats cost: a surface with measured use is removed only when its
     replacement expresses everything it did.

   `@internal` code needs only the verification table green.
4. **Kept by evidence.** Enum drift, SDK exercise coverage, `src/Fuzz/`, and the
   named contract checks stay in v3 (Arazzo leaves the core; see rule 5). ADR 0004 recorded measured use for them
   (52 backed enums under fail-on-drift; 2 files / 246 lines of contract
   checks). That is rule 3(b) applied, not an exemption. The pruning research
   also proposed removing SDK exercise coverage and removing fuzz breadth;
   those proposals are **open decisions** listed in
   `docs/research/2026-10-26-v3-release-plan.md` and are not decided by this
   ADR. Accepting either means amending this rule with the evidence rule 3(b)
   asks for.
5. **Scope boundaries, revised.** One extraction is authorized: the Arazzo
   workflow runner moves to a separate Composer package. It never shipped in
   a tagged release and has no caller outside `src/Arazzo/`, so it leaves the
   core before 2.8.0 without a deprecation
   ([ADR 0002, 2026-10-26 amendment](0002-arazzo-workflow-execution.md#2026-10-26--the-workflow-runner-moves-out-of-the-core-package)).
   The Laravel, Symfony, PHPUnit, and Pest adapters stay in the core package:
   they are thin, coupled to core internals, and cost nothing at runtime when
   unused, while one `composer require` keeps adoption simple. Still not
   authorized: splitting off any other Composer package; changing validation semantics
   only because a major is available (rule 2 requires spec agreement). Newly
   authorized when a benchmark or bug evidence is attached: replacing or
   rewriting an internal component wholesale, and a major upgrade of a
   production dependency (including `opis/json-schema` `^3`), provided the
   protected-core verification table stays green.

## Release window

No floor and no trigger. v3.0.0 stable may be cut when all of these hold:

- `v3-renames.json` `unstaged_count` is 0, and every removal in the v3.0
  changeset satisfies rule 3(a) against a **tagged** v2 release;
- at least one `3.0.0-beta.N` has been published and installed through
  `composer require` in a clean project and in one downstream suite;
- ADR 0004's verification table is green on `main`.

Scope rule retained from ADR 0004: an item not ready when the gates hold moves
to v3.1 (additive) or v4.0 (breaking); it does not extend the window. v2's
support floor (active maintenance until 2028-07-01 at the earliest) is defined
in [docs/versioning.md](../versioning.md#v2-maintenance-lifecycle) and is not
shortened by this ADR.

## Protected core

ADR 0004's [protected-core table and verification table](0004-v3-consistency-policy-and-protected-core.md#protected-core)
are retained verbatim. They may be renamed or relocated, never weakened.

## Consequences

- Three lines are live until 2027-07-01 (1.x security-only from 2027-01-01,
  2.x, and `main` as v3). The backport procedure in `CONTRIBUTING.md` has to
  cover three lines; the proposed procedure is in the release-plan research
  document.
- The ADR 0004 #508 exception becomes moot; #508 is an ordinary v3 change.
- Accepted spellings documented "through v3.x" (the #504 environment variables
  and Artisan aliases) keep that promise; their removal (#523) stays in v4.0.

## Acceptance

Accepted by the owner on 2026-10-26, together with two of the open decisions in
`docs/research/2026-10-26-v3-release-plan.md`:

- **Branch strategy:** option (a). `2.x` is cut from the `v2.9.0` tag, and
  `main` becomes the v3 prerelease line before its first breaking commit.
- **#507 renamed CLI flags:** the old spellings warn throughout v2 and are
  removed in v3.0, as `v3-renames.json` records.

- **Arazzo:** extracted into a separate package; the adapters stay in the core
  (rule 5).

SDK exercise coverage and fuzz breadth stay open; rule 4 governs them until an
amendment decides otherwise.

## Amendments

### 2026-11-15 — SDK exercise coverage and fuzz breadth stay in v3

Rule 4 left two pruning proposals open. The owner decided both on 2026-11-15:
neither is removed in v3.

- **Fuzz breadth** (spec-wide exploration, link chains, the failure reducer)
  stays. The reducer is what a regression-test export of a failing case builds
  on ([#780](https://github.com/studio-design/gesso/issues/780)), so removing
  it would take a planned v3 feature with it.
- **SDK exercise coverage** stays. The cost that was measured
  ([#511](https://github.com/studio-design/gesso/issues/511)) was not the
  feature but its console line, printed at a permanent `0%` for projects that
  never used the round-trip harness.
  [#792](https://github.com/studio-design/gesso/issues/792) hides the line in
  that case.

Rule 3(b) is unchanged: a later proposal to remove either surface needs the
evidence it asks for and a deprecation in a tagged v2 or v3 release.

### 2026-12-07 — 3.0 scope, late removals, internal restructuring

The owner decided the rest of 3.0 on 2026-12-07. The design, its evidence and
the work breakdown are in
[the consolidated design note](https://github.com/studio-design/gesso/blob/main/docs/research/2026-12-07-v3-consolidated-design.md)
(not shipped in the package);
tracking issue [#874](https://github.com/studio-design/gesso/issues/874).

1. **Scope and order.** The additive checks that the 2026-11-15 work order put
   in beta.4 ship in 3.0, after the internal restructuring. GA waits for them.
   This confirms owner decision 2 of 2026-11-15.
2. **Late removals (rule 3).** Four surfaces are removed in 3.0:
   `OpenApiValidationResult::failure()` called without issues; a body that is
   not a `DecodedBody` passed to the request or response validator; the static
   `OpenApiCoverageTracker::recordRequest()`, `recordResponse()`,
   `getCovered()` and `computeCoverage()`; and the Pest expectations
   `toMatchOpenApiResponseSchema` and `toMatchOpenApiRequestSchema`. Each
   removal merges into `main` only after 2.12.0 is tagged with its notice,
   ledger entry and `UPGRADING.md` row. 2.12.0 is released only when its
   deprecation counts survive PHPUnit's static backup and the library, its
   stub templates, its examples and its docs raise none of its own notices.
   Rule 3(b) evidence is recorded per surface in the research note; the Pest
   rename rests on the owner's decision.
3. **Rule 5, internal restructuring.** Authorized by owner decision without
   the benchmark-or-bug bar, for a closed list: the `RunState` holder for
   run-level tracker slots and deprecation counts; `SpecRepository` behind
   `OpenApiSpecLoader`, with `using()` for the named CLI commands; the
   strict-required and coverage-baseline evaluator methods; one
   coverage-target predicate. Conditions:
   - `@internal` only;
   - behaviour-identical as measured in the research note, whose fixture
     policy is part of this rule;
   - named exceptions F0, F1, F2, F3 and F5, each with a test and an
     `UPGRADING.md` line;
   - benchmark tolerances of ±3% per call and ±1% peak memory;
   - sidecar and JSON formats byte-compatible.
4. **Still not authorized.** A package split; an `opis/json-schema` major
   without evidence; rewriting the validators or the coverage engine;
   changing how configured values are normalised; changing how Laravel's
   per-test settings reach the validators.
5. **Non-goals narrowed (owner decision 2 of 2026-11-01).** ADR 0004's "spec
   generation" non-goal becomes "automatic generation or application of a
   spec". "An Overlay merge engine" stands. `gesso suggest` may emit an
   OpenAPI Overlay whose actions are each backed by named observations from a
   run and marked with an applicability level. It writes `overlay: 1.0.0`
   with `update` and `remove` actions unless a later decision needs more. It
   never applies an Overlay and never edits a spec.
6. **Release window, added gate.** CI is green on PHPUnit 12 and 13, Pest 4
   and 5, and PHP 8.3 to 8.6. The `phpunit/phpunit >=14` conflict is widened
   in a 3.x minor once a lane is green.

### 2026-12-17 — an authorization probe passes the inclusion criterion (#778)

[#778](https://github.com/studio-design/gesso/issues/778) asked whether an
object-level authorization check is "part of checking an implementation
against its spec". It is, under three conditions, and the criterion's wording
does not change.

OpenAPI has no vocabulary for ownership, so "user B must not read user A's
object" cannot be derived from a spec. What a spec does declare is that an
operation's answer depends on the caller (`security`) and that it addresses
one object (a path parameter). The check stays inside that:

1. Only operations whose effective `security` demands credentials are probed,
   by the same rule as `ignored_auth`. A spec with no `security` gets no
   probes.
2. Only operations with a path parameter are probed.
3. The suite supplies only what the spec cannot express: the two identities
   and the identifier of an object the first one owns. `authenticateUsing()`
   already supplies credentials on the same terms.

The expected answer (`403` or `404`) comes from outside the spec, as the
`Allow` header of `unsupported_method` (RFC 9110) and the `409`/`429` of
`positive_data_acceptance` already do.

This does not make Gesso a security scanner. A probe whose target set does not
come from the spec (injection payloads, rate limits, SSRF) fails the second
half of the criterion and stays out.

### 2026-12-18 — PHPStan type aliases pass the inclusion criterion (#738)

`gesso phpstan:aliases` writes PHPStan `typeAliases` derived from a spec's
component and response schemas. It passes both halves of ADR 0004's
criterion: it is a batch step like `stubs`, and its output lets a static
analyser check the code that builds a response against the spec. It is not
spec generation: nothing is derived into the spec. Three conditions keep it
inside the criterion: a schema with no exact type is listed as not generated,
never widened; PHPStan stays a development dependency; Gesso never runs
PHPStan.

### 2026-12-25 — changes that could only be made before GA

The owner decided on 2026-12-25 that nothing found in the review of 3.0 before
GA is held for v4: waiting has no value, because each item changes a default, a
meaning or a promise and would otherwise need a major. Each sub-issue of
[#874](https://github.com/studio-design/gesso/issues/874) in the beta.7
milestone holds its evidence, prior art and design. Recursive schemas (#1142,
#1143, #1144) are in the same milestone; they are an addition under rule 1 and
need no amendment.

1. **Within rule 2.** `validation.skip_response_codes` defaults to `[]`: an
   undocumented 5xx fails like any undocumented status and a documented one is
   validated. `OpenApiPsr7Validator` reads the two configured skip lists.
2. **Beyond rule 2, authorized by this amendment.**
   - A missed `coverage.min_coverage` fails the run unless `strict` is `false`.
   - `spec.names` and `spec.default` derive from each other; the built-in name
     `front` is gone, and selecting no spec is an error. The derivation changes
     how configured values are normalised, which the 2026-12-07 amendment did
     not authorize; this amendment does, for these two keys.
   - A response with no passing observation and at least one failing one has the
     coverage state `violated` and does not count as covered.
3. **Promises narrowed.** None of these removes a surface, so rule 3 does not
   apply.
   - `docs/versioning.md` gains an experimental tier for `traffic:check`,
     `suggest`, `phpstan:aliases`, `gesso:rules`, `fuzz:export` and their keys,
     files and codes, and for `fuzz.cache_memory_mb` and
     `validation.schema_cache_kb`. No stable release shipped them.
   - Constructors of the result, report and plan objects Gesso creates are no
     longer covered. No constructor changes in 3.0 because of this.
   - Sidecars stop being a compatibility surface: the merge is promised to read
     only sidecars written by its own version. 3.0 adds no cutoff and still
     reads every envelope-10 sidecar, so rule 3(a) and the zero-notice guarantee
     are untouched.
   - `schema_pointer` may run through `/$defs/<name>`; `schema_origin` is the
     stable location of the declaring schema.
4. **The zero-notice guarantee.** Items 1 and 2 change behaviour that no v2
   release announced. A changed default or meaning is neither a removal nor a
   rename, so the guarantee in
   [docs/versioning.md](../versioning.md#deprecation-policy) never covered it;
   that page now says so. Each has an `UPGRADING.md` section, and
   `gesso config:migrate` writes the v2 value (`strict => false`,
   `skip_response_codes => ['5\d\d']`, `names => ['front']`) where it can detect
   a v2 source. It cannot detect a project already on `gesso.php` or on a 3.0
   beta; those read `UPGRADING.md`.
5. **Release window.** GA waits for these changes; they merge before
   3.0.0-beta.7. For these items only, this supersedes the scope rule under
   [Release window](#release-window) ("an item not ready when the gates hold
   moves to v3.1 or v4.0; it does not extend the window"). The rule stands for
   everything else.
6. **Still out.** ADR 0005 names do not change. The accepted v2 spellings
   ([#523](https://github.com/studio-design/gesso/issues/523)) stay until 4.0.
   The built-in request-downgrade defaults stay different per entry point
   (2026-12-07). A package split, and an `opis/json-schema` major without
   evidence, stay unauthorized.

### 2026-12-31 — the framework traits validate by default

The owner decided on 2026-12-31 that three defaults change before GA, beyond
rule 2 ([#1206](https://github.com/studio-design/gesso/issues/1206)):
`laravel.auto_assert`, `laravel.auto_validate_request` and
`laravel.auto_inject_dummy_credentials` are `true`.

- **Why now.** A suite with the trait and no assertion was green whatever the
  application returned. After GA the change would need a major.
- **Why the credentials.** A test that uses `actingAs()` sends none, so request
  validation alone would fail every test of a secured operation. The other
  Laravel package that validates by default does the same.
- **Unknown paths still fail.** A path scope would be additive and can follow.
- **Migration.** `UPGRADING.md` has a section, and `gesso config:migrate` writes
  the v2 values for a Laravel project in which it finds a v2 source. As with the
  2026-12-25 items, it cannot detect a project already on `gesso.php`.
- **Symfony.** `symfony.auto_assert` and `symfony.auto_validate_request` change
  with them, and `symfony.auto_inject_dummy_credentials` is new for the sake of
  `loginUser()`. No v2 release has the trait, so nothing migrates.
- **Release window.** GA waits for this change, on the terms of item 5 of the
  2026-12-25 amendment.
