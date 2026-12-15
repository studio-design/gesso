<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\UnconstrainedSchema;

final class UnconstrainedSchemaTest extends TestCase
{
    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function provideUnconstrained_media_nodesCases(): iterable
    {
        yield 'empty schema' => ['application/json', ['schema' => []]];
        yield 'schema omitted' => ['application/json', []];
        yield 'annotation only' => ['application/json', ['schema' => ['description' => 'any', 'example' => ['id' => 1], 'title' => 'T']]];
        yield 'extension and readOnly' => ['application/json', ['schema' => ['x-internal' => true, 'readOnly' => true]]];
        yield 'untyped additionalProperties true' => ['application/json', ['schema' => ['additionalProperties' => true]]];
        yield 'untyped additionalProperties empty' => ['application/json', ['schema' => ['additionalProperties' => []]]];
        yield 'json suffix with parameters and casing' => ['Application/Problem+JSON; charset=utf-8', ['schema' => []]];
        yield 'urlencoded empty schema' => ['application/x-www-form-urlencoded', ['schema' => []]];
        yield 'default only' => ['application/json', ['schema' => ['default' => 1]]];
        yield 'writeOnly only' => ['application/json', ['schema' => ['writeOnly' => true]]];
        yield 'media examples beside empty schema' => ['application/json', ['schema' => [], 'example' => ['id' => 1]]];
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function provideConstrained_media_nodesCases(): iterable
    {
        yield 'typed object' => ['application/json', ['schema' => ['type' => 'object', 'additionalProperties' => true]]];
        yield 'unconverted boolean in OpenAPI 3.0' => ['application/json', ['schema' => true]];
        yield 'schema null' => ['application/json', ['schema' => null]];
        yield 'schema list' => ['application/json', ['schema' => ['bad']]];
        yield 'media node list' => ['application/json', ['bad']];
        yield 'media node scalar' => ['application/json', 'bad'];
        yield 'itemSchema' => ['application/json', ['itemSchema' => []]];
        yield 'nullable' => ['application/json', ['schema' => ['nullable' => true]]];
        yield 'required empty' => ['application/json', ['schema' => ['required' => []]]];
        yield 'items' => ['application/json', ['schema' => ['items' => []]]];
        yield 'list-shaped properties' => ['application/json', ['schema' => ['properties' => ['0' => []]]]];
        yield 'invalid patternProperties' => ['application/json', ['schema' => ['patternProperties' => ['(' => []]]]];
        yield 'anyOf with invalid branch' => ['application/json', ['schema' => ['anyOf' => [[], ['$schema' => 'invalid']]]]];
        yield 'anyOf with scalar branch' => ['application/json', ['schema' => ['anyOf' => [[], 7]]]];
        yield 'oneOf of two empties' => ['application/json', ['schema' => ['oneOf' => [[], []]]]];
        yield 'additionalProperties false' => ['application/json', ['schema' => ['additionalProperties' => false]]];
        yield 'additionalProperties typed' => ['application/json', ['schema' => ['additionalProperties' => ['type' => 'string']]]];
        yield 'unresolved ref' => ['application/json', ['schema' => ['$ref' => 'other.json#/X']]];
        yield 'minLength zero' => ['application/json', ['schema' => ['minLength' => 0]]];
        yield 'text plain without schema' => ['text/plain', []];
        yield 'multipart' => ['multipart/form-data', ['schema' => []]];
        yield 'json wildcard range' => ['application/*', ['schema' => []]];
        yield 'full wildcard' => ['*/*', []];
        yield 'any content sentinel' => ['*', []];
    }

    #[Test]
    #[DataProvider('provideUnconstrained_media_nodesCases')]
    public function unconstrained_media_nodes(string $contentType, mixed $media): void
    {
        $this->assertTrue(UnconstrainedSchema::isUnconstrainedMediaType($contentType, $media));
    }

    #[Test]
    #[DataProvider('provideConstrained_media_nodesCases')]
    public function constrained_media_nodes(string $contentType, mixed $media): void
    {
        $this->assertFalse(UnconstrainedSchema::isUnconstrainedMediaType($contentType, $media));
    }
}
