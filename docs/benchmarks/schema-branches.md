# Schema branch recording benchmark

Measured on 2026-12-07 with PHP 8.5.12 (ARM64, `pcre.jit` off, no opcache)
and opis/json-schema 2.6.3, with `benchmarks/schema-branches.php`. "main" is
7bb9bc5, which records the `nullable` kind only; "#857" adds the `array` and
`property` kinds. Both columns ran the same script; for main, its `src/` was
loaded in place of the branch's.

The script generates an OpenAPI 3.1 spec and validates each body through the
public response validator, building a new validator for every call as the
framework adapters do. Times are the median of five batches of 200 calls, in
microseconds per call.

- `Pet` has three nullable locations, five optional properties (one in a
  nested object) and one array, as a single object and as a 100-item list. Every outcome the bodies do not
  show can be proven.
- `WideN` has one required `id` and N optional `{"type": "integer",
  "minimum": 1}` properties the bodies leave out, so no value is ever proven
  possible for them. "skipped": the properties declare no `example`, and the
  observer does not try a zero value `minimum` could reject. "bad example":
  each declares `example: 0`, which is tried, and rejected, on every call.

Three modes: "off" is the default; "on" keeps one tracker for all calls, as a
test run does, so an outcome proven once is not proven again; "first" starts
every call with an empty tracker, so every proof runs again (the cost of the
first response of each endpoint).

| Body | main off | main on | main first | #857 off | #857 on | #857 first |
|---|---:|---:|---:|---:|---:|---:|
| Pet, single object | 25.5 | 36.7 | 35.5 | 24.2 | 39.7 | 128.1 |
| Pet, 100-item list | 1,413.6 | 1,747.8 | 1,883.9 | 1,405.5 | 1,871.1 | 10,453.3 |
| Wide10 skipped, single | 11.7 | 13.1 | 13.1 | 11.6 | 21.1 | 20.7 |
| Wide10 skipped, 100-item list | 297.7 | 374.8 | 372.3 | 300.6 | 563.9 | 579.0 |
| Wide100 skipped, single | 13.5 | 17.0 | 17.1 | 13.5 | 90.0 | 82.9 |
| Wide100 skipped, 100-item list | 466.0 | 787.9 | 794.6 | 474.9 | 2,461.1 | 2,570.6 |
| Wide10 bad example, single | 11.3 | 12.7 | 12.8 | 12.0 | 93.9 | 90.5 |
| Wide10 bad example, 100-item list | 297.2 | 379.1 | 367.6 | 294.3 | 3,567.4 | 3,519.1 |
| Wide100 bad example, single | 13.8 | 16.8 | 17.7 | 14.6 | 986.2 | 969.2 |
| Wide100 bad example, 100-item list | 472.5 | 765.6 | 754.3 | 481.2 | 48,576.2 | 49,472.5 |

With `coverage.schema_branches` off, the default, the validator checks one
flag and does nothing else; the off columns match within run-to-run noise.

With it on, every JSON body is copied before validation (opis writes
`default` values into the body it validates, and the copy keeps them out of
the observation) and walked once more against its schema. For the `Pet`
bodies in a running suite ("on") that is about 15 µs for the single object
and about 4.7 µs per list item, against about 11 µs and 3.3 µs on main.

Each outcome a body did not show costs one validation of a changed copy of
the whole body until it is proven, because a change in one place can fail
anywhere (`uniqueItems` on an ancestor, `dependentRequired`). The
first `Pet` response pays six of them: about 0.1 ms for the single object
and 9 ms for the list, once per response of each endpoint.

A location whose other outcome cannot be proven is tried again on every
response, since another body (or another worker) may prove it; remembering
the failure would make a sequential run and the same work split across
workers disagree. Without the zero-value rule, the "skipped" bodies cost what
the "bad example" rows show: one whole-body validation per such property and
response: 3.6 ms instead of 0.56 ms for the 100-item Wide10 list, and 49 ms
instead of 2.5 ms for Wide100. The observer now tries a type's zero value only when
the schema has no keyword that could reject it (`format`, `pattern`,
`minimum`, `minLength`, `required`, `writeOnly`, …), so these cost only the
walk (rows "skipped"). What still pays on every response is a declared
`const` / `enum` / `default` / `example` the schema does not accept there,
(`gesso doctor` reports an `example` its schema rejects), and a property or array that
another keyword keeps on one side (`dependentRequired`, `minProperties`): one
whole-body validation each.

