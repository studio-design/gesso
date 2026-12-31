# Named contract checks

Schema validation cannot see protocol-level contract holes. Named checks probe
them directly, mirroring [Schemathesis check names][schemathesis-checks] where
behavior matches. The pipeline is opt-in per check, deterministic under
`seed`, and collects every result before you assert — one run reports all
holes, not just the first.

The checks live in `Studio\Gesso\Contract\`; they consume generated cases from
`Studio\Gesso\Fuzz\` (`ExploredCase`, `ExploredOperation`), never the
reverse. The `Studio\Gesso\Fuzz\` spellings of the checks were removed in 3.0.

```php
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\OpenApiContractChecks;
use Studio\Gesso\Fuzz\ExploredCase; // still Fuzz\: a generated case

$summary = OpenApiContractChecks::run('petstore', seed: 7)
    ->checks([
        ContractCheck::IgnoredAuth,
        ContractCheck::MissingRequiredHeader,
        ContractCheck::UnsupportedMethod,
        ContractCheck::NegativeDataRejection,
        ContractCheck::PositiveDataAcceptance,
    ])
    ->dispatchUsing(fn (ExploredCase $case): int => $this->send($case)->getStatusCode())
    ->report();

self::assertSame([], $summary->failures, $summary->describeFailures());
```

Probes are written in `QuerySyntax::OpenApi` by default. A dispatcher that
hands `$case->uri()` to a PHP application (Laravel `call()`, Symfony
`Request::create()`) adds `->querySyntax(QuerySyntax::Php)`, or PHP reads an
exploded array as its last element; see
[how parameters are written](fuzzing.md#how-parameters-are-written).

| Check | Probe | Default pass statuses |
|---|---|---|
| `ignored_auth` | per operation with an effective `security` requirement: the valid request with no credentials, then again with credentials the API cannot have issued | `401`, `403` |
| `missing_required_header` | per `required: true` header parameter: the valid request with that one header omitted, gated behind a 2xx control request; state-changing methods need `dispatchIsolatedUsing()` | any `4xx` |
| `unsupported_method` | one deterministically chosen undocumented method per documented path | `405`, with an `Allow` header |
| `negative_data_rejection` | per operation: five requests that each break one schema keyword of the valid request, gated behind a 2xx control request; state-changing methods need `dispatchIsolatedUsing()` | any `4xx` |
| `positive_data_acceptance` | per operation: the valid request | any `2xx` or `3xx`, `401`, `403`, `404`, `409`, `429` |
| `object_level_authorization` | per secured operation with a path parameter: the valid request for an object the first identity owns, sent as a second identity, gated behind a 2xx control request as the first; state-changing methods need `dispatchIsolatedUsing()` | `403`, `404` |

`dispatchUsing()` may return an `int` status, a PSR-7 response, or any object
exposing `getStatusCode(): int` (Symfony `Response`, Laravel `TestResponse`).
The same `includeTags()`/`excludePaths()`/… filters and
`setUpUsing()`/`authenticateUsing()`/`tearDownUsing()` hooks as whole-spec
[exploration](fuzzing.md) apply; a path is probed when at least one of its documented
operations passes the filters. `ignored_auth` is the one exception to
`authenticateUsing()`: its probes deliberately bypass the hook, because
handing them credentials is exactly what the check exists to prevent.
`object_level_authorization` sends its probe through
`authenticateSecondIdentityUsing()` instead, and is the only check that reads
it or `ownedObjectUsing()`.

Override an expectation per check with
`expectedStatuses(ContractCheck::UnsupportedMethod, [405, 404])` for frameworks
that answer unknown methods with 404, or
`expectedStatusClasses(ContractCheck::IgnoredAuth, [4])` to accept any client
error. Either call replaces the check's whole default expectation, so
`expectedStatuses(ContractCheck::MissingRequiredHeader, [400])` means exactly
400 — the default `4xx` class no longer widens it.

### Automatic validation

A dispatcher may send its requests through a test case that validates every
exchange (`auto_assert` / `auto_validate_request` with the Laravel or Symfony
trait). While a check sends a request that the API must refuse, the trait does
not validate the request, and it ignores an answer whose method or status the
spec does not document. A documented refusal, such as a `401` with a schema, is
still validated and counted in the coverage. So are the requests that the API
must accept: the control requests and `positive_data_acceptance`.

### `ignored_auth`

An operation is probed when its effective `security` — operation-level if
declared, root-level otherwise — actually demands credentials. `security: []`
and a requirement list containing an empty `{}` entry both document
unauthenticated access, so they are skipped rather than reported. Anything else
malformed is a hard error instead — reading it as "no authentication required",
or probing a declaration the runtime validator rejects, would turn a broken spec
into a green run. That covers the outer node (`security: "not-a-list"`, a scalar
requirement entry) and the inside of each entry: non-list scopes, non-string
scope items, undefined scheme names, and malformed scheme definitions. The
detection rules are the runtime validator's own
(`SecurityValidator::inspectRequirementPair()`), shared rather than
re-derived, so the two cannot disagree about which specs are broken.

The invalid-credential probe writes a placeholder into every credential
location the operation declares (all of them, so an AND-style requirement is
genuinely exercised): `Authorization: Bearer …` for `http` + `bearer`, and the
declared header / query / cookie name for `apiKey`. Those are the schemes
[request validation can locate](supported-features.md#security-schemes);
operations secured
solely by `oauth2`, `openIdConnect`, `mutualTLS`, or non-bearer `http` schemes
get the no-credential probe plus a skip for the other one, rather than a
fabricated credential in a guessed location.

The no-credential probe also strips any `apiKey` header, query, or cookie value
the generated valid case happened to carry, so it is genuinely credential-free.
It cannot, however, see credentials your own `dispatchUsing()` closure adds —
send the case as-is there. When another parameter sends the credential's query
key itself (an exploded object with an `api_key` property, or, read by PHP, a
parameter named `api.key`), the probe cannot control whether a credential is
present, so it is skipped with that reason instead of dispatched.

**Cookie credentials require dispatcher cooperation.** `apiKey` + `in: cookie`
values land in `$case->cookies`, not in a `Cookie:` request header, because
Laravel's and Symfony's test clients build their cookie bag from a separate
`SymfonyRequest::create()` argument — a header alone leaves
`$request->cookie(...)` empty. A dispatcher that drops `$case->cookies` makes
the invalid-credential probe identical to the no-credential one, and an API
that accepts any cookie value would pass. The map also holds the operation's
generated `in: cookie` parameters, so a hook that adds a cookie merges into it
(`$case->withCookies([...$case->cookies, 'session' => $token])`). Forward them:

```php
->querySyntax(QuerySyntax::Php) // `call()` reads the query with PHP's parser
->dispatchUsing(function (ExploredCase $case): int {
    // Laravel parses form fields only from `parameters`, never from raw content.
    $form = $case->contentType === 'application/x-www-form-urlencoded';

    return $this->call(
        $case->method->value,
        $case->uri(),
        $form && $case->body !== null ? $case->bodyAsFormFields() : [],
        $case->cookies,      // <- not optional for cookie-secured operations
        [],
        $this->transformHeadersToServerVars(['Content-Type' => $case->contentType, ...$case->wireHeaders()]),
        !$form && $case->body !== null ? $case->bodyAsString() : null,
    )->getStatusCode();
})
```

### `missing_required_header`

One probe per `required: true` `in: header` parameter, each omitting exactly
that header so the failure names the one that was not enforced.
`Accept`/`Content-Type`/`Authorization` parameter declarations are excluded:
per OAS 3.x §4.7.12.1 they are ignored, and content negotiation and security
schemes own them. Operations that declare no required header are skipped with
a reason, and so is a required `Host` header, which the HTTP client supplies
(with `QuerySyntax::Php`, also `User-Agent`, `Accept-Language`, and
`Accept-Charset`, which `Request::create()` fills in).

The default expectation is the `4xx` class rather than a status list, because
frameworks answer a missing required header with 400, 406, 422, or a
scheme-specific 401/403 — pinning one of them would report framework choice as
contract drift.

Accepting a family that wide is only sound with a control: each operation first
dispatches the **unmutated** valid case, and the omission probes run only when
that control answers a 2xx. Without it, an operation that never enforces the
header would score green because the request was rejected for an unrelated
reason — no credentials configured, a missing fixture, a 404. A 3xx does not
qualify either: Laravel answers an unauthenticated non-JSON request with a 302
to the login page, and comparing the omission probes against that redirect
proves nothing. When the control does not return 2xx, the operation is skipped
with its status in the reason, so use `setUpUsing()` / `authenticateUsing()` to
make the valid request succeed. The control counts toward
`$summary->dispatchedProbes`.

**State-changing methods are skipped by default.** On `POST` / `PUT` / `PATCH`
/ `DELETE`, the control request's own effect can answer the probes that follow
it — a duplicate create is a 409, an already-deleted resource is a 404, and
both sit inside the accepted 4xx class — so the status cannot distinguish them
from real header enforcement.

Nothing observable from inside the plan tells an isolated dispatcher from a
leaky one. Repeating the control does not: an idempotent create answers 201
twice and still leaves the row behind, so the next probe collides with it.
General hooks do not either — `setUpUsing()` / `tearDownUsing()` may exist for
authentication, logging, or fixtures, and a no-op one proves nothing. So the
decision is the caller's, stated on the dispatcher that has to honour it:

```php
->dispatchIsolatedUsing(fn (ExploredCase $case): int => $this->send($case)->getStatusCode())
```

`dispatchIsolatedUsing()` registers the dispatcher **and** promises that every
dispatch starts from state indistinguishable from the one before it — a
transaction rolled back around each call, a database refreshed per call, a
fixture rebuilt per call. Only make that promise where the isolation is really
implemented; the plan cannot check it. `dispatchUsing()` is the same dispatcher
without the promise, and leaves state-changing methods skipped with the reason
naming this method (calling it after `dispatchIsolatedUsing()` withdraws the
promise). `GET` and `QUERY` are safe methods (RFC 9110 §9.2.1) and are probed
either way.

### `unsupported_method`

Probe construction: candidates are the explorer-supported methods (`GET`,
`POST`, `PUT`, `PATCH`, `DELETE`, `QUERY`) minus every method the path
documents — fixed fields and `additionalOperations` keys, matched
case-sensitively, so a (spec-invalid but runtime-honored) `"PUT"` entry
under `additionalOperations` removes `PUT` from the candidates while a
custom `"copy"` entry removes nothing. OpenAPI 3.2 `additionalOperations`
are never probed themselves (case-sensitive custom methods). Concrete path
parameters are generated from a documented operation of the same path; the
probe sends no body, query, or headers, so only path-parameter
generatability gates it — a documented operation whose required request
body is not JSON (for example a form-encoded OAuth token endpoint) does
not prevent the probe. The per-operation checks such as `ignored_auth` do
send a body; a form-encoded one is synthesized, so send it with
`$case->contentType` and `$case->bodyAsFormFields()` (as Laravel / Symfony
request parameters) or `$case->bodyAsString()` (as raw content). When the concrete probe URI is also an instance
of a different documented template (`/members/me` alongside
`/members/{member_id}`), methods documented by that colliding template are
excluded too — the application would route the probe to the documented
operation, so a failure there would be a false positive. Paths where every
explorable method is documented, where every remaining candidate collides
with another template, or where no documented operation's path parameters
can be generated, appear in `$summary->skips` with a reason.

A 405 also has to carry the `Allow` header listing the methods the path
supports (RFC 9110 §15.5.6); without it the probe fails with that reason. The
header is read when `dispatchUsing()` returns a PSR-7 response or an object
with Symfony-style `headers` (Symfony `Response`, Laravel `TestResponse`); a
dispatcher that returns only the status is checked on the status alone.

Two caveats: `HEAD`/`OPTIONS`/`TRACE` are outside the explorer's method set
and are not probed, and a probe response cannot pass normal response
validation (its method is undocumented by definition), so the dispatcher must
not call `assertOpenApiResponse()` on it. See
[automatic validation](#automatic-validation) for the Laravel and Symfony
traits.

### `negative_data_rejection`

Five requests per operation, each the valid request with one schema keyword
broken: a body property of the wrong type, a string below its `minLength`, a
missing required query parameter, and so on — the generator of
[negative exploration](fuzzing.md#negative-cases-and-reduction). The failure
names the broken location and keyword, as in `[invalid body/name: minLength]`.
An operation with nothing to break (no body or parameters with constraints) is
skipped with a reason.

Like `missing_required_header`, the probes are scored only after the unmutated
valid request answers a 2xx, so a 4xx means the input was rejected rather than
the request, and state-changing methods are skipped unless the dispatcher was
registered with `dispatchIsolatedUsing()`. Unlike Schemathesis, a 5xx is not
accepted: a server error on invalid input is a failure here.

### `positive_data_acceptance`

One valid request per operation, which the API must not reject. Besides a
2xx or 3xx, the default accepts the answers a valid request still gets for
reasons the schema does not cover: `401` and `403` (credentials), `404` (a
generated identifier that does not exist), `409` (a conflict), and `429` (rate
limiting). Use `setUpUsing()` / `authenticateUsing()` to turn those into a 2xx
where the suite can, or `expectedStatusClasses(ContractCheck::PositiveDataAcceptance, [2])`
to require one. Unlike Schemathesis, a 5xx is a failure.

### `object_level_authorization`

User B must not read user A's object ([OWASP API1:2023, Broken Object Level
Authorization](https://owasp.org/API-Security/editions/2023/en/0xa1-broken-object-level-authorization/)).
OpenAPI cannot say who owns what, so the suite supplies the two identities and
an object the first one owns; the spec decides which operations qualify
([ADR 0007, 2026-12-17 amendment](adr/0007-v3-scope-and-release-window.md#2026-12-17--an-authorization-probe-passes-the-inclusion-criterion-778)):

```php
use Studio\Gesso\Fuzz\ExploredOperation;

