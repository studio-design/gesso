<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Laravel\Rules;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Laravel\Rules\RequestFieldSchemas;
use Studio\Gesso\OpenApiVersion;

final class RequestFieldSchemasTest extends TestCase
{
    #[Test]
    public function the_body_wins_over_a_query_parameter_of_the_same_name(): void
    {
        $union = self::post(['type' => 'object', 'properties' => ['status' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]]]);
        $this->assertSame(['body', 'schema_disjunction'], self::found($union, 'status'));

        $declared = self::post(['type' => 'object', 'properties' => ['status' => ['type' => 'string']]]);
        $this->assertSame(['body', null], self::found($declared, 'status'));
    }

    #[Test]
    public function a_field_the_body_does_not_name_is_looked_up_in_the_query(): void
    {
        $this->assertSame(['query', null], self::found(self::post(['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]), 'status'));
        $this->assertSame(['query', null], self::found(self::post(['type' => 'object']), 'status'));
        $this->assertSame(['body', 'not_compared'], self::found(self::post(['type' => 'object']), 'other'));
    }

    #[Test]
    public function bracketed_query_names_become_nested_fields(): void
    {
        $schemas = RequestFieldSchemas::of('GET', '/x', [], ['parameters' => [
            ['name' => 'filter[status][]', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ['name' => 'rows[][id]', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
            ['name' => 'rows[][name]', 'in' => 'query', 'schema' => ['type' => 'string']],
        ]], OpenApiVersion::V3_1);

        $this->assertSame(['type' => 'string'], $schemas->find('filter.status.*')['lookup']['schema'] ?? null);
        $id = $schemas->find('rows.*.id');
        $this->assertNotNull($id);
        $this->assertSame(['type' => 'integer'], $id['lookup']['schema']);
        $this->assertTrue($id['lookup']['required']);
        $this->assertSame(['type' => 'string'], $schemas->find('rows.*.name')['lookup']['schema'] ?? null);
    }

    /** @param array<string, mixed> $body */
    private static function post(array $body): RequestFieldSchemas
    {
        return RequestFieldSchemas::of('POST', '/x', [], [
            'parameters' => [['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 3]]],
            'requestBody' => ['content' => ['application/json' => ['schema' => $body]]],
        ], OpenApiVersion::V3_1);
    }

    /** @return array{?string, ?string} */
    private static function found(RequestFieldSchemas $schemas, string $field): array
    {
        $found = $schemas->find($field);

        return [$found['location'] ?? null, $found['lookup']['stop'] ?? null];
    }
}
