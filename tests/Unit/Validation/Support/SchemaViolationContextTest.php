<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\SchemaViolation;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;

use function array_map;
use function preg_match_all;
use function str_repeat;

/**
 * The schema-side pointer and the `actual` / `expected` excerpts a schema
 * violation carries (v3 vision item A3).
 */
final class SchemaViolationContextTest extends TestCase
{
    private const ORIGIN = OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION;

    #[Test]
    public function a_nested_violation_points_at_its_keyword_with_both_values(): void
    {
        $violation = $this->only(
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            ['name' => 42],
        );

        $this->assertSame('/name', $violation->instancePath);
        $this->assertSame('/properties/name/type', $violation->schemaPointer);
        $this->assertSame('42', $violation->actual);
        $this->assertSame('"string"', $violation->expected);
    }

    #[Test]
    public function an_object_value_is_left_out_but_a_scalar_list_constraint_is_kept(): void
    {
        $violation = $this->only(['type' => 'object', 'required' => ['id', 'name']], ['name' => 'x']);

        $this->assertSame('/required', $violation->schemaPointer);
        $this->assertNull($violation->actual);
        $this->assertSame('["id","name"]', $violation->expected);
    }

    #[Test]
    public function a_subschema_constraint_is_left_out_and_branch_pointers_keep_their_index(): void
    {
        $violations = $this->violations(
            ['type' => 'object', 'properties' => ['pet' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]]],
            ['pet' => true],
        );

        $pointers = array_map(static fn(SchemaViolation $violation): ?string => $violation->schemaPointer, $violations);
        $this->assertContains('/properties/pet/oneOf/0/type', $pointers);
        $this->assertContains('/properties/pet/oneOf/1/type', $pointers);

