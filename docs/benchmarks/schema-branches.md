# Schema branch recording benchmark

Measured on 2026-12-07 with PHP 8.5.12 (ARM64, `pcre.jit` off, no opcache)
and opis/json-schema 2.6.3, with `benchmarks/schema-branches.php`. "main" is
1446d83, the revision the change for issue #742 started from; it has no
recording, so only its "off" rows exist.

The script generates an OpenAPI 3.1 spec whose `Pet` schema has three
nullable locations (`nickname`, `email`, `owner.displayName`) and validates a
single `Pet` and a 100-item list of them through the public response
validator, building a new validator for every call as the framework adapters
do. Times are the median of five batches of 2,000 calls, in microseconds per
call.

| Body | main | Recording off | Recording on |
|---|---:|---:|---:|
| Single object | 22.9 | 23.5 | 33.0 |
| 100-item list | 1,399.3 | 1,390.1 | 1,738.2 |

With `coverage.schema_branches` off, the default, the validator checks one
flag and does nothing else; the off rows match main within run-to-run noise.

With it on, every JSON body is copied before validation (opis writes
`default` values into the body it validates, and the copy keeps them out of
the observation), and every accepted body is walked once more against its
schema: about 10 µs for the single object and about 3.5 µs per list item,
roughly 40% more than validating the single object and a quarter more for the
list. Neither step validates anything, so the cost grows with the size of the
body and the schema, not with the number of nullable locations. It reads
the schema the validator already resolved and keeps no body values; the
tracker holds one row per nullable location per response.

Reproduce with:

```bash
php benchmarks/schema-branches.php 2000
```
