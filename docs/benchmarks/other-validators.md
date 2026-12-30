# Benchmark against other validators

This page shows how much time and memory Gesso needs to validate the same
messages as
[league/openapi-psr7-validator](https://github.com/thephpleague/openapi-psr7-validator),
[osteel/openapi-httpfoundation-testing](https://github.com/osteel/openapi-httpfoundation-testing)
and [hotmeteor/spectator](https://github.com/hotmeteor/spectator). These are the
libraries that most projects would
[migrate from](../migration/from-other-validators.md). It is not a ranking of
all PHP validators: smaller ones exist that need less time per call.

In short:

- **Per validation**, league and osteel need four to six times as long as Gesso.
- **For the first verdict in a new process**, Gesso needs more than twice as
  long as league with the small and the medium document. That is 8 to 9 ms,
  which it makes up for after 30 to 40 validations. With the large document,
  Gesso and league need about the same time, and osteel twice as long.
- **Memory of that process**: Gesso needs more than league with every document,
  and more than osteel with the small and the medium one. With the large
  document, Gesso and osteel need more than PHP's default `memory_limit` of
  `128M`.
- **In a Laravel suite**, Gesso adds less time per test than Spectator, but more
  once per run. It needs more memory with the small and the medium document, and
  less with the large one.

## Results

<!-- Unchanged output of `php benchmarks/rivals/run.php` from here ... -->

- Date: 2026-12-30
- Machine: Apple M4 Pro, 14 cores, Darwin 27.2.0 arm64
- Load average: 3.6, 3.6, 3.7 before the run, 3.5, 3.5, 3.6 after it
- PHP: 8.5.12, `memory_limit=-1`, `pcre.jit=0`, `opcache.enable_cli=0`, `opcache.jit=disable`
- Gesso: v3.0.0-beta.8-14-g1ae00761
- Without a framework: `league/openapi-psr7-validator` 0.24, `devizzent/cebe-php-openapi` 1.1.6, `osteel/openapi-httpfoundation-testing` v0.15, `opis/json-schema` 2.6.3
- In Laravel: `hotmeteor/spectator` v3.0.4, `cebe/php-openapi` 1.8.0, `opis/json-schema` 2.6.3, `laravel/framework` v13.49.0, `orchestra/testbench` v11.5.1, `phpunit/phpunit` 13.4.8
- Documents: small with 5 operations in 2 KiB, medium with 100 operations in 39 KiB, large with 1,307 operations in 14,351 KiB
- Medians: of 7 rounds, 200 tests in a Laravel suite

### Time per validation

| Document | | Gesso | league | osteel |
|---|---|---:|---:|---:|
| small | response with one object (µs) | 83 | 335 | 342 |
| small | response with 100 objects (µs) | 5,299 | 32,345 | 32,066 |
| small | request (µs) | 59 | 347 | 371 |
| medium | response with one object (µs) | 84 | 334 | 344 |
| medium | response with 100 objects (µs) | 5,334 | 32,333 | 31,979 |
| medium | request (µs) | 60 | 345 | 373 |
| large | response with one object (µs) | 347 | 1,497 | 1,516 |
| large | response with 100 objects (µs) | 40,474 | 178,339 | 178,884 |
| large | request (µs) | 37 | 154 | 181 |

### First verdict in a new process

| Document | | Gesso | league | osteel |
|---|---|---:|---:|---:|
| small | time (ms) | 14.9 | 6.5 | 7.9 |
| small | peak memory (MiB) | 5.2 | 2.8 | 3.3 |
| medium | time (ms) | 17.6 | 8.7 | 12.1 |
| medium | peak memory (MiB) | 6.0 | 3.5 | 4.7 |
| large | time (ms) | 264.4 | 272.3 | 548.9 |
| large | peak memory (MiB) | 129.6 | 101.1 | 170.2 |

### In Laravel

| Document | | No validation | Gesso | Spectator |
|---|---|---:|---:|---:|
| small | time per test (ms) | 2.65 | +0.49 | +0.77 |
| small | time once per run (ms) | 137 | +23 | +12 |
| small | peak memory (MiB) | 44.8 | 49.4 | 47.5 |
| medium | time per test (ms) | 2.67 | +0.45 | +0.89 |
| medium | time once per run (ms) | 136 | +26 | +22 |
| medium | peak memory (MiB) | 44.8 | 50.2 | 48.8 |
| large | time per test (ms) | 2.67 | +0.55 | +3.26 |
| large | time once per run (ms) | 145 | +306 | +293 |
| large | peak memory (MiB) | 44.7 | 150.9 | 165.6 |

<!-- ... to here. -->

All times are CPU time, user and system together, so that other programs on the
machine disturb them less.

## What is measured

### Documents and messages

All three documents are OpenAPI 3.0. The script generates the small and the
medium one: orders of a shop, with five operations for each resource. The large
one is [GitHub's description of its REST API](https://github.com/github/rest-api-description),
pinned by commit and checked by its SHA-256.

There are two responses, one with a single object and one with a list of 100
objects, and one request with a path parameter, a query parameter and a JSON
body. The small and the medium document get the same messages, so these rows show
what the size of the document costs. The messages for the large document are
GitHub's own examples. They have other schemas, so do not compare its rows with
the others.

### Without a framework

Each library runs in a process of its own, through the API that its README
shows: `OpenApiPsr7Validator` for Gesso, `getResponseValidator()` and
`getRoutedRequestValidator()` for league, and `Validator::validate()` for osteel.

- **Time per validation** is the mean of many calls with one validator, after a
  warm-up.
- **First verdict in a new process** is the time to load Composer's autoloader
  and the document and to validate the response with one object. PHP's own start
  is not included. The peak memory is `memory_get_peak_usage()` at that point.

### In Laravel

Spectator needs Laravel, so it is compared with Gesso's Laravel adapter. The
same Testbench suite runs without validation, with Gesso and with Spectator.
Each test starts the application and sends one JSON request, and both libraries
validate the request and its response. Gesso runs with its PHPUnit extension,
which is [a step of its setup](../setup.md#2-configure-the-phpunit-extension).
Spectator's coverage extension is optional and is off.

The times for Gesso and Spectator, marked with `+`, are what they add to the
suite without validation.

- **Time per test** is the mean of the tests after the first one.
- **Time once per run** is the rest: PHPUnit's start, the first test, which has to
  load the document, and the coverage report that Gesso prints at the end.
- **Peak memory** is that of the whole process, not only what a library adds.

### Checks

A library that does not really validate would look fast. So each one must accept
the valid messages and reject broken ones in the same process: a wrong value in
the path, in the query, and deep in a body. If it does not, the command stops.
The large document has no broken query, because GitHub's parameter takes any
text. The libraries take turns, and the tables show the median over all rounds.

## What the numbers do not say

- Gesso finds the operation from the request path in each call, and it records
  coverage. League and osteel get the operation from the caller.
- osteel is built on league. Its times include converting HttpFoundation
  messages to PSR-7, and it loads the document once for requests and once more
  for responses.
- League and osteel can keep the loaded document in a PSR-6 cache. It is off by
  default and was not used. With it, later processes load a large document
  faster.
- Only valid messages are timed. The time to build an error message is not
  measured.
- The Laravel application has one route that returns a fixed response. The tests
  of a real application do more, so validation is a smaller share of their time.
- Other schemas, PHP versions and settings such as `pcre.jit` give other numbers.

## Run it yourself

In a checkout of the repository:

```bash
composer install --working-dir=benchmarks/rivals
composer install --working-dir=benchmarks/rivals/laravel
php benchmarks/rivals/run.php
```

The first run downloads the large document into `benchmarks/rivals/cache`. A run
takes two to three minutes. `--quick` takes a few seconds, with too few samples
to publish. `--json` prints every sample instead of the tables. To measure with
other PHP settings, give `pcre.jit`, `opcache.enable_cli` or `opcache.jit` as
`-d` options to this command.
