<?php

declare(strict_types=1);

return [
    'spec_path' => env('OPENAPI_PATH', \dirname(__DIR__) . '/openapi/api.yaml'),
    'api_prefix' => env('OPENAPI_API_PREFIX', '/api'),
];
