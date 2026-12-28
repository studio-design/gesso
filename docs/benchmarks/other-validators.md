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

- **Per validation**, Gesso needs less time than league and osteel in every row.
- **For the first verdict in a new process**, Gesso needs more time than league
  with every document, and more than osteel with the small and the medium one.
  A process that validates only a few messages can be slower with Gesso.
- **Memory of that process**: Gesso needs more than league with every document,
  and more than osteel with the small and the medium one. PHP's default
  `memory_limit` of `128M` is enough for league to load the large document, but
  not for Gesso or osteel.
- **In a Laravel suite**, Gesso adds less time per test than Spectator, but more
  time once per run. With the small and the medium document it also needs more
  memory.

## Results

<!-- Unchanged output of `php benchmarks/rivals/run.php` from here ... -->

- Date: 2026-12-28
- Machine: Apple M4 Pro, 14 cores, Darwin 27.2.0 arm64
- Load average: 8.2, 11.3, 11.6 before the run, 6.5, 9.6, 10.9 after it
- PHP: 8.5.12, `memory_limit=-1`, `pcre.jit=0`, `opcache.enable_cli=0`, `opcache.jit=disable`
- Gesso: v3.0.0-beta.8-1-gca09a68f
- Without a framework: `league/openapi-psr7-validator` 0.24, `devizzent/cebe-php-openapi` 1.1.6, `osteel/openapi-httpfoundation-testing` v0.15, `opis/json-schema` 2.6.3
- In Laravel: `hotmeteor/spectator` v3.0.4, `cebe/php-openapi` 1.8.0, `opis/json-schema` 2.6.3, `laravel/framework` v13.49.0, `orchestra/testbench` v11.5.1, `phpunit/phpunit` 13.4.8
- Documents: small with 5 operations in 2 KiB, medium with 100 operations in 39 KiB, large with 1,307 operations in 14,351 KiB
- Medians: of 7 rounds, 200 tests in a Laravel suite

### Time per validation

| Document | | Gesso | league | osteel |
|---|---|---:|---:|---:|
| small | response with one object (µs) | 87 | 353 | 362 |
| small | response with 100 objects (µs) | 5,579 | 33,837 | 33,938 |
| small | request (µs) | 63 | 361 | 394 |
| medium | response with one object (µs) | 88 | 356 | 363 |
| medium | response with 100 objects (µs) | 5,614 | 33,829 | 33,770 |
| medium | request (µs) | 64 | 365 | 394 |
| large | response with one object (µs) | 373 | 1,569 | 1,579 |
| large | response with 100 objects (µs) | 43,186 | 186,741 | 184,161 |
| large | request (µs) | 40 | 164 | 191 |

### First verdict in a new process

| Document | | Gesso | league | osteel |
|---|---|---:|---:|---:|
| small | time (ms) | 17.5 | 7.5 | 9.0 |
| small | peak memory (MiB) | 5.3 | 2.8 | 3.3 |
| medium | time (ms) | 21.0 | 9.9 | 13.5 |
| medium | peak memory (MiB) | 6.1 | 3.5 | 4.7 |
| large | time (ms) | 361.8 | 304.1 | 593.9 |
| large | peak memory (MiB) | 143.7 | 101.1 | 170.2 |

### In Laravel

| Document | | No validation | Gesso | Spectator |
|---|---|---:|---:|---:|
| small | time per test (ms) | 3.08 | +0.43 | +0.88 |
| small | time once per run (ms) | 153 | +33 | +15 |
| small | peak memory (MiB) | 44.8 | 49.6 | 47.5 |
| medium | time per test (ms) | 3.14 | +0.60 | +1.22 |
| medium | time once per run (ms) | 168 | +26 | +1 |
| medium | peak memory (MiB) | 44.8 | 50.4 | 48.8 |
| large | time per test (ms) | 3.21 | +0.70 | +4.31 |
| large | time once per run (ms) | 164 | +363 | +329 |
| large | peak memory (MiB) | 44.7 | 161.6 | 165.6 |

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
- Gesso's coverage report stops with an exception for the large document,
  because the document has paths that differ only in the name of a parameter. A
  complete report would add to the time once per run.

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
