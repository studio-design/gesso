<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Request;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Request\ParameterCollector;

class ParameterCollectorTest extends TestCase
{
    /**
     * OAS 3.2.1 §4.12.2.2 judges the types the schema allows, not the one a
     * value would be coerced to.
     *
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideCookie_explode_false_is_judged_by_every_allowed_typeCases(): iterable
    {
        yield 'array listed second' => [['type' => ['string', 'array'], 'items' => ['type' => 'string']], true];
        yield 'object in a oneOf branch' => [['oneOf' => [['type' => 'string'], ['type' => 'object']]], true];
        yield 'nullable string' => [['type' => ['string', 'null']], false];
        yield 'allOf narrowing to a string' => [['type' => 'string', 'allOf' => [['type' => ['string', 'array']]]], false];
    }

    #[Test]
    public function collect_merges_path_and_operation_parameters(): void
    {
        $pathSpec = [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
            ],
        ];
        $operation = [
            'parameters' => [
                ['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'string']],
            ],
        ];

        $result = ParameterCollector::collect('GET', '/pets/{id}', $pathSpec, $operation, OpenApiVersion::V3_1);

        $this->assertSame([], $result->specErrors);
        $this->assertCount(2, $result->parameters);
        $this->assertSame('id', $result->parameters[0]['name']);
        $this->assertSame('format', $result->parameters[1]['name']);
    }

    #[Test]
    public function collect_has_operation_level_override_path_level_on_same_name_and_in(): void
    {
        $pathSpec = [
            'parameters' => [
                ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 10]],
            ],
        ];
        $operation = [
            'parameters' => [
                ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 100]],
            ],
        ];

        $result = ParameterCollector::collect('GET', '/pets', $pathSpec, $operation, OpenApiVersion::V3_1);

        $this->assertSame([], $result->specErrors);
        $this->assertCount(1, $result->parameters);
        $this->assertSame(100, $result->parameters[0]['schema']['maximum']);
    }

    #[Test]
    public function collect_flags_malformed_scalar_parameter_entry(): void
    {
        $result = ParameterCollector::collect('GET', '/pets', [], ['parameters' => ['oops']], OpenApiVersion::V3_1);

        $this->assertSame([], $result->parameters);
        $this->assertCount(1, $result->specErrors);
        $this->assertStringContainsString('expected object, got scalar', $result->specErrors[0]);
    }

    #[Test]
    public function collect_ignores_reserved_in_header_names_case_insensitively(): void
    {
        // OAS 3.0/3.1/3.2: these in:header definitions "SHALL be ignored" — the
        // entry is dropped without a spec error, whatever its casing, level, or
        // (even malformed) schema.
        $pathSpec = [
            'parameters' => [
                ['name' => 'authorization', 'in' => 'header', 'required' => true, 'schema' => 'not-a-schema'],
            ],
        ];
        $operation = [
            'parameters' => [
                ['name' => 'Content-Type', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
                ['name' => 'ACCEPT', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'integer']],
                ['name' => 'X-Request-ID', 'in' => 'header', 'schema' => ['type' => 'string']],
            ],
        ];

        $result = ParameterCollector::collect('POST', '/pets', $pathSpec, $operation, OpenApiVersion::V3_1);

        $this->assertSame([], $result->specErrors);
        $this->assertSame([$operation['parameters'][2]], $result->parameters);
    }

    #[Test]
    public function collect_still_rejects_reserved_name_with_malformed_in(): void
    {
        // Only a well-formed in:header entry is "ignored"; a non-string `in`
        // stays a loud malformed-entry error.
        $result = ParameterCollector::collect('GET', '/pets', [], [
            'parameters' => [['name' => 'Authorization', 'in' => ['header']]],
        ], OpenApiVersion::V3_1);

        $this->assertSame([], $result->parameters);
        $this->assertCount(1, $result->specErrors);
        $this->assertStringContainsString('Malformed parameter entry', $result->specErrors[0]);
    }

    #[Test]
    public function collect_does_not_treat_reserved_name_as_reserved_when_not_header(): void
    {
        // A `in: query, name: accept` is syntactically odd but not governed by
        // §4.7.12.1, so it must pass through rather than being silently dropped.
        $operation = [
            'parameters' => [
                ['name' => 'accept', 'in' => 'query', 'schema' => ['type' => 'string']],
            ],
        ];

        $result = ParameterCollector::collect('GET', '/pets', [], $operation, OpenApiVersion::V3_1);

        $this->assertSame([], $result->specErrors);
        $this->assertCount(1, $result->parameters);
    }

    #[Test]
    public function collect_rejects_query_and_querystring_mix(): void
    {
        $result = ParameterCollector::collect('GET', '/pets', [], [
            'parameters' => [
                ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
                ['name' => 'all', 'in' => 'querystring', 'content' => ['application/x-www-form-urlencoded' => ['schema' => ['type' => 'object']]]],
            ],
        ], OpenApiVersion::V3_2);

        $this->assertCount(1, $result->specErrors);
        $this->assertStringContainsString('forbids mixing', $result->specErrors[0]);
    }

    #[Test]
    public function collect_rejects_multiple_querystring_parameters(): void
    {
        $result = ParameterCollector::collect('GET', '/pets', [], [
            'parameters' => [
                ['name' => 'one', 'in' => 'querystring', 'content' => ['application/x-www-form-urlencoded' => ['schema' => ['type' => 'object']]]],
                ['name' => 'two', 'in' => 'querystring', 'content' => ['application/x-www-form-urlencoded' => ['schema' => ['type' => 'object']]]],
            ],
        ], OpenApiVersion::V3_2);

        $this->assertCount(1, $result->specErrors);
        $this->assertStringContainsString('at most one', $result->specErrors[0]);
    }

    #[Test]
    public function collect_drops_a_malformed_override_instead_of_falling_back_to_the_path_level_parameter(): void
    {
        $result = ParameterCollector::collect(
            'GET',
            '/pets',
            ['parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]]],
            ['parameters' => [['name' => 'q', 'in' => 'query', 'content' => ['application/json' => [], 'text/plain' => []]]]],
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->parameters);
        $this->assertSame(["Malformed parameter 'query.q' for GET /pets: 'content' must contain exactly one media type."], $result->specErrors);
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[Test]
    #[DataProvider('provideCookie_explode_false_is_judged_by_every_allowed_typeCases')]
    public function cookie_explode_false_is_judged_by_every_allowed_type(array $schema, bool $invalid): void
    {
        $result = ParameterCollector::collect('GET', '/pets', [], ['parameters' => [['name' => 'c', 'in' => 'cookie', 'explode' => false, 'schema' => $schema]]], OpenApiVersion::V3_2);

        $this->assertCount($invalid ? 1 : 0, $result->specErrors);
    }

    #[Test]
    public function cookie_explode_false_is_judged_after_an_operation_override(): void
    {
        $cookie = ['name' => 'c', 'in' => 'cookie', 'schema' => ['type' => 'array']];
        $pathSpec = ['parameters' => [['explode' => false] + $cookie]];

        $overridden = ParameterCollector::collect('GET', '/pets', $pathSpec, ['parameters' => [['explode' => true] + $cookie]], OpenApiVersion::V3_2);
        $this->assertSame([], $overridden->specErrors);
        $this->assertCount(1, $overridden->parameters);

        $inherited = ParameterCollector::collect('GET', '/pets', $pathSpec, [], OpenApiVersion::V3_2);
        $this->assertSame([], $inherited->parameters);
        $this->assertCount(1, $inherited->specErrors);
    }

    #[Test]
    public function a_style_the_location_does_not_allow_drops_the_parameter(): void
    {
        $header = ['name' => 'X-A', 'in' => 'header', 'schema' => ['type' => 'string']];
        $message = "Malformed parameter 'header.X-A' for GET /pets: declares 'style: matrix', which OpenAPI 3.1 does not allow for an 'in: header' parameter (allowed: simple).";

        $result = ParameterCollector::collect('GET', '/pets', [], ['parameters' => [['style' => 'matrix'] + $header]], OpenApiVersion::V3_1);
        $this->assertSame([], $result->parameters);
        $this->assertSame([$message], $result->specErrors);
        $this->assertSame([$message], $result->styleDefects);

        // Judged on the merged declaration: a valid operation-level override clears it, a bad one is reported.
        $overridden = ParameterCollector::collect('GET', '/pets', ['parameters' => [['style' => 'matrix'] + $header]], ['parameters' => [$header]], OpenApiVersion::V3_1);
        $this->assertSame([], $overridden->specErrors);
        $this->assertCount(1, $overridden->parameters);

        $badOverride = ParameterCollector::collect('GET', '/pets', ['parameters' => [$header]], ['parameters' => [['style' => 'matrix'] + $header]], OpenApiVersion::V3_1);
        $this->assertSame([$message], $badOverride->styleDefects);
        $this->assertSame([], $badOverride->parameters);
    }

    #[Test]
    public function shared_results_are_forgotten_with_the_spec_cache(): void
    {
        $operation = ['parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]]];
        $first = ParameterCollector::shared('scope', 'GET', '/pets', [], $operation, OpenApiVersion::V3_1);
        $this->assertSame($first, ParameterCollector::shared('scope', 'GET', '/pets', [], [], OpenApiVersion::V3_1));

        OpenApiSpecLoader::clearCache();
        $this->assertSame([], ParameterCollector::shared('scope', 'GET', '/pets', [], [], OpenApiVersion::V3_1)->parameters);
        OpenApiSpecLoader::clearCache();
    }
}
