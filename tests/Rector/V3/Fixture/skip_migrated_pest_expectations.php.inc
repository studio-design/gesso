<?php

expect($response)->toMatchOpenApiResponse(spec: 'admin');
expect($request)->not->toMatchOpenApiRequest()
    ->and($response)->toMatchOpenApiResponse();
