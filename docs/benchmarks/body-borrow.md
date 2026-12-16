# Validating a decoded JSON body without a copy

Measured on 2026-12-16 with PHP 8.5.12 (NTS, ARM64, `pcre.jit` off, no opcache
on the CLI) and opis/json-schema 2.6.3 on an Apple M4 Pro. "main" is 75489923,
"after" is the change for issue #1009.

The JSON body validators used to convert every body into a new object graph
before validation. They now use the body itself when that conversion would only
copy it: every array is a list and every object is exactly a `stdClass`, as
`json_decode()` leaves them. The check reads the value and does not trust how
the body was passed in, so associative arrays, anywhere in the body, and
subclasses of `stdClass` are still converted.

The body is `{"nickname":"x","items":[{"role":"member"}, …]}` against the
`body-defaults` fixture, whose schema declares a `default` for both properties.
Strict and schema-branch recording are off. "adapter" decodes with the
`HttpFoundationBody::json()` that the Laravel and Symfony adapters use, and
"associative" is `DecodedBody::present(json_decode($raw, true))`.

## Additional peak memory

Of one validation, on top of the decoded body. Requests and responses differ by
less than 0.4 KiB, so the table gives the request. `fromJsonValue()` and the
adapter are the same.

| Items | Body | main | after |
|---:|---|---:|---:|
| 50,000 | `fromJsonValue()`, adapter | 23.354 MiB | 2.013 MiB |
| 50,000 | associative | 23.346 MiB | 23.346 MiB |
| 20,000 | `fromJsonValue()`, adapter | 9.702 MiB | 1.013 MiB |
| 20,000 | associative | 9.694 MiB | 9.694 MiB |
| 10 | `fromJsonValue()`, adapter | 13.1 KiB | 8.2 KiB |
| 10 | associative | 13.1 KiB | 13.1 KiB |
| 1 | `fromJsonValue()`, adapter | 8.0 KiB | 7.0 KiB |
| 1 | associative | 8.0 KiB | 8.0 KiB |

## Time

Median of nine interleaved runs per side, each the median of five rounds. Large
bodies are in ms for the validation alone, small bodies in µs per call with the
decode. "Noise" is a second set of main runs against the first. The machine was
busy (load average about 15 on 14 cores), so differences of 2 to 3% mean nothing.

| Items | Body | Kind | main | after | Δ | Noise |
|---:|---|---|---:|---:|---:|---:|
| 50,000 | `fromJsonValue()` | request | 142.12 | 132.12 | -7.0% | -0.3% |
| 50,000 | `fromJsonValue()` | response | 139.79 | 133.92 | -4.2% | -0.3% |
| 50,000 | adapter | request | 140.46 | 131.86 | -6.1% | -0.5% |
| 50,000 | adapter | response | 142.06 | 133.08 | -6.3% | -1.2% |
| 50,000 | associative | request | 140.50 | 142.03 | +1.1% | -0.8% |
| 50,000 | associative | response | 139.29 | 138.03 | -0.9% | +0.9% |
| 20,000 | `fromJsonValue()` | request | 54.98 | 52.91 | -3.8% | -0.6% |
| 20,000 | `fromJsonValue()` | response | 54.48 | 52.68 | -3.3% | +1.7% |
| 20,000 | adapter | request | 54.86 | 53.48 | -2.5% | +0.5% |
| 20,000 | adapter | response | 54.60 | 52.47 | -3.9% | -0.9% |
| 20,000 | associative | request | 54.97 | 53.97 | -1.8% | -2.1% |
| 20,000 | associative | response | 53.10 | 53.34 | +0.5% | +2.8% |
| 10 | `fromJsonValue()` | request | 43.09 | 43.31 | +0.5% | -0.2% |
| 10 | `fromJsonValue()` | response | 42.98 | 42.83 | -0.3% | +0.8% |
| 10 | adapter | request | 43.96 | 43.37 | -1.3% | +0.0% |
| 10 | adapter | response | 44.00 | 43.71 | -0.7% | -0.9% |
| 10 | associative | request | 43.10 | 43.68 | +1.3% | +0.2% |
| 10 | associative | response | 43.17 | 43.24 | +0.2% | -0.6% |
| 1 | `fromJsonValue()` | request | 17.51 | 17.34 | -1.0% | +0.7% |
| 1 | `fromJsonValue()` | response | 17.62 | 17.35 | -1.5% | -0.4% |
| 1 | adapter | request | 18.08 | 18.03 | -0.3% | +0.5% |
| 1 | adapter | response | 17.87 | 17.80 | -0.4% | +0.6% |
| 1 | associative | request | 17.55 | 17.83 | +1.6% | -0.6% |
| 1 | associative | response | 17.23 | 17.57 | +2.0% | +1.3% |

The changed step on its own is too small to see in a whole validation. In µs
per call, median of nine interleaved processes, with
`{"items":[{"role":"member","id":1}, …]}`:

| Value | main | after |
|---|---:|---:|
| decoded objects, 1 item | 0.309 | 0.210 |
| decoded objects, 10 items | 1.494 | 0.994 |
| decoded objects, 50,000 items | 11,266 | 5,465 |
| associative, 1 item | 0.322 | 0.311 |
| associative, 10 items | 1.551 | 1.237 |
| associative, 50,000 items | 10,355 | 8,944 |
| `null` | 0.028 | 0.058 |
| 50,000 decoded objects, then one associative array | 7,980 | 12,651 |

The last row is the worst case: the whole body is read before the one value that
needs the conversion is found. It adds about 5 ms to a validation of about 140 ms,
and only a body that mixes both shapes by hand can reach it.

Reproduce locally:

```bash
php benchmarks/body-borrow.php 50000 3000
```
