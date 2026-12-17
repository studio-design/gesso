<?php

use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;

function secondRun(OpenApiRequestValidator $request, OpenApiResponseValidator $response, $body): void
{
    $request->validate('front', 'POST', '/pets', [], [], \Studio\Gesso\DecodedBody::absent());
    $request->validate('front', 'POST', '/pets', [], [], \Studio\Gesso\DecodedBody::present(['name' => 'Rex']), 'application/json');
    $response->validate('front', 'GET', '/pets', 200, \Studio\Gesso\DecodedBody::fromLegacy($body), 'application/json');
    $response->validate('front', 'GET', '/pets', 200, responseBody: \Studio\Gesso\DecodedBody::fromLegacy($body));
}

?>
