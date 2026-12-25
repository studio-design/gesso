# Webhooks and callbacks

An OpenAPI document describes traffic that no request path reaches: root
`webhooks` (OpenAPI 3.1+) and the `callbacks` of an operation under `paths`.
Gesso validates them when a test names the Path Item as a **target**. The
request, the response, their headers, and the operation's security are then
checked exactly as for an operation under `paths`.

```php
use Studio\Gesso\OpenApiPathItem;

OpenApiPathItem::webhook('newPet');
OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');
```

`callback()` takes the method and the literal `paths` key of the operation
that declares the callback, the callback's name under `callbacks`, and the
expression key of the Callback Object, as written in the spec. The expression
is a key, not a URL: it is never evaluated.

With a target, the request path is not matched. The operation is the target
Path Item's operation for the request's method; the real URL still appears in
the `Reproduce:` line of a failure.

## Receiving webhooks

Your application exposes a URL; the provider's spec describes what arrives
there. Load the provider's spec as a named spec and point the test at the
webhook.

### Laravel

`withOpenApiTarget()` applies to the next HTTP call. That call's request and
response are validated against the target whether or not `auto_validate_request`
and `auto_assert` are on:

```php
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\OpenApiPathItem;

#[OpenApiSpec('stripe')]
public function test_payment_webhook(): void
{
    $this->withOpenApiTarget(OpenApiPathItem::webhook('payment_intent.succeeded'))
        ->postJson('/webhooks/stripe', $payload, ['Stripe-Signature' => $signature])
        ->assertOk();
}
```

`withoutRequestValidation()` and `withoutResponseValidation()` still drop a
side. A webhook whose operation declares no `responses` is validated on the
request side only:

```php
$this->withOpenApiTarget(OpenApiPathItem::webhook('petDeleted'))
    ->withoutResponseValidation()
    ->postJson('/webhooks/pets', $payload);
```

Dummy credentials (`laravel.auto_inject_dummy_credentials`) are not injected
for a target: send the signature or key the webhook's `security` requires.

### Symfony

Every assertion takes `target:`:

```php
$this->assertOpenApiRequest($request, target: OpenApiPathItem::webhook('newPet'));
$this->assertOpenApiExchange($client, target: OpenApiPathItem::webhook('newPet'));

// Without a request, the method alone is enough.
$this->assertOpenApiResponse($response, method: 'POST', target: OpenApiPathItem::webhook('newPet'));
```

### PSR-7

The `OpenApiAssertions` trait and `OpenApiPsr7Validator` take the same
trailing `target:` on every method:

```php
$this->assertOpenApiExchange($request, $response, OpenApiPathItem::webhook('newPet'));

$result = (new OpenApiPsr7Validator('stripe'))->validateRequest($request, target: OpenApiPathItem::webhook('newPet'));
```

The framework-independent validators take it too:
`OpenApiRequestValidator::validate(..., target:)` and
`OpenApiResponseValidator::validate(..., target:)`.

## Sending webhooks and callbacks

Your application sends the webhook or calls the callback URL; your own spec
describes it. Fake the receiver with the HTTP client fakes and every outgoing
request is validated against the target, then answered from its operation:

```php
// Laravel
Http::fake(OpenApiHttpFake::respond('front', target: OpenApiPathItem::webhook('newPet')));

// Symfony
$client = new MockHttpClient(OpenApiHttpFake::respond('front', target: OpenApiPathItem::webhook('newPet')));
```

A status override is keyed by the method and the address:
`['POST #/webhooks/newPet' => 500]`. An operation without `responses` cannot
be faked: `respond()` fails as it does for any operation with no 2xx response.
`OpenApiFakeResponse::for(..., target:)` builds one response directly.

## Addresses

A target reports an address where a matched path template would appear: in
`matchedPath()`, in `ValidationIssue::$path`, in the validation JSON `path`,
in failure headers, and in violation baseline entries. The address is `#`
followed by the [RFC 6901](https://www.rfc-editor.org/rfc/rfc6901) JSON
Pointer to the Path Item, with only `~` and `/` escaped (`~0`, `~1`):

| Target | Address |
| --- | --- |
| `webhook('newPet')` | `#/webhooks/newPet` |
| `callback('POST', '/streams', 'onData', '{$request.query.callbackUrl}/data')` | `#/paths/~1streams/post/callbacks/onData/{$request.query.callbackUrl}~1data` |
| `callback('COPY', '/files', 'onCopied', '{$request.header.X-Callback}')` | `#/paths/~1files/additionalOperations/COPY/callbacks/onCopied/{$request.header.X-Callback}` |

A fixed method uses its lower-case field name; any other method is an OpenAPI
3.2 `additionalOperations` entry, matched with its exact spelling. Two webhooks
delivered to the same URL therefore keep distinct baseline fingerprints.

## Diagnostics

A target the spec does not declare fails like an unmatched path, naming the
missing part — the webhook, the parent path or operation, the callback, or the
expression — and listing what is declared. A `webhooks` target in an OpenAPI
3.0 document fails: webhooks need OpenAPI 3.1+. A malformed node on the way
(a scalar Path Item, a callback map that is not an object) is a spec error,
and [`gesso doctor`](doctor.md) reports the same node as a `structure` error.

The doctor inspects webhooks and callbacks like `paths` and counts their
operations and responses. An `in: path` parameter on one of them is an error
in both: there is no path template to fill it.

## Coverage

Every webhook operation and every callback operation is a row of the
[coverage report](coverage.md), with its address as the path:

```text
POST #/webhooks/newPet
POST #/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1data
```

The rows follow the same rules as the `paths` rows. A response is covered when
a test validates it successfully against the target, so a receiving-side test (Laravel
`withOpenApiTarget()`, Symfony and PSR-7 `target:`) covers it. A sending-side
fake (`OpenApiHttpFake` with a target) validates the outgoing request only:
the row shows as request-only (`·`) and its responses stay uncovered, as they
do for a faked `paths` operation. List them in the
[coverage baseline](coverage-baseline.md) when the suite only sends. An
operation that declares no responses can be request-only at best, so it never
counts as fully covered.

[`coverage:gate`](coverage-gate.md) indexes the same rows: a changed webhook or
callback response needs a test that covers it. A callback is declared inside
its parent operation, so a change to that declaration also puts the parent
operation's responses in scope. Webhooks of an OpenAPI 3.0 document, nested callbacks, and callback keys
starting with `x-` are not rows; a malformed webhook or callback node is left
out with a warning.

## Limits

- Runtime expressions are not evaluated, so the URL a callback is sent to is
  not checked against its expression.
- Callbacks declared on a webhook or callback operation (nested callbacks) are
  not addressable; the doctor reports them as `skipped`.
- Explorers, the SDK round-trip harness, stubs, Laravel route parity, and the
  Pest expectations take no target.
- Laravel and Symfony validate only the methods of the `HttpMethod` enum; a
  custom-method callback is reachable through the PSR-7 adapter and the
  validators.
- A `webhooks` map whose keys are `"0"`, `"1"`, … decodes as a list and is
  rejected as malformed.
