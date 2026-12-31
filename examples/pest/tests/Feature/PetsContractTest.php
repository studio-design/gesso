<?php

declare(strict_types=1);

it('lists pets matching the documented response shape', function (): void {
    $response = $this->getJson('/v1/pets');
    $response->assertOk();

    expect($response)->toMatchOpenApiResponse();
});

it('creates a pet matching the documented request and response shapes', function (): void {
    $response = $this->postJson('/v1/pets', ['name' => 'Buddy']);
    $response->assertCreated();

    expect($response)->toMatchOpenApiResponse();

    // Laravel rebinds the current Request into the container after each test
    // HTTP call; that is what the request validator inspects.
    /** @var \Symfony\Component\HttpFoundation\Request $request */
    $request = app('request');

    expect($request)->toMatchOpenApiRequest();
});

it('skips body validation for an undocumented status via skipResponseCodes', function (): void {
    // The spec only documents 200 for /v1/health. The route deliberately
    // returns 503 here, which would normally fail with "Status code 503 not
    // defined". The skipResponseCodes named argument tells the validator to
    // accept the undocumented status and skip body validation for this single
    // call (the standard `skip_response_codes` config still applies on top).
    // The trait would check the response first, on its own terms, so this call
    // opts out of that.
    $response = $this->withoutValidation()->getJson('/v1/health');

    expect($response)->toMatchOpenApiResponse(skipResponseCodes: ['503']);
});

it('chains other expectations after the schema match', function (): void {
    $response = $this->getJson('/v1/pets');

    // The expect()->extend() closures in the plugin return $this, letting
    // the result chain into other expectations (toBe..., toHaveCount, etc).
    expect($response)
        ->toMatchOpenApiResponse()
        ->toBeInstanceOf(\Illuminate\Testing\TestResponse::class);
});
