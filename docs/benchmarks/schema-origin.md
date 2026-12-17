# Schema origin benchmark

Issue #790 makes the resolver write `x-studio-gesso-schema-origin` on each
substituted `$ref` target and each `components.schemas` entry, so a schema
violation can name where the failing schema was declared. The validator reads
the marker only when it reports a violation; a passing validation does no
extra work. This page holds the change to the validation and spec-load
baselines.

Measured on 2026-12-18 with PHP 8.5.12 (NTS, ARM64, `pcre.jit` off, no
opcache on the CLI) on an Apple M4 Pro (14 cores, 24 GB). "Before" is the
parent branch (the validation JSON contract, where `schema_origin` is always
`null`), "after" is this change. Each script ran in rounds that alternate
before, after and before again, and the table gives the median across rounds.
"Noise" is the second before run against the first: the same code, so a gap
of that size means nothing. The machine was shared with other work (1-minute
load average 4 to 13), which widens the noise.

## Validation

`benchmarks/validate-response.php` and `benchmarks/schema-location-cache.php`,
9 rounds. Times are µs per call.

| Case | Before | After | After / before | Noise |
|---|---:|---:|---:|---:|
| not booted, reused, request | 16.86 | 17.01 | 1.009 | 1.027 |
| not booted, reused, response | 24.99 | 25.13 | 1.006 | 1.003 |
| not booted, fresh, request | 18.17 | 17.96 | 0.989 | 0.976 |
| not booted, fresh, response | 26.97 | 26.55 | 0.984 | 1.005 |
| booted, reused, request | 16.92 | 16.94 | 1.001 | 1.004 |
| booted, reused, response | 14.41 | 14.38 | 0.998 | 0.986 |
| booted, fresh, request | 17.76 | 18.05 | 1.016 | 1.004 |
| booted, fresh, response | 15.40 | 15.54 | 1.009 | 0.998 |
| 10-item list response, one operation | 174.3 | 173.0 | 0.992 | 1.009 |
| single-item response, one operation | 30.82 | 30.80 | 0.999 | 1.005 |
| 4 query and 2 header parameters, one operation | 36.69 | 36.61 | 0.998 | 1.008 |
| JSON request body, one operation | 26.64 | 26.57 | 0.997 | 1.008 |
| 10-item list response, cycling | 178.9 | 176.0 | 0.983 | 1.016 |
| 4 query and 2 header parameters, cycling | 36.66 | 37.53 | 1.024 | 1.040 |

Peak memory of the validate-response rows grows by 8 to 11 KB (0.1 to 0.2%):
the markers on the petstore schemas.

The parsed-schema cache budgets the serialized size of each schema, so
the marker makes an entry a little larger. In the cycling rows, whose 900
schema locations sit just past the budget, the cache holds 828 schemas
instead of 846; the times stay within noise.

## Spec load

`benchmarks/spec-load-shared-schema.php` and `benchmarks/spec-load-split.php`
with their default sizes, 21 rounds. Times are ms per load.

| Spec | Before | After | After / before | Noise | Retained before | Retained after |
|---|---:|---:|---:|---:|---:|---:|
| shared schema, bundled | 13.26 | 13.32 | 1.005 | 0.985 | 3.37 MB | +320 B |
| shared schema, split | 10.64 | 10.94 | 1.029 | 1.039 | 3.30 MB | +264 B |
| shared schema and `{}`, bundled | 15.56 | 15.67 | 1.007 | 1.025 | 3.61 MB | +328 B |
| shared schema and `{}`, split | 12.67 | 13.05 | 1.031 | 1.031 | 3.61 MB | +272 B |
| distinct inline schemas | 17.10 | 18.25 | 1.067 | 1.020 | 9.35 MB | +0 B |
| small | 0.0955 | 0.0998 | 1.045 | 1.000 | 23.5 KB | +320 B |
| 100 resources, bundled | 14.20 | 14.73 | 1.037 | 1.040 | 3.78 MB | +28.6 KB |
| 100 resources, split | 13.18 | 13.53 | 1.027 | 1.046 | 3.23 MB | +27.7 KB |

Retained memory grows by one marker per distinct `$ref` target and component
schema: 0.8% on the 100-resource spec. Schemas with the same origin share one
marker array.

`distinct` has no `$ref`, so its only new work is removing an authored
marker from each node. Across four runs of this table its ratio ranged from
0.96 to 1.07; timed in one process, resolving and normalizing that document
changed by 1%. `small` loads in about 0.1 ms, so its 4.5% is about 4 µs per
load, paid once per spec and process.

Before the measurements above, three costs were removed: building each
pointer through `explode()` when it needs no escaping, calling `realpath()`
on the local ref root at every load (now remembered per root), and walking
every marker in the shape normalizer.

Reproduce locally, alternating the two checkouts:

```bash
php benchmarks/validate-response.php
php benchmarks/schema-location-cache.php
php benchmarks/spec-load-shared-schema.php
php benchmarks/spec-load-split.php
```
