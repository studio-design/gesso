<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use const E_USER_WARNING;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\UnparsableSchemaScreen;

use function is_array;
use function is_string;
use function json_encode;
use function restore_error_handler;
use function set_error_handler;

/**
 * The screen must let ordinary schemas through, or doctor pays opis for
 * them. That it marks every schema opis cannot parse is checked by the
 * conformance test of the same name.
 */
final class UnparsableSchemaScreenTest extends TestCase
{
    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSchemaConverter::resetWarningStateForTesting();
        parent::tearDown();
    }

    #[Test]
    public function no_schema_of_the_petstore_specs_is_a_suspect(): void
    {
        OpenApiSpecLoader::configure(__DIR__ . '/../../../fixtures/specs');
        foreach (['petstore-3.0', 'petstore-3.1'] as $name) {
            $spec = OpenApiSpecLoader::load($name);
            $version = OpenApiVersion::fromSpec($spec);
            $dialect = OpenApiSchemaDialect::fromSpec($spec, $version);
            $discriminator = new DiscriminatorContext($spec, true);
            $count = 0;
            foreach (self::schemaNodes($spec, null) as $schema) {
                $converted = OpenApiSchemaConverter::convert($schema, $version, discriminator: $discriminator, jsonSchemaDialect: $dialect);
                $this->assertFalse(UnparsableSchemaScreen::mayFail($converted), $name . ' ' . json_encode($converted));
                $count++;
            }
            $this->assertGreaterThan(10, $count, $name);
        }
    }

    #[Test]
    public function no_schema_of_the_benchmark_spec_shape_is_a_suspect(): void
    {
        // One resource of benchmarks/schema-location-cache.php.
        $resource = [
            'type' => 'object',
            'required' => ['id', 'name', 'status', 'createdAt'],
            'properties' => [
                'id' => ['type' => 'integer', 'minimum' => 1],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                'status' => ['type' => 'string', 'enum' => ['draft', 'active', 'archived']],
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                'email' => ['type' => 'string', 'format' => 'email', 'nullable' => true],
                'score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20],
                'owner' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer'], 'displayName' => ['type' => 'string']]],
            ],
        ];
        $schemas = [
            $resource,
            ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => $resource], 'total' => ['type' => 'integer']]],
            ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ['type' => 'string', 'enum' => ['id', '-id', 'name']],
            ['type' => 'string', 'format' => 'uuid', 'maxLength' => 36],
        ];
        foreach ([OpenApiVersion::V3_0, OpenApiVersion::V3_1] as $version) {
            foreach ($schemas as $schema) {
                set_error_handler(static fn(): bool => true, E_USER_WARNING);

                try {
                    $converted = OpenApiSchemaConverter::convert($schema, $version);
                } finally {
                    restore_error_handler();
                }
                $this->assertFalse(UnparsableSchemaScreen::mayFail($converted), $version->value . ' ' . json_encode($converted));
            }
        }
    }

    #[Test]
    public function a_schema_opis_cannot_parse_is_a_suspect(): void
    {
        foreach ([
            ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true],
            ['type' => 'integer', 'minimum' => ['$data' => '/p']],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'integer', 'minimum' => 'x']]],
        ] as $schema) {
            $this->assertTrue(UnparsableSchemaScreen::mayFail(OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1)), (string) json_encode($schema));
        }
    }

    /**
     * @param array<mixed> $node
     *
     * @return iterable<array<string, mixed>>
     */
    private static function schemaNodes(array $node, ?string $parentKey): iterable
    {
        if ($parentKey === 'schema') {
            /** @var array<string, mixed> $node */
            yield $node;

            return;
        }
        foreach ($node as $key => $value) {
            if (!is_array($value) || $key === 'example' || $key === 'examples') {
                continue;
            }
            if ($key === 'schemas') {
                foreach ($value as $schema) {
                    if (is_array($schema)) {
                        /** @var array<string, mixed> $schema */
                        yield $schema;
                    }
                }

                continue;
            }
            yield from self::schemaNodes($value, is_string($key) ? $key : null);
        }
    }
}