## Objects at their `maxProperties` (#1012)

Measured on 2026-12-16 with the same PHP, opis and `pcre.jit` settings.
"main" is 75489923; both sides ran the same script in alternation, and each
value is the median of seven runs (lists: 30 calls per batch; single objects,
in a separate run: 400).

"full parent" declares a valid `example: 1` on each optional property, but
each object holds two properties under `maxProperties: 2`. Adding a third
fails whatever its value, so the observer no longer tries it. "Proofs" counts
the whole-body validations one "first" response adds.

| Body | main proofs | #1012 proofs | main off | #1012 off | main on | #1012 on | main first | #1012 first |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Pet, single | 6 | 6 | 25.0 | 25.3 | 40.6 | 41.1 | 133.4 | 135.9 |
| Pet, list | 7 | 7 | 1,469.0 | 1,474.2 | 1,909.6 | 1,925.7 | 10,906.3 | 10,841.6 |
| Wide10 skipped, single | 0 | 0 | 11.5 | 11.7 | 21.2 | 21.4 | 20.6 | 20.8 |
| Wide10 skipped, list | 1 | 1 | 315.7 | 308.5 | 575.5 | 576.3 | 607.5 | 591.7 |
| Wide100 skipped, single | 0 | 0 | 13.5 | 13.6 | 90.8 | 91.4 | 80.9 | 81.1 |
| Wide100 skipped, list | 1 | 1 | 507.6 | 517.7 | 2,612.1 | 2,536.2 | 2,653.9 | 2,585.0 |
| Wide10 bad example, single | 10 | 10 | 11.6 | 11.6 | 96.2 | 95.0 | 94.2 | 95.2 |
| Wide10 bad example, list | 11 | 11 | 313.7 | 313.5 | 3,752.5 | 3,698.7 | 3,765.2 | 3,692.3 |
| Wide100 bad example, single | 100 | 100 | 13.4 | 13.5 | 992.3 | 992.2 | 982.5 | 996.0 |
| Wide100 bad example, list | 101 | 101 | 503.4 | 483.5 | 52,451.6 | 51,832.1 | 52,551.3 | 52,195.8 |
| Wide10 full parent, single | 10 | 0 | 12.1 | 12.2 | 92.1 | 21.2 | 91.0 | 20.2 |
| Wide10 full parent, list | 11 | 1 | 340.8 | 342.3 | 4,109.0 | 651.4 | 4,045.2 | 671.1 |
| Wide100 full parent, single | 100 | 0 | 14.0 | 14.0 | 971.4 | 87.2 | 955.6 | 74.0 |
| Wide100 full parent, list | 101 | 1 | 544.0 | 531.9 | 56,194.0 | 2,889.3 | 55,883.3 | 2,912.1 |

The proof left in each "Wide" list is the empty list. "bad example" still pays
for every property: whether a value fits its schema is left to the whole-body
validation. The other rows match within noise: main against a second run of
itself differed by up to 3.3% in these rows.

## `enum` values (#867)

Measured on 2026-12-18 with the same PHP, opis and `pcre.jit` settings.
"main" is 06e58985, which does not record `enum`. main, #867 and main again
ran in turn seven times; each value is the median (lists: 30 calls per batch;
single objects, in a separate run: 400).

"Enum50" has a required `status` with a 50-value string `enum`, and the
bodies show its first value. "Enum50 pinned" declares `"a"` first and a
`maxLength: 1` that only `"a"` fits, so every proof fails, and runs again, on
every response.

| Body | main proofs | #867 proofs | main off | #867 off | main on | #867 on | main first | #867 first |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Enum50, single | 0 | 32 | 13.0 | 12.9 | 15.0 | 26.1 | 15.5 | 281.7 |
| Enum50, list | 1 | 33 | 391.2 | 398.9 | 473.7 | 523.7 | 487.8 | 12,937.5 |
| Enum50 pinned, single | 0 | 32 | 13.7 | 13.7 | 16.2 | 345.2 | 16.1 | 347.6 |
| Enum50 pinned, list | 1 | 33 | 450.8 | 453.4 | 541.1 | 14,890.0 | 549.0 | 15,492.8 |

