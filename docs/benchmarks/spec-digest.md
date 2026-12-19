# Spec digest benchmark

Measured on 2026-12-17 with PHP 8.5.12 (ARM64, `pcre.jit` off, no opcache),
with `benchmarks/spec-digest.php`. It builds the specs of
`benchmarks/spec-load-split.php` (N resources, 5 operations each), once as one
bundled file and once with every component schema in a file of its own, and
takes the median of five rounds.

- **Load**: a cold `OpenApiSpecLoader::load()`, for scale.
- **Load + digest, cold**: a cold load followed by the digest.
- **Digest, warm**: the digest of a spec the loader already holds. This is
  what `coverage.spec_digest` adds to a run: the digest is computed once per
  spec at the end of the run, after the coverage report has loaded the spec.

| Resources (operations) | Layout | Load (ms) | Load + digest, cold (ms) | Digest, warm (ms) |
|---|---|---:|---:|---:|
| 100 (500) | bundled | 17.1 | 24.4 | 7.7 |
| 100 (500) | split | 15.8 | 22.8 | 7.6 |
| 400 (2,000) | bundled | 82.9 | 119.6 | 34.1 |
| 400 (2,000) | split | 92.9 | 138.8 | 38.1 |

Both layouts give the same digest at each size, as the script prints. The
digest walks the resolved tree once, as `coverage:gate` does, so its cost
grows with the size of the resolved operations: about 17 µs per operation,
once per spec per run (once per spec per worker in a parallel run).

## Default off

With `coverage.spec_digest` off, the default, nothing is computed and the
assertion path is unchanged; the end of the run checks one flag.
`benchmarks/validate-response.php 5000`, run twelve times each, alternating
origin/main (06e58985), this branch, and origin/main again to show the noise,
medians in µs per call:

| Extension, validator, kind | main | branch | main again | branch / main | main again / main |
|---|---:|---:|---:|---:|---:|
| not booted, reused, request | 17.4 | 17.2 | 17.3 | 0.986 | 0.993 |
| not booted, reused, response | 25.5 | 25.4 | 25.3 | 0.994 | 0.992 |
| not booted, fresh, request | 18.5 | 18.5 | 18.6 | 0.998 | 1.004 |
| not booted, fresh, response | 27.2 | 27.3 | 27.6 | 1.004 | 1.017 |
| booted, reused, request | 17.5 | 17.3 | 17.5 | 0.988 | 0.997 |
| booted, reused, response | 14.4 | 14.7 | 14.5 | 1.021 | 1.008 |
| booted, fresh, request | 18.5 | 18.2 | 18.3 | 0.983 | 0.990 |
| booted, fresh, response | 15.8 | 15.8 | 15.5 | 1.001 | 0.983 |

The branch stays within the spread of main against itself.

## Reproduce

```bash
php benchmarks/spec-digest.php 100
php benchmarks/spec-digest.php 400
php benchmarks/validate-response.php 5000
```