$summary = OpenApiContractChecks::run('shop', seed: 7)
    ->checks([ContractCheck::ObjectLevelAuthorization])
    ->authenticateUsing(function (): void {
        $this->actingAs($this->alice);
    })
    ->authenticateSecondIdentityUsing(function (): void {
        $this->actingAs($this->bob);
    })
    ->ownedObjectUsing(fn (ExploredOperation $op): ?array => match ($op->operationId) {
        'showOrder' => ['orderId' => $this->aliceOrder->id],
        default => null,
    })
    ->dispatchUsing(fn (ExploredCase $case): int => $this->send($case)->getStatusCode())
    ->report();
```

Per operation, in order — each step that does not hold records a skip:

1. Its effective `security` demands credentials, by the same rule as
   [`ignored_auth`](#ignored_auth); a malformed declaration is a hard error.
2. Its path template has a parameter.
3. `authenticateUsing()`, `authenticateSecondIdentityUsing()`, and
   `ownedObjectUsing()` are all registered. Without them nothing is dispatched.
4. A state-changing method needs `dispatchIsolatedUsing()`.
5. `ownedObjectUsing()` returns a value for every path parameter, keyed by
   placeholder name, addressing an object the first identity owns, or null to
   skip the operation. It runs once per operation, outside `setUpUsing()` /
   `tearDownUsing()`. A missing or unknown name, or a value that is not a
   non-empty scalar, throws `InvalidArgumentException`: a generated value
   would address an object nobody owns.
6. The control — the valid request with those values — is sent as the first
   identity and must answer 2xx.
7. The probe sends the same request as the second identity:
   `setUpUsing()`, `authenticateSecondIdentityUsing()`, the dispatch,
   `tearDownUsing()`. `authenticateUsing()` does not run for it.

Only `403` and `404` pass. A `401` fails too: the second identity is signed in,
so the API refused the credentials rather than the object.

Limits:

- The verdict is the status alone. An object both identities may read, or a
  `200` with the object's data withheld, fails; exclude the operation with
  `excludeOperations()` or widen `expectedStatuses()`.
- The plan cannot tell whether the second identity is really a different
  user; that is the suite's side of the contract. Nor does it check where the
  returned identifiers route: a value that turns `/members/{id}` into the
  documented `/members/me` probes that operation instead.
- Only path parameters address the object, and the plan never creates one: it
  does not follow links from a create operation.


`ContractCheckFailure::describe()` names the check, the operation, the mutation
the probe dispatched, the expected and actual status, and a replayable curl
command:

```text
ignored_auth: GET /orders/{orderId} (showOrder) [no credentials] — expected 401 or 403, got 200
  Curl: curl -X GET '/orders/42'
