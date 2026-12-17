<?php

use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;

function positional(OpenApiRequestValidator $request, OpenApiResponseValidator $response, $body, array &$queue): void
{
    $request->validate('front', 'POST', '/pets', [], [], null);
    $request->validate('front', 'POST', '/pets', [], [], ['name' => 'Rex', 'tag' => $body], 'application/json');
    $request->validate('front', 'POST', '/pets', [], [], $body, 'application/json');
    $response->validate('front', 'GET', '/pets', 204, NULL);
    $response->validate('front', 'GET', '/pets', 200, [], 'application/json');
    $response->validate('front', 'GET', '/pets', 200, 'text', 'text/plain');
    $response->validate('front', 'GET', '/pets', 200, false, 'application/json');
    $response->validate('front', 'GET', '/pets', 200, array_shift($queue), 'application/json');
    (new OpenApiResponseValidator())->validate('front', 'GET', '/pets', 200, json_decode('{}'), 'application/json');
}

function named(OpenApiRequestValidator $request, OpenApiResponseValidator $response, $body, array $arguments): void
{
    $request->validate(
        requestBody: null,
        specName: 'front',
        method: 'POST',
        requestPath: '/pets',
        queryParams: [],
        headers: [],
    );
    $response->validate('front', 'GET', '/pets', 200, responseBody: ['id' => 1], responseContentType: 'application/json');
    $response->validate('front', 'GET', '/pets', statusCode: 200, responseBody: $body);
    $response->validate(...$arguments, responseBody: $body);
}

function envelopes(OpenApiRequestValidator $request, OpenApiResponseValidator $response, $untyped, ?DecodedBody $nullable): void
{
    $envelope = DecodedBody::absent();
    $request->validate('front', 'POST', '/pets', [], [], $envelope);
    $response->validate('front', 'GET', '/pets', 200, DecodedBody::fromJsonValue([]), 'application/json');
    $response->validate('front', 'GET', '/pets', 200, $untyped, 'application/json');
    $response->validate('front', 'GET', '/pets', 200, $nullable, 'application/json');
}

function nullsafe(?OpenApiResponseValidator $response, $body): void
{
    $response?->validate('front', 'GET', '/pets', 200, $body, 'application/json');
}

function untouched(OpenApiRequestValidator $request, OpenApiResponseValidator $response, array $arguments, $other): void
{
    $request->validate(...$arguments);
    $request->validate('front', 'POST', '/pets', [], [], ...$arguments);
    $request->validate('front', 'POST');
    $response->validate(...);
    $other->validate('front', 'GET', '/pets', 200, null);
}

?>
-----
<?php

use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;

function positional(OpenApiRequestValidator $request, OpenApiResponseValidator $response, $body, array &$queue): void
{
    $request->validate('front', 'POST', '/pets', [], [], \Studio\Gesso\DecodedBody::absent());
    $request->validate('front', 'POST', '/pets', [], [], \Studio\Gesso\DecodedBody::present(['name' => 'Rex', 'tag' => $body]), 'application/json');
    $request->validate('front', 'POST', '/pets', [], [], \Studio\Gesso\DecodedBody::fromLegacy($body), 'application/json');
    $response->validate('front', 'GET', '/pets', 204, \Studio\Gesso\DecodedBody::absent());
    $response->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::present([]), 'application/json');
    $response->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::present('text'), 'text/plain');
    $response->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::present(false), 'application/json');
    $response->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::fromLegacy(array_shift($queue)), 'application/json');
    (new OpenApiResponseValidator())->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::fromLegacy(json_decode('{}')), 'application/json');
}

function named(OpenApiRequestValidator $request, OpenApiResponseValidator $response, $body, array $arguments): void
{
    $request->validate(
        requestBody: \Studio\Gesso\DecodedBody::absent(),
        specName: 'front',
        method: 'POST',
        requestPath: '/pets',
        queryParams: [],
        headers: [],
    );
    $response->validate('front', 'GET', '/pets', 200, responseBody: \Studio\Gesso\DecodedBody::present(['id' => 1]), responseContentType: 'application/json');
    $response->validate('front', 'GET', '/pets', statusCode: 200, responseBody: \Studio\Gesso\DecodedBody::fromLegacy($body));
    $response->validate(...$arguments, responseBody: \Studio\Gesso\DecodedBody::fromLegacy($body));
}

function envelopes(OpenApiRequestValidator $request, OpenApiResponseValidator $response, $untyped, ?DecodedBody $nullable): void
{
    $envelope = DecodedBody::absent();
    $request->validate('front', 'POST', '/pets', [], [], $envelope);
    $response->validate('front', 'GET', '/pets', 200, DecodedBody::fromJsonValue([]), 'application/json');
    $response->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::fromLegacy($untyped), 'application/json');
    $response->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::fromLegacy($nullable), 'application/json');
}

function nullsafe(?OpenApiResponseValidator $response, $body): void
{
    $response?->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::fromLegacy($body), 'application/json');
}

function untouched(OpenApiRequestValidator $request, OpenApiResponseValidator $response, array $arguments, $other): void
{
    $request->validate(...$arguments);
    $request->validate('front', 'POST', '/pets', [], [], ...$arguments);
    $request->validate('front', 'POST');
    $response->validate(...);
    $other->validate('front', 'GET', '/pets', 200, null);
}

?>
