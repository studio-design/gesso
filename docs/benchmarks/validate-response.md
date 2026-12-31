# Validate-response benchmark

The baseline that the 3.0 internal restructuring is held to (item A1 of the
[2026-12-07 design note](https://github.com/studio-design/gesso/blob/main/docs/research/2026-12-07-v3-consolidated-design.md#7-how-behaviour-identical-is-measured)):
a PR that moves the run state or the spec loader attaches before and after
numbers from this script. The tolerances are ±3% per call and ±1% peak memory.

Measured on 2026-12-07 with PHP 8.5.12 (NTS, ARM64, `pcre.jit` off, no
opcache on the CLI) and PHPUnit 13.4.8, on an Apple M4 Pro (14 cores, 24 GB).
Each result is the median of five rounds of 1,000 calls. Each row runs in a
process of its own, so the peak memory is that row's process.

The machine was otherwise idle (1-minute load average 2.7 to 3.0). The table
gives each row's median of three back-to-back runs of the script. Every row
stayed within ±2.0% of its median across the three runs, inside the ±3%
tolerance. Peak memory did not vary between runs.

| Extension | Validator | Kind | µs per call | Peak memory (MiB) |
|---|---|---|---:|---:|
| not booted | reused | request | 15.8 | 5.94 |
| not booted | reused | response | 22.4 | 5.93 |
| not booted | fresh | request | 17.5 | 5.94 |
| not booted | fresh | response | 25.8 | 5.93 |
| booted | reused | request | 16.1 | 9.59 |
| booted | reused | response | 13.5 | 9.40 |
| booted | fresh | request | 17.8 | 9.59 |
| booted | fresh | response | 15.1 | 9.40 |

The call validates `POST /v1/pets` of `tests/fixtures/specs/petstore-3.0.json`:
the request with a query parameter and a JSON body, the response as a `201`
JSON body. Both must validate (a skip or a failure stops the script), and both
record coverage through `validate()`.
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

The script passes its own `pcre.jit`, `opcache.enable_cli`, `opcache.jit` and
`memory_limit` to the processes that measure, and prints them in its first
line. To measure under other settings, give them as `-d` options to this command.

## On pull requests

The Benchmarks workflow runs every `benchmarks/*.php` on the base and the head
of a pull request that touches `src/`, one of those scripts or `composer.json`:
on one runner, interleaved, three runs per side, with smaller arguments than the
defaults. The job summary gives the medians and the change per metric. Run
against itself ten times, unchanged code moved peak memory by 0.00% on every
row. Nine time values in ten moved by less than 2.2%, but one moved by 22%
([run](https://github.com/studio-design/gesso/actions/runs/52907183922)). So
only the peak memory of this script's rows fails the job, above +1%; time is
reported, not gated. Run the job again before trusting a single slow row. The
check is not required. To compare locally, check out the base and the head in
two directories with paths of the same length, copy the head's
`benchmarks/*.php` into the base, and run
`php scripts/compare-benchmarks.php <base> <head>`.