```

Every reason a probe was not dispatched lands in `$summary->skips` as a
`ContractCheckSkip` carrying the check, path, method (null for path-level
skips), and an explanation. Nothing is dropped silently — a check that found no
work says so.

### Compared with Schemathesis

Check names match [Schemathesis][schemathesis-checks] so cross-tool
documentation and CI dashboards line up, and the probes match its behavior:
`ignored_auth` sends two extra requests per operation (no credentials, then
invalid ones), `unsupported_method` expects 405, and
`missing_required_header` expects a client error. Deliberate differences: Gesso accepts 403 alongside 401 for `ignored_auth`
(many PHP frameworks answer an unauthenticated request with 403), and neither
`negative_data_rejection` nor `positive_data_acceptance` accepts a 5xx.
`object_level_authorization` asks Schemathesis's question, but the identities
and the owned object come from hooks rather than configuration, and the
verdict is the status only. The
`Allow` header on a 405 is asserted, as in Schemathesis. The rest of the Schemathesis check
catalog (`use_after_free`, `ensure_resource_availability`,
`max_response_time`, and the response-conformance family) is out of scope here;
response conformance is what `OpenApiResponseValidator` and the coverage
tracker already cover.

[schemathesis-checks]: https://schemathesis.readthedocs.io/en/stable/reference/checks/
