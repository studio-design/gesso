---
layout: home
title: Gesso — OpenAPI contract testing for PHP
description: Validate requests and responses, expose endpoint coverage, explore schema boundaries, and detect drift with Gesso.
---

<main class="home">
<div class="home-hero">
<div class="home-hero-copy">

# OpenAPI contract testing for PHP

Assert the requests and responses in your PHP tests against your OpenAPI 3.0, 3.1, or 3.2 document, then see which endpoints no test has reached.

[Start with Laravel](quickstarts/laravel.md) [View on GitHub](https://github.com/studio-design/gesso)

Requires PHP 8.3 or later. MIT licensed. Runs in your test suite only.

</div>
<div class="home-steps">

1. Install it as a dev dependency.

   ```bash
   composer require --dev "studio-design/gesso:^3.0@beta"
   ```

2. Set up `gesso.php` and the PHPUnit extension per your [quickstart](#pick-your-test-stack), then assert a response.

   ::: code-group
   ```php [Laravel]
   $response = $this->getJson('/pets');
   $response->assertOk();
   $this->assertOpenApiResponse($response);
   ```
   ```php [Symfony]
   $this->assertOpenApiResponse($response, $request);
   ```
   ```php [Pest]
   expect($this->getJson('/pets'))->toMatchOpenApiResponse();
   ```
   ```php [Core / PHPUnit]
   $result = (new OpenApiResponseValidator())->validate(
       'petstore', 'GET', '/pets', 200,
       DecodedBody::present([['id' => 1, 'name' => 'Fido']]),
       'application/json',
   );
   self::assertTrue($result->isValid(), $result->errorMessage());
   ```
   :::

3. Run your tests and read which parts of the spec they missed.

   ```text
   [front] endpoints: 12/45 fully covered (26.7%), 8 partial, 25 uncovered
     ✓ GET /v1/pets  (3/3 responses)
     ◐ POST /v1/pets  (1/2 responses)
     ✗ PUT /v1/pets/{petId}  (0/2 responses)
   ```

</div>
</div>

## Pick your test stack

Each quickstart ends with one passing contract assertion and a coverage report.

<div class="home-stacks">

- [Laravel](quickstarts/laravel.md) Add a trait and call `assertOpenApiResponse()`.
- [Symfony](quickstarts/symfony.md) Assert `WebTestCase` requests and responses.
- [Pest](quickstarts/pest.md) Expect a response to match the spec in one line.
- [Core / PHPUnit](quickstarts/core.md) No framework, or any PSR-7 stack.

</div>

## What it checks

<div class="home-features">

- [Requests and responses](supported-features.md) Path, query, headers, security, and bodies, with native JSON Schema 2020-12 for OpenAPI 3.1 and 3.2.
- [Coverage](coverage.md) Tracked per method, path, status, and content type, with gates for CI.
- [Schema-driven fuzzing](fuzzing.md) Deterministic valid and invalid cases with replay tokens.
- [Drift detection](enum-drift.md) Enum drift, strict required, and undocumented properties.
- [Doctor](doctor.md) Preflight a spec before the tests run.
- [Adopting on a legacy API](baseline.md) Baseline existing violations and fail only on new ones.

</div>

<div class="home-closing">
<div>

## Moving to Gesso

Coming from Spectator, league/openapi-psr7-validator, or osteel? Read [From other validators](migration/from-other-validators.md). Upgrading from Gesso 2? Read [Prepare for Gesso 3.0](migration/v3.md).

</div>
<div>

## For AI agents

[Coding agents](agents.md) has a section to copy into the `AGENTS.md` of your project. Every page is also served as Markdown: add `.md` to its URL, or `index.md` to a URL ending in `/`. [llms.txt](https://studio-design.github.io/gesso/3.x/llms.txt) indexes this documentation and [llms-full.txt](https://studio-design.github.io/gesso/3.x/llms-full.txt) contains all of it in one file. This page is [index.md](https://studio-design.github.io/gesso/3.x/index.md).

</div>
</div>

</main>
