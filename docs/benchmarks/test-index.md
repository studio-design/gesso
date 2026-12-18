# Test index recording benchmark

Measured on 2026-12-18 with PHP 8.5.12 (ARM64, `pcre.jit` off, no opcache).
"main" is 06e58985, the branch adds `coverage.test_index` (#1015). Each round
ran main, the branch, then main again, from sibling checkouts in one
directory, with the 1-minute load average under 8. Values are the median over
the rounds, in microseconds per call; "main again" shows how far two runs of
the same code land apart.

## Off: the default

With the setting off the extension leaves the test-index slot empty. A
response validator reads it in the same slot lookup it already makes for the
schema-branch tracker, and checks it for `null` once per response.

`benchmarks/validate-response.php 5000`, 20 rounds:

| Extension | Validator | Kind | main | main again | branch | branch vs main |
|---|---|---|---:|---:|---:|---:|
| not booted | reused | request | 17.14 | 17.02 | 17.14 | +0.4% |
| not booted | reused | response | 25.19 | 25.41 | 25.20 | -0.4% |
| not booted | fresh | request | 18.24 | 18.02 | 18.03 | -0.6% |
| not booted | fresh | response | 27.10 | 27.18 | 27.28 | +0.5% |
| booted | reused | request | 17.00 | 17.17 | 17.27 | +1.1% |
| booted | reused | response | 14.20 | 14.47 | 14.41 | +0.5% |
| booted | fresh | request | 18.09 | 17.93 | 18.29 | +1.5% |
| booted | fresh | response | 15.48 | 15.54 | 15.58 | +0.5% |

The request path is the same code on both sides, so its ±1.5% is the spread
between the two checkouts. The booted, fresh response row alone, 30 rounds:
main 15.44 and 15.43, branch 15.42.

## On

`benchmarks/test-index.php 20000`, 12 rounds. It validates one `GET /pets`
200 response through `OpenApiResponseValidator::validate()`, with a new
validator per call as the framework adapters build them.

| Mode | main | branch |
|---|---:|---:|
| off | 14.60 | 14.37 |
| on, same test | | 14.97 |
| on, new test | | 17.83 |

"on, same test" is the steady state of a suite: a test validating a response
it already validated costs one array lookup, about 0.6 µs. "on, new test"
names a different test on every call after the response already holds the
20 kept tests, so every call sorts 21 identifiers and drops one: about 3.5 µs,
the worst case, paid at most once per test and response.

The index holds at most 20 class and method names per declared response, so
its memory is bounded by the spec, not by the number of calls.
