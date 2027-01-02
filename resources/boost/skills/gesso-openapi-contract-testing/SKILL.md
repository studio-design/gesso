---
name: gesso-openapi-contract-testing
description: "Use this skill when a PHP project tests its API against an OpenAPI document with studio-design/gesso, even if the task only says that a test fails or that something is untested. Covers setting it up, fixing a failing contract test or a GSO code, testing documented responses that no test covers, making CI fail on untested responses, and upgrading from Gesso 2."
license: MIT
---

# OpenAPI contract tests with Gesso

The documentation of the installed version is in `vendor/studio-design/gesso/docs/`.
Open the page that a section below names. There is no need to read the package's source.

## Rules

- The OpenAPI document is the contract. When a response does not match it, fix the application. Change the document only when the task says that the API itself changes.
- Settings go into `gesso.php` in the project root; `phpunit.xml` only registers the extension. An unknown setting stops the run, so take the names from `docs/configuration.md`.
- Do not make a failure go away with `#[SkipOpenApi]`, `validation.skip_response_codes`, or a regenerated baseline.
- Finish with a run of the whole suite. Coverage thresholds are not evaluated with `--filter`, nor by a parallel run (`php artisan test --parallel`, `pest --parallel`, `paratest`) until `vendor/bin/gesso coverage:merge` has run after it. That command exits 1 on a miss.
- With Pest, run `vendor/bin/pest` where a command below says `vendor/bin/phpunit`.
- If Pest Test Impact Analysis is enabled, finish with `vendor/bin/pest --no-tia` so a spec-only edit cannot reuse old results. Check the process exit code even when PHPUnit writes JSON.

## Set it up

1. Check that Gesso can load the document: `vendor/bin/gesso doctor --spec=openapi/petstore.json`.
2. Follow the page for the project: `docs/quickstarts/laravel.md`, `docs/quickstarts/symfony.md`, `docs/quickstarts/pest.md`, or `docs/quickstarts/core.md`.
3. In Laravel, `php artisan gesso:routes` lists routes that the document lacks and operations that have no route.

A prefix such as `/api` in the document's `servers` is matched without a setting. If the application serves one that `servers` lacks, add it to `spec.strip_prefixes`.

## Fix a failing contract test

Under a coding agent, each problem is one line:

```text
[GSO212] [/data/0/id] The data (string) must match the type: integer | response GET /v1/pets 200 application/json schema=/properties/data/items/properties/id/type origin=front.json#/components/schemas/Pet actual="a1" expected="integer"
```

It names the code, the place in the body and the reason. After ` | ` come the operation, status and content type, then the schema that was applied (`schema=`) and where the document declares it (`origin=`).

1. `vendor/bin/gesso explain GSO212` prints the causes, the fixes, and what not to do.
2. When the document does not load or no path matches, `vendor/bin/gesso doctor` checks the documents named in `gesso.php`.

## Test the responses that no test covers

Coverage is counted per method, path, status and content type, so a 201 does not cover the 422 of the same operation.

1. List them: `GESSO_CONSOLE_OUTPUT=uncovered_only vendor/bin/phpunit`.
2. For a few, write the tests in the style of the existing ones: send a request that produces the documented status, then assert the response against the document.
3. For many, let Gesso write them. Set `coverage.report_output.json` to `build/coverage.json` in `gesso.php` and run the whole suite once. In Laravel, run `php artisan gesso:stubs --coverage=build/coverage.json`, with `--request-prefix=/api` when the paths of the document leave out the prefix that the application serves. In Symfony, run `vendor/bin/gesso stubs --spec=openapi/petstore.json --coverage=build/coverage.json --adapter=symfony`, and elsewhere the same without `--adapter`.
4. A generated test is marked incomplete. Add the data it needs. Outside Laravel it checks a placeholder: replace that with the response of the application, or the test proves nothing. Then remove the `markTestIncomplete()` line and run the suite again.

More: `docs/stubs.md`, `docs/coverage.md`.

## Make CI fail on untested responses

- Use coverage from this run. After parallel tests, run `vendor/bin/gesso coverage:merge` with the same fresh `GESSO_RUN_ID` as the workers. Check both exit codes. See `docs/parallel.md`.
- For the whole document, set `coverage.min_coverage.response` to `100` in `gesso.php`. The suite then exits 1 when a documented response is untested.
- For what a pull request changes, compare with the document of the base branch: `vendor/bin/gesso coverage:gate --base-spec=build/base.json --spec=openapi/petstore.json --coverage=build/coverage.json`. It exits 1 when a changed response is untested. Use `--format=markdown --output-file=build/gate.md` for the report; a pipe to `tee` hides the exit code.

For a stricter check, enable `coverage.spec_digest` before the run and add `--require-spec-digest --require-direct-validation` to the gate. See `docs/agents.md` for an example, `docs/coverage-gate.md` for the checks and `docs/ci.md` for CI jobs.

## Upgrade from Gesso 2

`vendor/bin/gesso config:migrate` prints the `gesso.php` for the old settings, and `--write` writes it. Then follow `docs/migration/v3.md`.
