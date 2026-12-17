<?php

namespace App\Tests;

it('matches', function (): void {
    $response = $this->getJson('/v1/pets');

    expect($response)->toMatchOpenApiResponseSchema();
    expect(app('request'))->toMatchOpenApiRequestSchema();
    \expect($response)->toMatchOpenApiResponseSchema(spec: 'admin', skipResponseCodes: ['503']);
    expect($response)->not->toMatchOpenApiResponseSchema();
    expect($response->status())
        ->toBe(200)
        ->and($response)->toMatchOpenApiResponseSchema('admin')
        ->and(app('request'))->not->toMatchOpenApiRequestSchema(method: 'POST')
        ->toBeObject();
    expect(static fn() => expect($response)->toMatchOpenApiResponseSchema())->toThrow(\Exception::class);
});

?>
-----
<?php

namespace App\Tests;

it('matches', function (): void {
    $response = $this->getJson('/v1/pets');

    expect($response)->toMatchOpenApiResponse();
    expect(app('request'))->toMatchOpenApiRequest();
    \expect($response)->toMatchOpenApiResponse(spec: 'admin', skipResponseCodes: ['503']);
    expect($response)->not->toMatchOpenApiResponse();
    expect($response->status())
        ->toBe(200)
        ->and($response)->toMatchOpenApiResponse('admin')
        ->and(app('request'))->not->toMatchOpenApiRequest(method: 'POST')
        ->toBeObject();
    expect(static fn() => expect($response)->toMatchOpenApiResponse())->toThrow(\Exception::class);
});

?>
