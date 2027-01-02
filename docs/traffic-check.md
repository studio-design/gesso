# Recorded traffic check

> **Experimental.** `gesso traffic:check` may change or be removed in a 3.x minor release;
> see [Experimental surfaces](versioning.md#experimental-surfaces).

`gesso traffic:check` replays the requests and responses your test suite
validated against two versions of the spec: the base branch's and this
branch's. It fails when an exchange that the base spec accepted no longer
holds under this branch's spec. Such a change breaks a client that worked
yesterday, and the suite has already sent the exchange that proves it.

Each finding stands on a recorded exchange. The command never compares the
two specs with each other, so a spec change that no test exercised reports
nothing. For a rule-based breaking-change diff between two specs, use a
dedicated tool such as [oasdiff](https://github.com/oasdiff/oasdiff).

## Record, then check

1. Set [`coverage.traffic_dir`](configuration.md#recorded-traffic) in
   `gesso.php`. Each test process then writes the exchanges it validated,
   redacted, to that directory.
2. Run the suite.
3. Run the check with the base branch's spec:

```bash
git show origin/main:openapi.json > /tmp/base.json

vendor/bin/gesso traffic:check \
  --base-spec=/tmp/base.json \
  --spec=openapi.json
```

The base spec is loaded like the runtime loader loads it, so local `$ref`s
resolve relative to its own directory. The `git show` redirect above only
works for a spec without local `$ref`s. For a split spec, check out the whole
base tree with `git worktree add /tmp/base origin/main` and pass
`--base-spec=/tmp/base/openapi/root.yaml`.

```text
[Gesso] traffic:check: 3 exchanges recorded for spec "pets", 3 checked against both specs, 2 failing findings.

  FAIL [GSO418]  GET /pets/{id}  response 200 application/json: /name is no longer declared (1 exchange)
  FAIL [GSO418]  POST /pets  request 201 application/json: the base spec accepts it, this spec rejects it (1 exchange)
        [/] The required properties (tag) are missing
```

## What fails

Exchanges with the same operation, kind, status, content type, change, and
pointer are reported as one finding with a count.

| Change | When | Fails |
|---|---|---|
| `rejected_by_head` | The base spec accepts the exchange and this spec rejects it, including when this spec no longer has the operation or status. | Yes, [`GSO418`](failure-codes.md#gso418) |
| `rejected_by_base`, response | The base spec rejects the response and this spec accepts it, such as a response enum value added to the spec. A client written against the base spec may not handle it. | Yes, [`GSO419`](failure-codes.md#gso419) |
| `rejected_by_base`, request | This spec accepts a request the base spec rejected. Existing clients keep working. | No, listed only |
| `undeclared_in_head` | Both specs accept the response, but it carries a property this spec no longer declares. | Yes, [`GSO418`](failure-codes.md#gso418) |

Accepting means the validator passed or skipped the exchange. A request that
your test answered with a status listed in
`validation.skip_request_validation_response_codes` (`422` and `400` by
default) is skipped, so a negative test does not report the invalid request
it sent on purpose.

`undeclared_in_head` uses the same check as
[strict additional properties](strict-additional-properties.md): it finds a
removed property even when the schema does not set `additionalProperties:
false`. With `additionalProperties: false`, the removal is a
`rejected_by_head` finding instead.

The validators use `spec.strip_prefixes`, `validation.skip_response_codes`,
`validation.skip_request_validation_response_codes`, and
`validation.enforce_discriminator` from `gesso.php`, as the suite did.

## What is not checked

The summary counts these exchanges. None of them fails the command.

- **The body was not recorded.** The recorder keeps only JSON and
  `application/x-www-form-urlencoded` bodies. It drops a body that would make
  the line exceed 64 KiB or cannot be encoded as JSON, and keeps no body when
  the adapter could not tell whether one was sent. Such an exchange is not checked at all: it is not
  treated as passing.
- **The base spec does not declare the operation or status.** The exchange
  belongs to an operation this branch adds, so there is nothing to break.
- **The spec has a broken `$ref`.** Nothing is recorded for it: the recorder
  cannot tell every `format: password` name, and this command does not load
  such a spec. `gesso doctor` lists the references to fix.
- **A failure at a redacted value.** The recorder replaces credential-like
  values with `<redacted>`. A validation failure at such a value, such as a
  `format: uuid` token, says nothing about the real value, so it is ignored.
  The rest of the exchange is still checked.

## Options

| Flag | Description |
|---|---|
| `--base-spec=<path>` | Spec as it looks on the base branch. Required. |
| `--spec=<path>` | Spec as it looks on this branch. Required. |
| `--traffic-dir=<dir>` | Directory the suite recorded into. Defaults to `coverage.traffic_dir` from `gesso.php`. |
| `--spec-name=<name>` | Spec name the exchanges were recorded under. Defaults to the `--spec` filename without its extension. Exchanges of other specs are ignored. |
| `--format=text\|json` | Default `text`. |
| `--output-file=<path>` | Write the report there instead of stdout. The parent directory must exist. |
| `--config=<path>` | [`gesso.php`](configuration.md) to read the settings above from. Defaults to `./gesso.php` when present. |

## Machine-readable output

`--format=json` prints one document with `schema_version` (currently `1`),
`tool`, `spec`, `summary`, and `findings`. See the
[CLI reference](cli.md#trafficcheck-json) for an example and
[`schemas/traffic-check.v1.schema.json`](schemas/traffic-check.v1.schema.json)
for the JSON Schema.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | No finding fails. Request changes that only this spec accepts may be listed. |
| `1` | At least one finding fails. |
| `2` | Invalid usage, a spec that cannot be read, a missing or empty traffic directory, no exchange recorded for the spec name (the message lists the recorded names), a line that is not valid JSON or was written by another Gesso version, or an unwritable `--output-file`. |

A traffic directory with no exchange for the spec exits `2`, not `0`, so a CI
job whose recording was switched off does not pass silently.

## In CI

The recorder appends and never deletes, so remove the directory before the
suite runs. Otherwise exchanges from an earlier run are checked too.

### Record and check in the same job

The suite runs against this branch, and the check compares its exchanges with
the base spec. This catches a spec change the implementation does not
follow, and a response change the base spec forbids.

```php
// gesso.php
return [
    'coverage' => [
        'traffic_dir' => getenv('CI') ? 'build/gesso-traffic' : null,
    ],
];
```

```yaml
name: Recorded traffic

on: pull_request

jobs:
  traffic:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
        with:
          fetch-depth: 0

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.3'

      - run: composer install --no-interaction --no-progress

      - run: rm -rf build/gesso-traffic

      - run: vendor/bin/phpunit

      - name: Check recorded traffic against the base spec
        run: |
          git worktree add /tmp/base "origin/${{ github.base_ref }}"
          vendor/bin/gesso traffic:check \
            --base-spec=/tmp/base/openapi.json \
            --spec=openapi.json
```

### Replay the base branch's traffic

When a pull request removes a property from the spec and the implementation
together, its own suite no longer sends that property, and the same-job check
sees nothing. To catch that, record on the base branch and replay those
exchanges in the pull request:

1. On pushes to `main`, run the suite with recording on and upload
   `build/gesso-traffic` as an artifact with a short `retention-days`.
2. In the pull request job, download the latest artifact from `main` into
   `build/base-traffic` and run
   `vendor/bin/gesso traffic:check --base-spec=/tmp/base/openapi.json --spec=openapi.json --traffic-dir=build/base-traffic`.

The files hold request and response bodies. Read the
[warning in the configuration reference](configuration.md#recorded-traffic)
before uploading them anywhere.

## Related

- [Spec patch coverage gate](coverage-gate.md) — fail when a change touches an
  operation no test covers. The two compose: the gate makes sure a changed
  operation is exercised, this check makes sure the exercised exchanges
  still hold.
- [Strict additional properties](strict-additional-properties.md) — fail on
  response properties the spec does not declare, within one spec.
