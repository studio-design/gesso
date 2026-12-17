<?php

namespace App\Tests;

use App\SchemaMatcher;

use function App\expect as expectThat;

final class ResponseMatcher
{
    public function toMatchOpenApiResponseSchema(): bool
    {
        return true;
    }

    public function check(): bool
    {
        return $this->toMatchOpenApiResponseSchema();
    }
}

$matcher = new ResponseMatcher();
$matcher->toMatchOpenApiResponseSchema();
(new SchemaMatcher())->not->toMatchOpenApiRequestSchema();
SchemaMatcher::toMatchOpenApiRequestSchema();
$matcher->expect($response)->toMatchOpenApiResponseSchema();
expectThat($response)->toMatchOpenApiResponseSchema();
// The chain inside the argument starts at $matcher, not at expect().
expect($matcher->toMatchOpenApiResponseSchema())->toBeTrue();
