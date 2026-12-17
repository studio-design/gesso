# Test index recording benchmark

Measured on 2026-12-17 with PHP 8.5.12 (ARM64, `pcre.jit` off, no opcache).
"main" is 06e58985, the branch adds `coverage.test_index` (#1015). Both sides
ran the same scripts in alternation on one machine, and each value is the
median of the per-run medians, in microseconds per call.

## Off: the default

`benchmarks/validate-response.php 5000`, ten runs per side. "Noise" is the
difference between the medians of main's odd and even runs.

| Extension | Validator | Kind | main | branch | Difference | Noise |
|---|---|---|---:|---:|---:|---:|
| not booted | reused | request | 17.42 | 17.25 | -0.9% | 2.3% |
| not booted | reused | response | 25.30 | 25.54 | +0.9% | 1.2% |
| not booted | fresh | request | 18.31 | 18.33 | +0.1% | 3.2% |
| not booted | fresh | response | 27.53 | 27.83 | +1.1% | 1.9% |
| booted | reused | request | 17.36 | 17.11 | -1.4% | 3.0% |
| booted | reused | response | 14.37 | 14.56 | +1.4% | 2.0% |
| booted | fresh | request | 18.22 | 18.41 | +1.0% | 0.3% |
| booted | fresh | response | 15.55 | 15.70 | +1.0% | 0.2% |

`benchmarks/test-index.php 20000` "off" row, twenty runs per side: main
14.58, branch 14.64 (+0.4%); main's odd and even runs differ by 2.1%.

With the setting off, a validator reads the tracker once when it is built and
checks one flag per response.

## On

`benchmarks/test-index.php 20000`, ten runs, branch only. It validates one
`GET /pets` 200 response through `OpenApiResponseValidator::validate()`, with a
new validator per call as the framework adapters build them.

| Mode | µs per call |
|---|---:|
| off | 14.75 |
| on, same test | 15.02 |
| on, new test | 17.80 |

"on, same test" is the steady state of a suite: a test validating a response
it already validated costs one array lookup, about 0.3 µs. "on, new test"
names a different test on every call after the response already holds the
20 kept tests, so every call sorts 21 identifiers and drops one: about 3 µs,
the worst case, paid at most once per test and response.

The index holds at most 20 class and method names per declared response, so
its memory is bounded by the spec, not by the number of calls.