        $oneOf = $this->only(['oneOf' => [['type' => 'string'], ['minLength' => 1]]], 'abc');
        $this->assertSame('/oneOf', $oneOf->schemaPointer);
        $this->assertNull($oneOf->expected);
    }

    #[Test]
    public function the_pointer_follows_the_converted_openapi_30_schema(): void
    {
        $violation = $this->only(
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'nullable' => true]]],
            ['name' => 1],
            OpenApiVersion::V3_0,
        );

        $this->assertSame('/properties/name/type', $violation->schemaPointer);
        $this->assertSame('["string","null"]', $violation->expected);
    }

    #[Test]
    public function redact_names_replaces_the_default_list_but_not_format_password(): void
    {
        ValidationPolicyDefaults::configureRedactNames(['ssn']);

        try {
            $password = $this->only(
                ['type' => 'object', 'properties' => ['password' => ['type' => 'string', 'minLength' => 12]]],
                ['password' => 'hunter2'],
            );
            $this->assertSame('"hunter2"', $password->actual);

            $ssn = $this->only(
                ['type' => 'object', 'properties' => ['user_ssn' => ['type' => 'string', 'minLength' => 12]]],
                ['user_ssn' => '123'],
            );
            $this->assertSame('<redacted>', $ssn->actual);

            $byFormat = $this->only(
                ['type' => 'object', 'properties' => ['pin' => ['type' => 'string', 'format' => 'password', 'minLength' => 6]]],
                ['pin' => '1234'],
            );
            $this->assertSame('<redacted>', $byFormat->actual);
        } finally {
            ValidationPolicyDefaults::reset();
        }
    }

    #[Test]
    public function credential_like_values_are_redacted(): void
    {
        $byName = $this->only(
            ['type' => 'object', 'properties' => ['password' => ['type' => 'string', 'minLength' => 12]]],
            ['password' => 'hunter2'],
        );
        $this->assertSame('<redacted>', $byName->actual);

        $byFormat = $this->only(
            ['type' => 'object', 'properties' => ['pin' => ['type' => 'string', 'format' => 'password', 'minLength' => 6]]],
            ['pin' => '1234'],
        );
        $this->assertSame('<redacted>', $byFormat->actual);

        $runner = new SchemaValidatorRunner(20);
        $named = $runner->validateNamed('api_key', 'query.api_key', ['type' => 'integer'], 'secret-value', OpenApiVersion::V3_1, SchemaContext::Request);
        $this->assertSame('<redacted>', $named[0]->violation?->actual);
    }

    #[Test]
    public function long_values_are_truncated(): void
    {
        $violation = $this->only(['type' => 'string', 'maxLength' => 3], str_repeat('é', 200));

        $this->assertNotNull($violation->actual);
        $this->assertSame(81, preg_match_all('/./su', $violation->actual));
        $this->assertStringEndsWith('…', $violation->actual);
    }

    #[Test]
    public function a_violation_takes_the_origin_of_its_nearest_marked_ancestor(): void
    {
        $violations = $this->violations(
            ['type' => 'object', 'properties' => [
                'pet' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'tag' => ['type' => 'string', self::ORIGIN => ['tag.json', '']],
                    ],
                    self::ORIGIN => ['front.json', '/components/schemas/Pet'],
                ],
                'inline' => ['type' => 'string'],
            ]],
            ['pet' => ['name' => 1, 'tag' => 2], 'inline' => 3],
        );

        $origins = [];
        foreach ($violations as $violation) {
            $origins[$violation->instancePath] = $violation->origin === null ? null : [$violation->origin->file, $violation->origin->pointer];
        }
        $this->assertSame(
            ['/pet/name' => ['front.json', '/components/schemas/Pet'], '/pet/tag' => ['tag.json', ''], '/inline' => null],
            $origins,
        );
    }

    #[Test]
    public function an_unknown_origin_or_a_boolean_root_has_none(): void
    {
        $underFalse = $this->only(
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], self::ORIGIN => false],
            ['name' => 1],
        );
        $this->assertNull($underFalse->origin);

        // opis reports a forbidden property at the `properties` keyword of
        // the object that declares it.
        $forbidden = $this->only(
            ['type' => 'object', 'properties' => ['id' => false], self::ORIGIN => [null, '/components/schemas/Pet']],
            ['id' => 1],
        );
        $this->assertSame('/properties', $forbidden->schemaPointer);
        $this->assertSame('/components/schemas/Pet', $forbidden->origin?->pointer);

        $booleanRoot = (new SchemaValidatorRunner(20))->validateStructured(false, 1);
        $this->assertCount(1, $booleanRoot);
        $this->assertNull($booleanRoot[0]->origin);

        $fileless = $this->only(['type' => 'string', self::ORIGIN => [null, '/components/schemas/Name']], 1);
        $this->assertNull($fileless->origin?->file);
        $this->assertSame('/components/schemas/Name', $fileless->origin?->pointer);
    }

    #[Test]
    public function the_origin_survives_openapi_30_nullable_lowering(): void
    {
        $violations = $this->violations(
            ['nullable' => true, 'allOf' => [['type' => 'string']], self::ORIGIN => [null, '/components/schemas/Name']],
            1,
            OpenApiVersion::V3_0,
        );

        $this->assertNotSame([], $violations);
        foreach ($violations as $violation) {
            $this->assertSame('/components/schemas/Name', $violation->origin?->pointer);
        }
    }

    #[Test]
    public function the_origin_is_the_same_at_max_errors_1_and_on_a_location_cache_hit(): void
    {
        $schema = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], self::ORIGIN => ['front.json', '/components/schemas/Pet']];
        SchemaValidatorRunner::clearShared();

        try {
            foreach ([1, 20] as $maxErrors) {
                $runner = new SchemaValidatorRunner($maxErrors);
                $build = static fn(): mixed => ObjectConverter::convert(OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1, SchemaContext::Response));
                // The second call is a location cache hit.
                for ($call = 0; $call < 2; $call++) {
                    $origin = $runner->validateAt('origin-test', $build, ObjectConverter::convert(['name' => 1]))[0]->origin;
                    $this->assertNotNull($origin);
                    $this->assertSame('/components/schemas/Pet', $origin->pointer);
                    $this->assertSame('front.json', $origin->file);
                }
            }
        } finally {
            SchemaValidatorRunner::clearShared();
        }
    }

    /** @param array<string, mixed> $schema */
    private function only(array $schema, mixed $data, OpenApiVersion $version = OpenApiVersion::V3_1): SchemaViolation
    {
        $violations = $this->violations($schema, $data, $version);
        $this->assertCount(1, $violations);

        return $violations[0];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<SchemaViolation>
     */
    private function violations(array $schema, mixed $data, OpenApiVersion $version = OpenApiVersion::V3_1): array
    {
        $converted = OpenApiSchemaConverter::convert($schema, $version, SchemaContext::Response);

        return (new SchemaValidatorRunner(20))->validateStructured(ObjectConverter::convert($converted), ObjectConverter::convert($data));
    }
}
