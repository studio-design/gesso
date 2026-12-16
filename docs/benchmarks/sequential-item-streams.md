# Sequential item stream benchmark

Measured on 2026-12-16 with PHP 8.5.12 (ARM64, macOS) and opis/json-schema
2.6.3. "Before" is `main` at 75489923, "after" is the change for issue #1008;
both ran the same script, which validates through the public validators.

A body of an OpenAPI 3.2 sequential media type with an `itemSchema` used to be
split and decoded as a whole before the first item was validated. Now each
record is decoded, validated and dropped before the next one is read. The items
are kept only when a sibling `schema` has to judge them as one array.

## Extra peak memory

MiB above the memory in use before the call, which already includes the raw
body. Every body is valid, so no diagnostics are retained. The table shows the
response validator; the request validator is within 0.001 MiB of it on every
row. The 1 MiB record comes on top of the record count.

| Format | Body | Records | Before | After |
|---|---|---:|---:|---:|
| NDJSON | items | 1 | 0.007 | 0.007 |
| NDJSON | items | 10 | 0.009 | 0.007 |
| NDJSON | items | 1,000 | 0.515 | 0.007 |
| NDJSON | items | 10,000 | 5.282 | 0.007 |
| NDJSON | items | 100,000 | 51.565 | 0.007 |
| NDJSON | 1 MiB record first | 1,000 | 2.523 | 2.013 |
| NDJSON | sibling schema | 10,000 | 8.994 | 4.649 |
| JSON text sequence | items | 1 | 0.007 | 0.007 |
| JSON text sequence | items | 10 | 0.009 | 0.007 |
| JSON text sequence | items | 1,000 | 0.523 | 0.007 |
| JSON text sequence | items | 10,000 | 5.358 | 0.007 |
| JSON text sequence | items | 100,000 | 52.328 | 0.007 |
| JSON text sequence | 1 MiB record first | 1,000 | 2.531 | 2.013 |
| JSON text sequence | sibling schema | 10,000 | 9.067 | 4.649 |
| Server-sent events | items | 1 | 0.007 | 0.007 |
| Server-sent events | items | 10 | 0.009 | 0.007 |
| Server-sent events | items | 1,000 | 0.546 | 0.007 |
| Server-sent events | items | 10,000 | 5.684 | 0.007 |
| Server-sent events | items | 100,000 | 55.091 | 0.007 |
| Server-sent events | 1 MiB record first | 1,000 | 4.100 | 3.018 |
| Server-sent events | sibling schema | 10,000 | 9.070 | 4.726 |

- With `itemSchema` alone, the peak no longer depends on the number of records.
- It follows the largest record instead: a 1 MiB record costs two to three
  times its size, for the record's text and its decoded value.
- With a sibling `schema` it still grows with the number of records. It is
  about half of what it was, because the decoded items are no longer copied
  before they are validated.

## Time

Microseconds per call. Each figure is the median of seven runs of the script.
The runs alternated between the two checkouts.

| Format | Body | Records | Request, before | Request, after | Response, before | Response, after |
|---|---|---:|---:|---:|---:|---:|
| NDJSON | items | 1 | 10.2 | 10.1 | 9.2 | 9.2 |
| NDJSON | items | 10 | 30.0 | 29.1 | 28.6 | 28.4 |
| NDJSON | items | 1,000 | 2,047 | 2,087 | 2,073 | 2,091 |
| NDJSON | items | 10,000 | 20,750 | 20,318 | 20,642 | 20,460 |
| NDJSON | items | 100,000 | 219,447 | 205,523 | 215,265 | 206,275 |
| NDJSON | 1 MiB record first | 1,000 | 3,254 | 3,235 | 3,230 | 3,184 |
| NDJSON | sibling schema | 10,000 | 23,050 | 20,624 | 22,164 | 20,592 |
| JSON text sequence | items | 1 | 10.2 | 10.0 | 9.0 | 9.0 |
| JSON text sequence | items | 10 | 29.9 | 28.9 | 29.3 | 27.8 |
| JSON text sequence | items | 1,000 | 2,060 | 2,037 | 2,059 | 2,019 |
| JSON text sequence | items | 10,000 | 20,964 | 20,060 | 20,587 | 20,046 |
| JSON text sequence | items | 100,000 | 215,234 | 209,013 | 224,000 | 205,707 |
| JSON text sequence | 1 MiB record first | 1,000 | 3,239 | 3,271 | 3,303 | 3,202 |
| JSON text sequence | sibling schema | 10,000 | 22,542 | 20,401 | 23,152 | 20,803 |
| Server-sent events | items | 1 | 10.4 | 10.3 | 9.8 | 9.3 |
| Server-sent events | items | 10 | 31.2 | 30.5 | 30.4 | 29.2 |
| Server-sent events | items | 1,000 | 2,189 | 2,218 | 2,207 | 2,135 |
| Server-sent events | items | 10,000 | 22,392 | 21,756 | 22,126 | 21,249 |
| Server-sent events | items | 100,000 | 227,805 | 212,367 | 228,672 | 215,628 |
| Server-sent events | 1 MiB record first | 1,000 | 3,277 | 2,796 | 3,167 | 2,837 |
| Server-sent events | sibling schema | 10,000 | 24,304 | 21,689 | 25,350 | 21,829 |

The change per row is between −14.7% and +1.9%; four of the 42 rows are slower
by 0.9% to 1.9%. The machine was not idle: a second set of seven "before" runs,
interleaved with the others, differed from the first by −7.2% to +4.2%. The
four slower rows are inside that range.

Reproduce locally:

```bash
php benchmarks/sequential-item-streams.php 100000
```

The argument leaves out the rows with more records than that. To compare two
revisions, copy the script into the other checkout and alternate the runs.
