# Validate-response benchmark

The baseline that the 3.0 internal restructuring is held to (item A1 of the
[2026-12-07 design note](../research/2026-12-07-v3-consolidated-design.md#7-how-behaviour-identical-is-measured)):
a PR that moves the run state or the spec loader attaches before and after
numbers from this script. The tolerances are ±3% per call and ±1% peak memory.

Measured on 2026-12-07 with PHP 8.5.12 (NTS, ARM64, `pcre.jit` off, no
opcache on the CLI) and PHPUnit 13.4.8, on an Apple M4 Pro (14 cores, 24 GB).
Each result is the median of five rounds of 1,000 calls. Each row runs in a
process of its own, so the peak memory is that row's process.

**Provisional.** Other test suites were running on the machine at the
same time, with a load average of about 15. Two back-to-back runs differed by up to 25% on
one row (fresh request: 18.9 and 23.7 µs), far outside the ±3% tolerance.
Before these figures are used to judge a change, measure again on a quiet
machine and replace this table. Peak memory did not vary between runs.

| Extension | Validator | Kind | µs per call | Peak memory (MiB) |
|---|---|---|---:|---:|
| not booted | reused | request | 17.3 | 5.93 |
| not booted | reused | response | 24.7 | 5.92 |
| not booted | fresh | request | 18.9 | 5.93 |
| not booted | fresh | response | 28.3 | 5.92 |
| booted | reused | request | 17.0 | 9.59 |
| booted | reused | response | 14.4 | 9.40 |
| booted | fresh | request | 19.4 | 9.59 |
| booted | fresh | response | 16.6 | 9.40 |

The call validates `POST /v1/pets` of `tests/fixtures/specs/petstore-3.0.json`:
the request with a query parameter and a JSON body, the response as a `201`
JSON body. Both pass, and both record coverage through `validate()`.
"Reused" keeps one validator for every call. "Fresh" builds a validator per
call, the way a framework adapter does per test.
"Booted" runs the PHPUnit extension's `bootstrap()` with a `gesso.php` that
declares only the spec. The booted response is cheaper because the extension
turns strict-required and strict-additional-properties recording off when
neither mode is configured. Without the extension, recording stays on.

Reproduce locally:

```bash
php benchmarks/validate-response.php 1000
```