Each declared value a body does not show costs one whole-body validation
until it is proven, and `enum` proofs share a budget of at most 32 such
validations per body (`SchemaBranchObserver::PROOF_BUDGET`). Enum50 has 49
other values, so its first response proves 32, the row stays incomplete, and
later responses pay only the walk. The pinned rows are the worst case: 32
failing validations on every response, 15 ms for the 100-item list, below the
52 ms of the Wide100 "bad example" list above.

"IntEnum2000" has a 2,000-value integer `enum`. Its values are indexed once
per body by value (numbers by their float value, so `1` and `1.0` still
match), so a response costs about 0.83 ms for the single object and 1.3 ms
for the list in "on" mode (three runs of 30 calls). Compared one by one, the
same response took about 280 ms.

The existing rows did not change. With the order alternating between main and
#867 (11 rounds, the Pet, Wide10 "bad example", Wide10 "full parent" and
Wide100 "skipped" lists; 7 rounds, the Wide100 "bad example" list), every
mode differed by -2.2% to +1.2%; in the run above, main against itself
differed by up to 4.8%.

## `oneOf` / `anyOf` branches (#867)

Measured on 2026-12-18 with the same PHP, opis and `pcre.jit` settings.
"enum" is 0ede919d, which records `enum` but not unions. enum, the union
branch and enum again ran in a rotated order seven times; each value is the
median (lists: 30 calls per batch; single objects, in a separate run: 400).

"Union3" has a required `kind` with a `oneOf` of a string, an integer and a
boolean branch, and the bodies show a string. "Union50 pinned" has 50
`const` branches and a `maxLength: 1` on the union node that only the shown
`"a"` fits: every proof matches its branch alone and then fails the whole
body, on every response. "Probes" counts the validations of one instance
against one branch that one "first" response adds.

| Body | proofs | probes | enum off | union off | enum on | union on | enum first | union first |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Union3, single | 2 | 9 | 16.1 | 16.4 | 18.0 | 35.4 | 18.1 | 72.9 |
| Union3, list | 3 | 306 | 744.4 | 729.0 | 830.9 | 1,612.6 | 852.1 | 3,097.0 |
| Union50 pinned, single | 9 | 500 | 72.6 | 76.0 | 76.9 | 1,456.5 | 78.7 | 1,435.8 |
| Union50 pinned, list | 1 | 500 | 6,734.2 | 6,606.4 | 6,838.2 | 7,935.5 | 6,777.9 | 8,089.8 |

Every instance of a union is validated against each schema branch on every
response (charged in full even when a second match ends the search), since only that tells which branch it matched: about 2.5 µs per
branch and instance here, so the Union3 list costs 0.8 ms more in "on" mode.
These validations share a budget of
512 per body (`SchemaBranchObserver::PROBE_BUDGET`), and the proofs of unseen
branches share `PROOF_BUDGET` (32 whole-body validations) with `enum`. In
Union50 pinned, the list spends the probe budget on its first ten items
and the row stays incomplete; the single object spends it on 9 proofs of 51
validations each. Both stay at about 1.1 to 1.4 ms over the validation itself,
below the 15 ms of the Enum50 pinned list and the 52 ms of the Wide100 "bad
example" list.

Bodies without a union did not change: every existing row above, in every
mode, differed from enum by -5.9% to +5.3%, and enum against itself by -7.0%
to +5.2%. The two rows at the edge (the Wide100 "bad example" list and the
Enum50 pinned single object) ran again with the order alternating, 11 rounds:
-1.2% to +1.7%. `benchmarks/validate-response.php` differed by -1.6% to +1.4%.

## Proof budget and `format` samples (#869)

Measured on 2026-12-18 with the same PHP, opis and `pcre.jit` settings.
"union" is a908def4, the previous section. union and #869 ran in alternation
seven times; each value is the median (lists: 30 calls per batch; single
objects, in a separate run: 400).

`array` and `property` proofs now share a budget of 100 whole-body validations
per body (`SchemaBranchObserver::STRUCTURE_PROOF_BUDGET`), one per candidate
value, charged whether or not an earlier response already proved the
outcome. "Wide200 bad example" is "Wide100 bad example" with 200 properties.
"Wide100 date-time" omits 100 optional `{"type": "string", "format":
"date-time"}` properties: before #869 no value was tried for them, and now
the sample `1970-01-01T00:00:00Z` is, and accepted.

| Body | union proofs | #869 proofs | union off | #869 off | union on | #869 on | union first | #869 first |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Wide100 bad example, single | 100 | 100 | 13.4 | 13.4 | 943.9 | 956.4 | 951.9 | 948.0 |
| Wide100 bad example, list | 101 | 100 | 477.1 | 482.6 | 49,742.7 | 50,253.3 | 50,198.5 | 50,319.4 |
| Wide200 bad example, single | 200 | 100 | 15.6 | 15.3 | 2,371.6 | 1,225.0 | 2,348.0 | 1,236.8 |
| Wide200 bad example, list | 201 | 100 | 663.2 | 663.7 | 140,896.2 | 70,633.4 | 139,807.6 | 71,005.1 |
| Wide100 date-time, single | 0 | 100 | 13.4 | 13.4 | 88.7 | 101.5 | 79.9 | 904.2 |
| Wide100 date-time, list | 1 | 100 | 470.9 | 477.8 | 2,451.4 | 2,505.6 | 2,468.5 | 49,935.3 |

The budget bounds the count, not the time: a response pays at most 100
whole-body validations for `array` and `property` rows and 32 for `enum` and
union rows, each as slow as validating that body. Before #869 the count
grew with the number of such locations; the Wide200 list paid 201 failing
validations, about 141 ms, on every response, and now pays 100, about 71 ms.
In the Wide100 lists the empty list takes one of the 100, so the last
property is no longer tried.

The date-time rows pay their 100 proofs once per tracker ("first"); later
responses pay the walk and about 0.13 µs more per location, to build the
sample it is charged for before the proven outcome is looked up (88.7 to
101.5 µs for the single object).

Every other row, in every mode, differed from union by -2.2% to +4.2%
(lists) and -8.5% to +2.9% (single objects); union against itself, odd
against even rounds, differed by -3.4% to +3.8% and -5.0% to +6.3%.
`benchmarks/validate-response.php` differed by -1.7% to +0.7% (union against
itself: -4.6% to +3.3%).

## Later instances (#869)

Measured on 2026-12-18 with the same PHP, opis and `pcre.jit` settings.
"budget" is 722c7190, the previous section. budget and the retry ran in
alternation seven times; each value is the median (lists: 30 calls per batch;
single objects, in a separate run: 400).

A property the first object of a location could not prove is now retried once,
on the first of the next three objects there whose keys differ. "WideN
dependent" is a 10-item list whose items have two key shapes and a `tag` that
requires every one of N optional integers (`dependentRequired`), so neither
the first item nor the retried second one can lose any of them.

| Body | budget proofs | retry proofs | budget off | retry off | budget on | retry on | budget first | retry first |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Wide10 dependent, 10-item list | 12 | 22 | 128.8 | 130.8 | 1,392.1 | 2,624.4 | 1,514.9 | 2,730.8 |
| Wide100 dependent, 10-item list | 100 | 100 | 825.8 | 824.0 | 83,198.2 | 83,244.3 | 83,169.9 | 83,291.1 |

A retry that keeps failing costs one more whole-body validation per property
and response, within `STRUCTURE_PROOF_BUDGET`: Wide100 dependent spends the
whole budget on first instances, so it pays the same 100 validations either
way. Its 83 ms comes from the body: each item carries 102 properties, so one
validation takes about 0.8 ms. The objects to retry are recorded once per
object, not once per property, and their keys compared once per location:
recording them per property slowed the walk of the Wide100 lists by about 14%.

Every other row, in every mode, differed from budget by -1.6% to +2.3%
(lists) and -2.8% to +2.9% (single objects); budget against itself, odd
against even rounds, differed by -5.1% to +4.2% and -4.0% to +5.4%.
`benchmarks/validate-response.php` differed by -2.5% to +1.2% (budget against
itself: -2.8% to +1.6%).

Reproduce with:

```bash
php benchmarks/schema-branches.php 200
```
