<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const E_USER_WARNING;

use Faker\Factory;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Fuzz\BranchCompleteCaseGenerator;
use Studio\Gesso\Fuzz\CaseSelectionPlan;
use Studio\Gesso\Fuzz\FuzzGenerationException;
use Studio\Gesso\Fuzz\PlannedSchemaCase;
use Studio\Gesso\Fuzz\SchemaChoicePoint;
use Studio\Gesso\Fuzz\SchemaDataGenerator;
use Studio\Gesso\Fuzz\SchemaMutation;
use Studio\Gesso\Fuzz\SchemaMutationGenerator;
use Studio\Gesso\Fuzz\SchemaValueValidator;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\DiscriminatorContext;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function fmod;
use function gc_collect_cycles;
use function json_decode;
use function json_encode;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function preg_match;
use function range;
use function restore_error_handler;
use function set_error_handler;
use function str_repeat;
use function str_split;
use function str_starts_with;
use function strlen;

class SchemaDataGeneratorTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideFaker_numbers_stay_within_fractional_bounds_for_every_seedCases(): iterable
    {
        // No integer lies in the range, so a zero-decimal rounding leaves it.
        yield 'inclusive' => [['type' => 'number', 'minimum' => 0.1, 'maximum' => 0.9]];
        // Rounding can land exactly on an excluded bound.
        yield 'exclusive' => [['type' => 'number', 'exclusiveMinimum' => 0.1, 'exclusiveMaximum' => 0.2]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideGenerates_a_format_value_its_sibling_keywords_acceptCases(): iterable
    {
        $https = ['type' => 'string', 'format' => 'uri', 'pattern' => '^https://'];

        yield 'uri' => [$https];
        yield 'url' => [['format' => 'url'] + $https];
        yield 'iri' => [['format' => 'iri'] + $https];
        yield 'maxLength cuts the uri' => [$https + ['maxLength' => 20]];
        yield 'maxLength leaves the scheme only' => [$https + ['maxLength' => 8]];
        yield 'minLength pads the uri' => [$https + ['minLength' => 120]];
        yield 'object with drawn siblings' => [[
            'type' => 'object',
            'required' => ['email', 'target', 'rank'],
            'properties' => [
                'email' => ['type' => 'string', 'format' => 'email'],
                'target' => $https,
                'rank' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 999],
            ],
        ]];
        yield 'array items' => [['type' => 'array', 'minItems' => 2, 'maxItems' => 4, 'items' => $https]];
        yield 'anyOf branch' => [['anyOf' => [$https, ['type' => 'integer']]]];
        yield 'format and pattern from two allOf members' => [['allOf' => [
            ['type' => 'string', 'format' => 'uri'],
            ['pattern' => '^https://'],
        ]]];
        yield 'hostname synthesized from its pattern' => [[
            'type' => 'string',
            'format' => 'hostname',
            'pattern' => '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\\.)+example\\.com$',
        ]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideRefuses_a_format_value_it_cannot_reconcile_with_its_siblingsCases(): iterable
    {
        yield 'contradictory pattern' => [['type' => 'string', 'format' => 'uri', 'pattern' => '^[0-9]+$']];
        yield 'scheme faker never draws' => [['type' => 'string', 'format' => 'uri', 'pattern' => '^ftp://']];
        yield 'maxLength shorter than the scheme' => [['type' => 'string', 'format' => 'uri', 'pattern' => '^https://', 'maxLength' => 7]];
        yield 'UTC designator' => [['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$']];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideKeeps_patterns_outside_the_class_sequence_subset_unsupportedCases(): iterable
    {
        yield 'plus inside a sequence' => ['^[a-z]+-[0-9]{2}$'];
        yield 'range quantifier' => ['^[a-z]{2,3}-[0-9]$'];
        yield 'word class' => ['^\\w{2}-\\d{2}$'];
        yield 'alternation group' => ['^(a|b)-[0-9]$'];
        yield 'optional literal' => ['^[0-9]{2}-?[0-9]{2}$'];
        yield 'unanchored' => ['[0-9]{2}-[0-9]{2}'];
        yield 'class without a sampled character' => ['^[é]{2}-[0-9]$'];
    }

    #[Test]
    public function equal_object_values_count_once_however_many_objects_carry_them(): void
    {
        // Separate `{}` objects, as a loaded spec holds them.
        $items = ['anyOf' => [['const' => new stdClass()], ['enum' => [new stdClass()]], ['const' => 1]]];
        foreach (SchemaDataGenerator::generate(['type' => 'array', 'minItems' => 2, 'uniqueItems' => true, 'items' => $items], 3, 1) as $case) {
            $this->assertIsArray($case);
            $this->assertContains(json_encode($case), ['[{},1]', '[1,{}]']);
        }

        $mutations = SchemaMutationGenerator::generate(['const' => new stdClass(), 'enum' => [new stdClass(), 1]], 1, null);
        $this->assertSame([1], array_map(static fn(SchemaMutation $mutation): mixed => $mutation->value, array_values(array_filter(
            $mutations,
            static fn(SchemaMutation $mutation): bool => $mutation->keyword === 'const',
        ))));
    }

    #[Test]
    public function declared_values_holding_empty_objects_from_a_loaded_spec_generate_objects(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');

        try {
            $schema = OpenApiSpecLoader::load('declared-empty-objects')['components']['schemas']['Things'];
            foreach (SchemaDataGenerator::generate($schema, 4, 1) as $case) {
                $this->assertIsArray($case);
                $this->assertSame('{}', json_encode($case['constant']));
                $this->assertSame('{}', json_encode($case['defaulted']));
                $this->assertContains(json_encode($case['listed']), ['{}', '{"nested":{}}']);
            }
            // A case is the caller's to change: the next case and the loaded spec keep `{}`.
            [$first, $second] = SchemaDataGenerator::generate($schema, 2, 1);
            $first['constant']->changed = true;
            $first['listed']->changed = true;
            $this->assertSame('{}', json_encode($second['constant']));
            $this->assertSame('[{},{"nested":{}}]', json_encode(OpenApiSpecLoader::load('declared-empty-objects')['components']['schemas']['Things']['properties']['listed']['enum']));
            $this->assertSame('{}', json_encode(OpenApiSpecLoader::load('declared-empty-objects')['components']['schemas']['Things']['properties']['constant']['const']));
        } finally {
            OpenApiSpecLoader::reset();
        }
    }

    #[Test]
    public function rejects_non_positive_count(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SchemaDataGenerator::generate(['type' => 'string'], 0);
    }

    #[Test]
    public function generates_strings(): void
    {
        $values = SchemaDataGenerator::generate(['type' => 'string'], 3, seed: 1);

        $this->assertCount(3, $values);
        foreach ($values as $value) {
            $this->assertIsString($value);
            $this->assertNotSame('', $value);
        }
    }

    #[Test]
    public function generates_integers_within_range(): void
    {
        $values = SchemaDataGenerator::generate(
            ['type' => 'integer', 'minimum' => 5, 'maximum' => 10],
            5,
            seed: 1,
        );

        foreach ($values as $value) {
            $this->assertIsInt($value);
            $this->assertGreaterThanOrEqual(5, $value);
            $this->assertLessThanOrEqual(10, $value);
        }
    }

    #[Test]
    public function generates_numbers_within_range(): void
    {
        $values = SchemaDataGenerator::generate(
            ['type' => 'number', 'minimum' => 1.5, 'maximum' => 2.5],
            5,
            seed: 1,
        );

        foreach ($values as $value) {
            $this->assertIsFloat($value);
            $this->assertGreaterThanOrEqual(1.5, $value);
            $this->assertLessThanOrEqual(2.5, $value);
        }
    }

    #[Test]
    public function number_generation_honors_multiple_of_after_boundary_cases(): void
    {
        $schema = [
            'type' => 'number',
            'minimum' => 0,
            'maximum' => 10,
            'multipleOf' => 2,
        ];

        $values = SchemaDataGenerator::generate($schema, 30, seed: 1);

        foreach ($values as $value) {
            $this->assertIsFloat($value);
            $this->assertSame(0.0, fmod($value, 2.0));
        }
    }

    #[Test]
    public function generates_booleans(): void
    {
        $values = SchemaDataGenerator::generate(['type' => 'boolean'], 4, seed: 1);

        foreach ($values as $value) {
            $this->assertIsBool($value);
        }
    }

    #[Test]
    public function honors_required_keys_in_objects(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['name'],
            'properties' => [
                'name' => ['type' => 'string'],
                'tag' => ['type' => 'string'],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 6, seed: 1);

        foreach ($values as $value) {
            $this->assertIsArray($value);
            $this->assertArrayHasKey('name', $value, 'required keys must always be emitted');
        }
    }

    #[Test]
    public function alternates_optional_keys_so_both_shapes_appear(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['name'],
            'properties' => [
                'name' => ['type' => 'string'],
                'tag' => ['type' => 'string'],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 6, seed: 1);
        $hasOptional = false;
        $missingOptional = false;
        foreach ($values as $value) {
            $this->assertIsArray($value);
            if (isset($value['tag'])) {
                $hasOptional = true;
            } else {
                $missingOptional = true;
            }
        }

        $this->assertTrue($hasOptional, 'at least one case should include the optional key');
        $this->assertTrue($missingOptional, 'at least one case should omit the optional key');
    }

    #[Test]
    public function generates_arrays_of_items(): void
    {
        $schema = [
            'type' => 'array',
            'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
        ];

        $values = SchemaDataGenerator::generate($schema, 4, seed: 1);

        foreach ($values as $value) {
            $this->assertIsArray($value);
            $this->assertGreaterThanOrEqual(1, count($value));
            foreach ($value as $item) {
                $this->assertIsInt($item);
            }
        }
    }

    #[Test]
    public function picks_values_only_from_enum(): void
    {
        $allowed = ['available', 'pending', 'sold'];
        $schema = ['type' => 'string', 'enum' => $allowed];

        $values = SchemaDataGenerator::generate($schema, 9, seed: 1);

        foreach ($values as $value) {
            $this->assertContains($value, $allowed);
        }
    }

    #[Test]
    public function honors_format_email(): void
    {
        $values = SchemaDataGenerator::generate(['type' => 'string', 'format' => 'email'], 3, seed: 1);

        foreach ($values as $value) {
            $this->assertIsString($value);
            $this->assertSame(1, preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $value), "got: {$value}");
        }
    }

    #[Test]
    public function honors_format_uuid(): void
    {
        $values = SchemaDataGenerator::generate(['type' => 'string', 'format' => 'uuid'], 3, seed: 1);

        foreach ($values as $value) {
            $this->assertIsString($value);
            $this->assertSame(
                1,
                preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value),
                "got: {$value}",
            );
        }
    }

    #[Test]
    public function honors_format_date_time(): void
    {
        // generate() throws when a value fails its own schema; the pattern
        // pins the colon in the offset, which faker's iso8601() omits (+0000).
        $root = ['type' => 'string', 'format' => 'date-time'];
        $object = ['type' => 'object', 'required' => ['createdAt'], 'properties' => ['createdAt' => $root]];
        $rfc3339 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/';

        foreach (SchemaDataGenerator::generate($root, 3, seed: 1) as $value) {
            $this->assertMatchesRegularExpression($rfc3339, $value);
        }
        foreach (SchemaDataGenerator::generate($object, 3, seed: 1) as $value) {
            $this->assertMatchesRegularExpression($rfc3339, $value['createdAt']);
        }
    }

    #[Test]
    public function seeded_date_and_time_values_ignore_the_clock_and_the_time_zone(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['date', 'time', 'dateTime'],
            'properties' => [
                'date' => ['type' => 'string', 'format' => 'date'],
                'time' => ['type' => 'string', 'format' => 'time'],
                'dateTime' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ];
        $zone = date_default_timezone_get();

        try {
            date_default_timezone_set('UTC');
            $utc = SchemaDataGenerator::generate($schema, 100, seed: 1);
            date_default_timezone_set('Asia/Tokyo');
            $tokyo = SchemaDataGenerator::generate($schema, 100, seed: 1);
        } finally {
            date_default_timezone_set($zone);
        }

        $this->assertSame($utc, $tokyo);
        foreach ($utc as $value) {
            // The fixed upper bound: no draw reaches the current time.
            $this->assertLessThanOrEqual('2020-01-01T00:00:00+00:00', $value['dateTime']);
            $this->assertStringEndsWith('+00:00', $value['dateTime']);
        }
    }

    #[Test]
    public function honors_min_and_max_length(): void
    {
        $schema = ['type' => 'string', 'minLength' => 4, 'maxLength' => 6];

        $values = SchemaDataGenerator::generate($schema, 5, seed: 1);

        foreach ($values as $value) {
            $this->assertIsString($value);
            $len = strlen($value);
            $this->assertGreaterThanOrEqual(4, $len);
            $this->assertLessThanOrEqual(6, $len);
        }
    }

    #[Test]
    public function same_seed_produces_same_output(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['name'],
            'properties' => [
                'name' => ['type' => 'string'],
                'tag' => ['type' => 'string'],
                'age' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
        ];

        $first = SchemaDataGenerator::generate($schema, 5, seed: 12345);
        $second = SchemaDataGenerator::generate($schema, 5, seed: 12345);

        $this->assertSame(json_encode($first), json_encode($second));
    }

    #[Test]
    public function a_collected_faker_generator_does_not_reseed_a_seeded_run(): void
    {
        // `Faker\Generator::__destruct()` calls `seed()` with no argument —
        // `mt_srand()`, reseeding the global Mt19937 from entropy — and the
        // generator is a reference cycle, so a discarded one is freed by PHP's
        // cycle collector at a point that depends on everything that ran
        // before it, not at scope exit. Issue #517: a collection landing
        // between two iterations moved the rest of the run onto a different
        // stream, so `composer test` failed or passed depending on the
        // `.phpunit.cache` result order.
        gc_collect_cycles();

        $schema = [
            'type' => 'object',
            'required' => ['name'],
            'properties' => [
                'name' => ['type' => 'string'],
                'tag' => ['type' => 'string'],
            ],
        ];

        $expected = json_encode(SchemaDataGenerator::generate($schema, 5, seed: 12345));

        // Drive the loop by hand so the collector runs *inside* the run.
        $faker = SchemaDataGenerator::createFaker(12345);
        $values = [];
        for ($i = 0; $i < 5; $i++) {
            $values[] = SchemaDataGenerator::generateOne($schema, $faker, $i);
            gc_collect_cycles();
        }

        $this->assertSame($expected, json_encode($values));
    }

    #[Test]
    public function generated_values_pass_opis_schema_validation(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['name', 'count'],
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20],
                'count' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 99],
                'tags' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => ['a', 'b', 'c']],
                ],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 8, seed: 1);
        $validator = new Validator();
        $jsonSchema = json_decode((string) json_encode($schema));

        foreach ($values as $value) {
            $jsonValue = json_decode((string) json_encode($value));
            $result = $validator->validate($jsonValue, $jsonSchema);
            $this->assertTrue($result->isValid(), 'generated value should validate against its schema');
        }
    }

    #[Test]
    public function nullable_type_array_explores_both_branches(): void
    {
        // Draft-2020 / OAS 3.1 normalised form after OpenApiSchemaConverter.
        $schema = ['type' => ['string', 'null']];

        $values = SchemaDataGenerator::generate($schema, 3, seed: 1);

        $this->assertIsString($values[0]);
        $this->assertIsString($values[1]);
        $this->assertNull($values[2]);
    }

    #[Test]
    public function untyped_object_is_inferred_from_properties(): void
    {
        $schema = [
            'properties' => [
                'name' => ['type' => 'string'],
            ],
            'required' => ['name'],
        ];

        $values = SchemaDataGenerator::generate($schema, 2, seed: 1);

        foreach ($values as $value) {
            $this->assertIsArray($value);
            $this->assertArrayHasKey('name', $value);
        }
    }

    #[Test]
    public function different_seeds_produce_different_output(): void
    {
        // Without this test, dropping `$faker->seed($seed)` would silently
        // pass — same_seed_produces_same_output would still hold, because the
        // generator is process-wide and both calls would read the same stream.
        $schema = ['type' => 'string', 'minLength' => 8, 'maxLength' => 8];

        $first = SchemaDataGenerator::generate($schema, 4, seed: 1);
        $second = SchemaDataGenerator::generate($schema, 4, seed: 999);

        $this->assertNotSame(json_encode($first), json_encode($second));
    }

    #[Test]
    public function fallback_strings_are_valid_without_faker(): void
    {
        // Drive generateOne() directly with a null faker so the deterministic
        // fallback runs in CI even though fakerphp/faker is always installed
        // in dev. Without this test, breaking the fallback path would never
        // surface until a downstream user without faker reported it.
        $schema = ['type' => 'string', 'minLength' => 4, 'maxLength' => 12];

        for ($i = 0; $i < 4; $i++) {
            $value = SchemaDataGenerator::generateOne($schema, faker: null, iteration: $i);
            $this->assertIsString($value);
            $this->assertGreaterThanOrEqual(4, strlen($value));
            $this->assertLessThanOrEqual(12, strlen($value));
        }
    }

    #[Test]
    public function fallback_integers_stay_within_range(): void
    {
        $schema = ['type' => 'integer', 'minimum' => 5, 'maximum' => 10];

        for ($i = 0; $i < 12; $i++) {
            $value = SchemaDataGenerator::generateOne($schema, faker: null, iteration: $i);
            $this->assertIsInt($value);
            $this->assertGreaterThanOrEqual(5, $value);
            $this->assertLessThanOrEqual(10, $value);
        }
    }

    #[Test]
    public function fallback_numbers_stay_within_tight_range(): void
    {
        // Regression for the original `+ ($iteration % 100) / 10.0` that
        // could return up to 9.9 above $min, blowing past tight maximums.
        $schema = ['type' => 'number', 'minimum' => 0.5, 'maximum' => 0.6];

        for ($i = 0; $i < 12; $i++) {
            $value = SchemaDataGenerator::generateOne($schema, faker: null, iteration: $i);
            $this->assertIsFloat($value);
            $this->assertGreaterThanOrEqual(0.5, $value);
            $this->assertLessThanOrEqual(0.6, $value);
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('provideFaker_numbers_stay_within_fractional_bounds_for_every_seedCases')]
    #[Test]
    public function faker_numbers_stay_within_fractional_bounds_for_every_seed(array $schema): void
    {
        $invalid = [];
        foreach (range(0, 499) as $seed) {
            $faker = SchemaDataGenerator::createFaker($seed);
            // Iterations 0 and 1 return the bounds; 2 and 5 reach faker.
            foreach ([2, 5] as $iteration) {
                $value = SchemaDataGenerator::generateOne($schema, $faker, $iteration);
                if (!SchemaValueValidator::isValid($value, $schema)) {
                    $invalid[] = "seed {$seed} iteration {$iteration}: " . json_encode($value);
                }
            }
        }

        $this->assertSame([], $invalid);
    }

    #[Test]
    public function maximum_only_integer_anchors_relative_to_max(): void
    {
        // Regression for the static `$min = 1` default that produced 1
        // even when the spec required `<= 0`.
        $schema = ['type' => 'integer', 'maximum' => 0];

        for ($i = 0; $i < 12; $i++) {
            $value = SchemaDataGenerator::generateOne($schema, faker: null, iteration: $i);
            $this->assertIsInt($value);
            $this->assertLessThanOrEqual(0, $value);
        }
    }

    #[Test]
    public function maximum_only_number_anchors_relative_to_max(): void
    {
        $schema = ['type' => 'number', 'maximum' => -1.0];

        for ($i = 0; $i < 12; $i++) {
            $value = SchemaDataGenerator::generateOne($schema, faker: null, iteration: $i);
            $this->assertIsFloat($value);
            $this->assertLessThanOrEqual(-1.0, $value);
        }
    }

    #[Test]
    public function faker_missing_for_format_emits_warning_once(): void
    {
        SchemaDataGenerator::resetWarningStateForTesting();
        $schema = ['type' => 'string', 'format' => 'email'];

        $captured = [];
        $previous = set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            if ($errno === E_USER_WARNING) {
                $captured[] = $errstr;

                return true;
            }

            return false;
        });

        try {
            SchemaDataGenerator::generateOne($schema, faker: null, iteration: 0);
            SchemaDataGenerator::generateOne($schema, faker: null, iteration: 1);
            SchemaDataGenerator::generateOne($schema, faker: null, iteration: 2);
        } finally {
            restore_error_handler();
            // Be polite to other tests — clear state we just exercised.
            SchemaDataGenerator::resetWarningStateForTesting();
            // Suppress unused-variable analyzer: the previous handler reference
            // is here purely so set_error_handler returns a callable we can
            // restore. unused: $previous
            unset($previous);
        }

        $this->assertCount(1, $captured, 'warning should fire exactly once per format per process');
        $this->assertStringStartsWith('[Gesso] ', $captured[0]);
        $this->assertStringContainsString("'email'", $captured[0]);
        $this->assertStringContainsString('fakerphp/faker', $captured[0]);
    }

    #[Test]
    public function generates_from_each_oneof_branch(): void
    {
        $schema = [
            'oneOf' => [
                ['type' => 'object'],
                ['type' => 'integer'],
            ],
        ];

        $this->assertIsArray(SchemaDataGenerator::generateOne($schema, faker: null, iteration: 0));
        $this->assertIsInt(SchemaDataGenerator::generateOne($schema, faker: null, iteration: 1));
    }

    #[Test]
    public function emits_valid_string_length_boundaries_using_unicode_code_points(): void
    {
        $values = SchemaDataGenerator::generate(['type' => 'string', 'minLength' => 1, 'maxLength' => 3], 3, seed: 7);

        foreach ($values as $value) {
            $this->assertTrue(SchemaValueValidator::isValid($value, ['type' => 'string', 'minLength' => 1, 'maxLength' => 3]));
        }
        $this->assertSame(1, strlen($values[0]));
        $this->assertSame(3, strlen($values[1]));
        $this->assertSame('é', SchemaDataGenerator::generateOne(['type' => 'string', 'pattern' => '^é$'], null, 0));
    }

    #[Test]
    public function pattern_generation_preserves_pattern_after_minimum_length_adjustment(): void
    {
        $schema = ['type' => 'string', 'pattern' => '^a+$', 'minLength' => 2, 'maxLength' => 5];

        $values = SchemaDataGenerator::generate($schema, 3, seed: 1);

        foreach ($values as $value) {
            $this->assertMatchesRegularExpression('/^a+$/', $value);
            $this->assertGreaterThanOrEqual(2, strlen($value));
            $this->assertLessThanOrEqual(5, strlen($value));
        }
    }

    #[Test]
    public function generates_simple_anchored_patterns_with_fixed_quantifiers(): void
    {
        $schemas = [
            ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
            ['type' => 'string', 'pattern' => '^[A-Z]{2}$'],
            ['type' => 'string', 'pattern' => '^\\d{6}$'],
        ];

        $this->assertSame(str_repeat('a', 64), SchemaDataGenerator::generate($schemas[0], 1, seed: 1)[0]);
        $this->assertSame('AA', SchemaDataGenerator::generate($schemas[1], 1, seed: 1)[0]);
        $this->assertSame('000000', SchemaDataGenerator::generate($schemas[2], 1, seed: 1)[0]);
    }

    #[Test]
    public function samples_anchored_character_classes_deterministically_across_cases(): void
    {
        $fixed = ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'];
        $variable = ['type' => 'string', 'pattern' => '^[a-zA-Z0-9_]+$', 'maxLength' => 40];

        $fixedValues = SchemaDataGenerator::generate($fixed, 3, seed: 42);
        $replayedFixedValues = SchemaDataGenerator::generate($fixed, 3, seed: 42);
        $differentSeedValues = SchemaDataGenerator::generate($fixed, 3, seed: 43);
        $variableValues = SchemaDataGenerator::generate($variable, 3, seed: 42);
        $fallbackValues = [
            SchemaDataGenerator::generateOne($fixed, null, 1),
            SchemaDataGenerator::generateOne($fixed, null, 2),
        ];

        $this->assertSame($fixedValues, $replayedFixedValues);
        $this->assertNotSame($fixedValues, $differentSeedValues);
        $this->assertCount(3, array_unique($fixedValues));
        $this->assertGreaterThan(1, count(array_unique(str_split($fixedValues[1]))));
        $this->assertCount(3, array_unique($variableValues));
        $this->assertNotSame($fallbackValues[0], $fallbackValues[1]);
        $this->assertGreaterThan(1, count(array_unique(str_split($fallbackValues[0]))));
        foreach ($fixedValues as $value) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $value);
        }
        foreach ($variableValues as $value) {
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_]+$/', $value);
            $this->assertLessThanOrEqual(40, strlen($value));
        }
    }

    #[Test]
    public function varies_single_character_patterns_after_the_boundary_case(): void
    {
        $fixedValues = SchemaDataGenerator::generate(
            ['type' => 'string', 'pattern' => '^[ab]{1}$'],
            3,
            seed: 3,
        );
        $plusValues = SchemaDataGenerator::generate(
            ['type' => 'string', 'pattern' => '^[ab]+$', 'maxLength' => 1],
            3,
            seed: 3,
        );

        foreach ([$fixedValues, $plusValues] as $values) {
            $this->assertSame('a', $values[0]);
            $this->assertNotSame($values[0], $values[1]);
            $this->assertNotSame($values[0], $values[2]);
            $this->assertCount(2, array_unique($values));
        }
    }

    #[Test]
    public function generates_common_hostname_patterns_with_a_fixed_domain_suffix(): void
    {
        $schema = [
            'type' => 'string',
            'maxLength' => 253,
            'pattern' => '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\\.)+studio\\.design$',
        ];

        $first = SchemaDataGenerator::generate($schema, 3, seed: 1);
        $second = SchemaDataGenerator::generate($schema, 3, seed: 999);

        $this->assertSame(['a.studio.design', 'a.studio.design', 'a.studio.design'], $first);
        $this->assertSame($first, $second);
        foreach ($first as $value) {
            $this->assertTrue(SchemaValueValidator::isValid($value, $schema));
        }
    }

    #[Test]
    public function hostname_pattern_generation_adjusts_length_one_character_at_a_time(): void
    {
        $schema = [
            'type' => 'string',
            'minLength' => 16,
            'maxLength' => 16,
            'pattern' => '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\\.)+studio\\.design$',
        ];

        $value = SchemaDataGenerator::generate($schema, 1, seed: 1)[0];

        $this->assertSame('aa.studio.design', $value);
        $this->assertTrue(SchemaValueValidator::isValid($value, $schema));
    }

    #[Test]
    public function generates_common_phone_number_patterns_deterministically(): void
    {
        $schema = [
            'type' => 'string',
            'pattern' => '^(\\d{10,11}|(?=[\\d-]{12,13}$)\\d{2,4}-\\d{2,4}-\\d{3,4})$',
        ];

        $first = SchemaDataGenerator::generate($schema, 3, seed: 1);
        $second = SchemaDataGenerator::generate($schema, 3, seed: 999);

        $this->assertSame([str_repeat('0', 10), str_repeat('0', 10), str_repeat('0', 10)], $first);
        $this->assertSame($first, $second);
        foreach ($first as $value) {
            $this->assertTrue(SchemaValueValidator::isValid($value, $schema));
        }
    }

    #[Test]
    public function phone_number_pattern_generation_honors_length_constraints(): void
    {
        $schema = [
            'type' => 'string',
            'minLength' => 12,
            'maxLength' => 12,
            'pattern' => '^(\\d{10,11}|(?=[\\d-]{12,13}$)\\d{2,4}-\\d{2,4}-\\d{3,4})$',
        ];

        $value = SchemaDataGenerator::generate($schema, 1, seed: 1)[0];

        $this->assertSame('000-000-0000', $value);
        $this->assertTrue(SchemaValueValidator::isValid($value, $schema));
    }

    #[Test]
    public function emits_numeric_boundaries_that_honor_exclusive_and_multiple_of(): void
    {
        $schema = [
            'type' => 'integer',
            'exclusiveMinimum' => 0,
            'exclusiveMaximum' => 10,
            'multipleOf' => 2,
        ];

        $values = SchemaDataGenerator::generate($schema, 3, seed: 1);
        $this->assertSame(2, $values[0]);
        $this->assertSame(8, $values[1]);
        $this->assertSame(0, $values[2] % 2);
    }

    #[Test]
    public function integer_exclusive_bounds_round_in_the_contract_safe_direction(): void
    {
        $values = SchemaDataGenerator::generate([
            'type' => 'integer',
            'exclusiveMinimum' => 0.5,
            'exclusiveMaximum' => 10.5,
        ], 2, seed: 1);

        $this->assertSame([1, 10], $values);
    }

    #[Test]
    public function integer_inclusive_fractional_bounds_round_in_the_contract_safe_direction(): void
    {
        $minimumValues = SchemaDataGenerator::generate([
            'type' => 'integer',
            'minimum' => 1.5,
        ], 2, seed: 1);
        $maximumValues = SchemaDataGenerator::generate([
            'type' => 'integer',
            'maximum' => -1.5,
        ], 2, seed: 1);

        $this->assertSame(2, $minimumValues[0]);
        $this->assertGreaterThanOrEqual(2, $minimumValues[1]);
        $this->assertSame(-2, $maximumValues[1]);
        $this->assertLessThanOrEqual(-2, $maximumValues[0]);
    }

    #[Test]
    public function integer_generation_preserves_fractional_multiple_of_semantics(): void
    {
        $onePointFive = SchemaDataGenerator::generate([
            'type' => 'integer',
            'multipleOf' => 1.5,
        ], 3, seed: 1);
        $twoPointFive = SchemaDataGenerator::generate([
            'type' => 'integer',
            'multipleOf' => 2.5,
        ], 3, seed: 1);

        foreach ($onePointFive as $value) {
            $this->assertIsInt($value);
            $this->assertSame(0.0, fmod((float) $value, 1.5));
        }
        foreach ($twoPointFive as $value) {
            $this->assertIsInt($value);
            $this->assertSame(0.0, fmod((float) $value, 2.5));
        }
        $this->assertSame(3, $onePointFive[0]);
        $this->assertSame(5, $twoPointFive[0]);
    }

    #[Test]
    public function emits_array_and_object_size_boundaries(): void
    {
        $arrays = SchemaDataGenerator::generate([
            'type' => 'array',
            'minItems' => 2,
            'maxItems' => 4,
            'items' => ['type' => 'integer'],
        ], 3, seed: 1);
        $this->assertCount(2, $arrays[0]);
        $this->assertCount(4, $arrays[1]);

        $objects = SchemaDataGenerator::generate([
            'type' => 'object',
            'minProperties' => 2,
            'maxProperties' => 2,
        ], 1, seed: 1);
        $this->assertCount(2, $objects[0]);
    }

    #[Test]
    public function generates_allof_not_and_conditional_schemas(): void
    {
        $allOf = [
            'allOf' => [
                ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]],
                ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]],
            ],
        ];
        $value = SchemaDataGenerator::generate($allOf, 1, seed: 1)[0];
        $this->assertIsArray($value);
        $this->assertArrayHasKey('id', $value);
        $this->assertArrayHasKey('name', $value);

        $this->assertIsNotString(SchemaDataGenerator::generate(['not' => ['type' => 'string']], 1, seed: 1)[0]);

        $conditional = [
            'type' => 'object',
            'if' => ['required' => ['kind'], 'properties' => ['kind' => ['const' => 'a']]],
            'then' => ['required' => ['a'], 'properties' => ['a' => ['type' => 'string']]],
            'else' => ['required' => ['b'], 'properties' => ['b' => ['type' => 'integer']]],
        ];
        foreach (SchemaDataGenerator::generate($conditional, 2, seed: 1) as $conditionalValue) {
            $this->assertTrue(SchemaValueValidator::isValid($conditionalValue, $conditional));
        }
    }

    #[Test]
    public function allof_recursively_merges_constraints_on_the_same_property(): void
    {
        $schema = [
            'allOf' => [
                [
                    'type' => 'object',
                    'required' => ['name', 'profile'],
                    'properties' => [
                        'name' => ['type' => 'string', 'minLength' => 2],
                        'profile' => [
                            'type' => 'object',
                            'required' => ['nickname'],
                            'properties' => [
                                'nickname' => ['type' => 'string', 'minLength' => 3],
                            ],
                        ],
                    ],
                ],
                [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'maxLength' => 5],
                        'profile' => [
                            'type' => 'object',
                            'properties' => [
                                'nickname' => ['type' => 'string', 'maxLength' => 6],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 3, seed: 1);

        foreach ($values as $value) {
            $this->assertGreaterThanOrEqual(2, strlen($value['name']));
            $this->assertLessThanOrEqual(5, strlen($value['name']));
            $this->assertGreaterThanOrEqual(3, strlen($value['profile']['nickname']));
            $this->assertLessThanOrEqual(6, strlen($value['profile']['nickname']));
        }
    }

    #[Test]
    public function allof_combines_multiple_of_constraints(): void
    {
        $schema = [
            'allOf' => [
                ['type' => 'integer', 'multipleOf' => 2],
                ['multipleOf' => 3],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 6, seed: 1);

        foreach ($values as $value) {
            $this->assertIsInt($value);
            $this->assertSame(0, $value % 6);
        }
    }

    #[Test]
    public function allof_combines_decimal_multiple_of_constraints(): void
    {
        $schema = [
            'allOf' => [
                ['type' => 'number', 'multipleOf' => 1.5],
                ['multipleOf' => 2.5],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 6, seed: 1);

        foreach ($values as $value) {
            $this->assertSame(0.0, fmod($value, 7.5));
        }
    }

    #[Test]
    public function allof_combines_array_size_boundaries(): void
    {
        $schema = [
            'allOf' => [
                [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'minItems' => 3,
                    'maxItems' => 8,
                ],
                ['minItems' => 1, 'maxItems' => 5],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 3, seed: 1);

        $this->assertCount(3, $values[0]);
        $this->assertCount(5, $values[1]);
        foreach ($values as $value) {
            $this->assertGreaterThanOrEqual(3, count($value));
            $this->assertLessThanOrEqual(5, count($value));
        }
    }

    #[Test]
    public function allof_combines_object_size_boundaries(): void
    {
        $schema = [
            'allOf' => [
                ['type' => 'object', 'minProperties' => 3, 'maxProperties' => 8],
                ['minProperties' => 1, 'maxProperties' => 5],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 3, seed: 1);

        $this->assertCount(3, $values[0]);
        $this->assertCount(5, $values[1]);
        foreach ($values as $value) {
            $this->assertIsArray($value);
            $this->assertGreaterThanOrEqual(3, count($value));
            $this->assertLessThanOrEqual(5, count($value));
        }
    }

    #[Test]
    public function invalid_mutations_each_name_and_violate_the_target_constraint(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['name'],
            'additionalProperties' => false,
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 4, 'enum' => ['ab', 'cd']],
            ],
        ];

        $mutations = SchemaMutationGenerator::generate($schema, 20, SchemaDataGenerator::createFaker(1));
        $keywords = [];
        foreach ($mutations as $mutation) {
            $this->assertFalse(SchemaValueValidator::isValid($mutation->value, $schema));
            $keywords[] = $mutation->keyword;
        }

        $this->assertContains('required', $keywords);
        $this->assertContains('additionalProperties', $keywords);
        $this->assertContains('enum', $keywords);
    }

    #[Test]
    public function mutations_are_omitted_when_they_also_violate_a_sibling_constraint(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'string']],
            'required' => ['a'],
            'minProperties' => 1,
            'additionalProperties' => false,
        ];

        $mutations = SchemaMutationGenerator::generate($schema, 100, SchemaDataGenerator::createFaker(1));
        $keywords = array_map(static fn($mutation): string => $mutation->keyword, $mutations);

        $this->assertNotContains('required', $keywords);
        $this->assertNotContains('minProperties', $keywords);
        $this->assertContains('additionalProperties', $keywords);
        $this->assertContains('type', $keywords);
    }

    #[Test]
    public function required_only_mutation_uses_a_json_object_and_is_single_constraint(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'string']],
            'required' => ['a'],
            'additionalProperties' => false,
        ];
        $relaxed = $schema;
        unset($relaxed['required']);

        $mutations = SchemaMutationGenerator::generate($schema, 100, SchemaDataGenerator::createFaker(1));
        $required = array_values(array_filter(
            $mutations,
            static fn($mutation): bool => $mutation->keyword === 'required',
        ));

        $this->assertCount(1, $required);
        $this->assertInstanceOf(stdClass::class, $required[0]->value);
        $this->assertFalse(SchemaValueValidator::isValid($required[0]->value, $schema));
        $this->assertTrue(SchemaValueValidator::isValid($required[0]->value, $relaxed));
    }

    #[Test]
    public function supported_constraint_families_have_targeted_invalid_mutations(): void
    {
        $schemas = [
            'type' => ['type' => 'string'],
            'const' => ['const' => 'fixed'],
            'enum' => ['type' => 'string', 'enum' => ['a', 'b']],
            'minLength' => ['type' => 'string', 'minLength' => 2],
            'maxLength' => ['type' => 'string', 'maxLength' => 3],
            'pattern' => ['type' => 'string', 'pattern' => '^a+$'],
            'format' => ['type' => 'string', 'format' => 'email'],
            'minimum' => ['type' => 'integer', 'minimum' => 2],
            'maximum' => ['type' => 'integer', 'maximum' => 5],
            'exclusiveMinimum' => ['type' => 'integer', 'exclusiveMinimum' => 0],
            'exclusiveMaximum' => ['type' => 'integer', 'exclusiveMaximum' => 10],
            'multipleOf' => ['type' => 'integer', 'multipleOf' => 2],
            'minItems' => ['type' => 'array', 'minItems' => 2, 'items' => ['type' => 'integer']],
            'maxItems' => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'integer']],
            'uniqueItems' => ['type' => 'array', 'minItems' => 2, 'uniqueItems' => true, 'items' => ['type' => 'integer']],
            'minProperties' => ['type' => 'object', 'minProperties' => 2],
            'maxProperties' => ['type' => 'object', 'maxProperties' => 1],
            'oneOf' => ['oneOf' => [['type' => 'integer'], ['type' => 'object']]],
            'anyOf' => ['anyOf' => [['type' => 'integer'], ['type' => 'object']]],
            'allOf' => ['allOf' => [['type' => 'string'], ['minLength' => 2]]],
            'not' => ['not' => ['type' => 'string']],
        ];

        foreach ($schemas as $keyword => $schema) {
            $mutations = SchemaMutationGenerator::generate($schema, 100, SchemaDataGenerator::createFaker(1));
            $keywords = array_map(static fn($mutation): string => $mutation->keyword, $mutations);
            $this->assertContains($keyword, $keywords, "missing invalid strategy for {$keyword}");
        }
    }

    #[Test]
    public function text_on_wire_mutations_are_judged_as_the_validator_reads_the_text(): void
    {
        // Issue #843: a parameter style reads a lone scalar as a one-item list.
        $targets = static fn(array $schema, bool $textOnWire): array => array_map(
            static fn($mutation): string => $mutation->pointer . ' ' . $mutation->keyword,
            SchemaMutationGenerator::generate($schema, 100, SchemaDataGenerator::createFaker(1), textOnWire: $textOnWire),
        );
        $strings = ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 2];
        $integers = ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 2];

        $this->assertNotContains(' type', $targets($strings, true));
        $this->assertContains(' maxItems', $targets($strings, true));
        $this->assertContains(' type', $targets($strings, false));
        // `["not-an-array"]` is a list: the item breaks its type, not the array.
        $this->assertNotContains(' type', $targets($integers, true));
        // The validator wraps the lone value at every level: [["not-an-array"]].
        $this->assertNotContains(' type', $targets(['type' => 'array', 'items' => $strings, 'maxItems' => 1], true));
        // `false` goes out as the text "false", which the item rejects.
        $notFalse = ['allOf' => [['type' => 'array', 'items' => ['not' => ['const' => 'false']]]]];
        $this->assertContains(' allOf', $targets($notFalse, true));
    }

    #[Test]
    public function integer_multiple_of_mutation_preserves_integer_type_and_other_constraints(): void
    {
        $schema = [
            'type' => 'integer',
            'minimum' => 0,
            'maximum' => 10,
            'multipleOf' => 2,
        ];
        $withoutMultipleOf = $schema;
        unset($withoutMultipleOf['multipleOf']);

        $mutations = SchemaMutationGenerator::generate($schema, 100, SchemaDataGenerator::createFaker(1));
        $multipleOf = array_values(array_filter(
            $mutations,
            static fn($mutation): bool => $mutation->keyword === 'multipleOf',
        ));

        $this->assertCount(1, $multipleOf);
        $this->assertIsInt($multipleOf[0]->value);
        $this->assertTrue(SchemaValueValidator::isValid($multipleOf[0]->value, $withoutMultipleOf));
        $this->assertFalse(SchemaValueValidator::isValid($multipleOf[0]->value, $schema));
    }

    #[Test]
    public function integer_multiple_of_one_omits_impossible_single_constraint_mutation(): void
    {
        $mutations = SchemaMutationGenerator::generate(
            ['type' => 'integer', 'multipleOf' => 1],
            100,
            SchemaDataGenerator::createFaker(1),
        );
        $keywords = array_map(static fn($mutation): string => $mutation->keyword, $mutations);

        $this->assertNotContains('multipleOf', $keywords);
    }

    #[Test]
    public function generates_discriminator_selected_composition_branches(): void
    {
        $cat = [
            'type' => 'object',
            'required' => ['kind', 'meows'],
            'properties' => ['kind' => ['const' => 'cat'], 'meows' => ['type' => 'boolean']],
        ];
        $dog = [
            'type' => 'object',
            'required' => ['kind', 'barks'],
            'properties' => ['kind' => ['const' => 'dog'], 'barks' => ['type' => 'boolean']],
        ];
        $root = ['components' => ['schemas' => ['Cat' => $cat, 'Dog' => $dog]]];
        $converted = OpenApiSchemaConverter::convert([
            'oneOf' => [$cat, $dog],
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['cat' => 'Cat', 'dog' => 'Dog'],
            ],
        ], OpenApiVersion::V3_1, SchemaContext::Request, new DiscriminatorContext($root, true));

        $values = SchemaDataGenerator::generate($converted, 2, seed: 1);

        $this->assertSame('cat', $values[0]['kind']);
        $this->assertArrayHasKey('meows', $values[0]);
        $this->assertSame('dog', $values[1]['kind']);
        $this->assertArrayHasKey('barks', $values[1]);
    }

    #[Test]
    public function unsupported_pattern_reports_an_explicit_generation_limitation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('supported synthesis subset');

        SchemaDataGenerator::generate(['type' => 'string', 'pattern' => '^impossible-literal$'], 1, seed: 1);
    }

    #[Test]
    public function native_const_value_is_generated_exactly(): void
    {
        $this->assertSame(
            ['fixed' => true],
            SchemaDataGenerator::generateOne(['const' => ['fixed' => true]], faker: null, iteration: 0),
        );
    }

    #[Test]
    public function native_prefix_items_generate_a_valid_tuple(): void
    {
        $value = SchemaDataGenerator::generateOne([
            'type' => 'array',
            'prefixItems' => [
                ['const' => 'fixed'],
                ['type' => 'integer'],
            ],
            'items' => false,
        ], faker: null, iteration: 1);

        $this->assertSame('fixed', $value[0]);
        $this->assertIsInt($value[1]);
    }

    #[Test]
    public function native_prefix_items_honor_array_boundaries(): void
    {
        $schema = [
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => 2,
            'prefixItems' => [
                ['const' => 'fixed'],
                ['type' => 'integer'],
            ],
            'items' => false,
        ];

        $values = SchemaDataGenerator::generate($schema, 2, seed: 1);

        $this->assertCount(1, $values[0]);
        $this->assertCount(2, $values[1]);
    }

    #[Test]
    public function prefix_items_do_not_imply_minimum_length_and_respect_max_items(): void
    {
        $schema = [
            'type' => 'array',
            'maxItems' => 1,
            'prefixItems' => [
                ['type' => 'string'],
                ['type' => 'integer'],
                ['type' => 'boolean'],
            ],
        ];

        $values = SchemaDataGenerator::generate($schema, 6, seed: 1);

        $this->assertSame([], $values[0]);
        foreach ($values as $value) {
            $this->assertLessThanOrEqual(1, count($value));
        }
    }

    #[Test]
    public function prefix_items_respect_a_min_items_above_the_prefix_length(): void
    {
        $schema = OpenApiSchemaConverter::convert([
            'type' => 'array',
            'minItems' => 3,
            'prefixItems' => [
                ['type' => 'string'],
                ['type' => 'integer'],
            ],
            'items' => ['type' => 'boolean'],
        ], OpenApiVersion::V3_1);
        $sizes = static fn(int $extraCases): array => array_map(
            static fn(PlannedSchemaCase $case): int => count($case->value),
            BranchCompleteCaseGenerator::generate($schema, seed: 1, extraCases: $extraCases),
        );

        $this->assertSame([3, 3, 3, 3, 3, 3], array_map(count(...), SchemaDataGenerator::generate($schema, 6, seed: 1)));
        $this->assertSame([3], $sizes(0));
        $this->assertSame([3, 3, 3, 3, 3], $sizes(4));
    }

    #[Test]
    public function pinned_plan_overrides_one_of_branch_rotation(): void
    {
        $schema = ['oneOf' => [['type' => 'string'], ['type' => 'integer']]];
        $plan = new CaseSelectionPlan(['/oneOf' => 1]);

        // Iteration 0 rotation would pick branch 0 (string).
        $value = SchemaDataGenerator::generateOne($schema, null, 0, $plan);

        $this->assertIsInt($value);
    }

    #[Test]
    public function pinned_plan_forces_optional_property_presence_and_absence(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['id'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'aud' => ['type' => 'string'],
            ],
        ];

        // Iteration 0 parity would omit optional properties.
        $present = SchemaDataGenerator::generateOne(
            $schema,
            null,
            0,
            new CaseSelectionPlan(['/properties/aud' => SchemaChoicePoint::PRESENT]),
        );
        $this->assertIsArray($present);
        $this->assertArrayHasKey('aud', $present);

        // Iteration 1 parity would include optional properties.
        $absent = SchemaDataGenerator::generateOne(
            $schema,
            null,
            1,
            new CaseSelectionPlan(['/properties/aud' => SchemaChoicePoint::OMITTED]),
        );
        $this->assertIsArray($absent);
        $this->assertArrayNotHasKey('aud', $absent);
    }

    #[Test]
    public function pinned_plan_selects_nullable_branches(): void
    {
        $schema = ['type' => ['string', 'null']];

        // Iteration 0 rotation would produce a string.
        $null = SchemaDataGenerator::generateOne(
            $schema,
            null,
            0,
            new CaseSelectionPlan(['/type' => SchemaChoicePoint::NULL_VALUE]),
        );
        $this->assertNull($null);

        // Iteration 2 rotation would produce null.
        $value = SchemaDataGenerator::generateOne(
            $schema,
            null,
            2,
            new CaseSelectionPlan(['/type' => SchemaChoicePoint::VALUE]),
        );
        $this->assertIsString($value);
    }

    #[Test]
    public function pinned_plan_partitions_nullable_enum_values(): void
    {
        $schema = [
            'type' => ['string', 'null'],
            'enum' => [null, 'member', 'alternate'],
        ];

        $null = SchemaDataGenerator::generateOne(
            $schema,
            null,
            2,
            new CaseSelectionPlan(['/type' => SchemaChoicePoint::NULL_VALUE]),
        );
        $this->assertNull($null);

        $value = SchemaDataGenerator::generateOne(
            $schema,
            null,
            0,
            new CaseSelectionPlan(['/type' => SchemaChoicePoint::VALUE]),
        );
        $this->assertSame('member', $value);
    }

    #[Test]
    public function pinned_plan_selects_the_else_branch_of_a_conditional(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string']],
            'if' => ['properties' => ['kind' => ['const' => 'a']], 'required' => ['kind']],
            'then' => ['properties' => ['kind' => ['const' => 'a']]],
            'else' => ['properties' => ['kind' => ['const' => 'b']]],
        ];

        // Iteration 0 parity would take the `then` branch.
        $value = SchemaDataGenerator::generateOne(
            $schema,
            null,
            0,
            new CaseSelectionPlan(['/if' => 1]),
        );

        $this->assertIsArray($value);
        $this->assertSame('b', $value['kind']);
    }

    #[Test]
    public function pinned_plan_forces_minimum_array_sizes(): void
    {
        $schema = [
            'type' => 'array',
            'minItems' => 0,
            'items' => ['type' => 'string'],
        ];

        // Iteration 0 rotation would produce the minItems=0 empty array.
        $value = SchemaDataGenerator::generateOne(
            $schema,
            null,
            0,
            new CaseSelectionPlan(['/items' => 1]),
        );

        $this->assertIsArray($value);
        $this->assertNotSame([], $value);
    }

    #[Test]
    public function max_properties_trimming_spares_pinned_present_properties(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'maxProperties' => 2,
            'properties' => [
                'kind' => ['type' => 'string'],
                'a' => ['type' => 'integer'],
                'b' => ['type' => 'string'],
            ],
        ];

        // Odd parity includes both optionals; the maxProperties trim must
        // drop the unpinned one, not the pinned target.
        $value = SchemaDataGenerator::generateOne(
            $schema,
            null,
            3,
            new CaseSelectionPlan(['/properties/a' => SchemaChoicePoint::PRESENT]),
        );

        $this->assertIsArray($value);
        $this->assertArrayHasKey('a', $value);
        $this->assertLessThanOrEqual(2, count($value));
    }

    #[Test]
    public function pinned_plan_selects_the_else_branch_of_an_all_of_conditional(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string']],
            'allOf' => [
                [
                    'if' => ['properties' => ['kind' => ['const' => 'a']], 'required' => ['kind']],
                    'then' => ['properties' => ['kind' => ['const' => 'a']]],
                    'else' => ['properties' => ['kind' => ['const' => 'b']]],
                ],
            ],
        ];

        // Rotation only ever takes the if+then side of an allOf conditional;
        // the trailing pinned branch selects the none-match state, where
        // every conditional's else applies.
        $value = SchemaDataGenerator::generateOne($schema, null, 0, new CaseSelectionPlan(['/allOf' => 1]));

        $this->assertIsArray($value);
        $this->assertSame('b', $value['kind']);
    }

    #[Test]
    public function pinned_conditional_branch_suppresses_the_other_conditionals(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['petType'],
            'properties' => ['petType' => ['type' => 'string', 'enum' => ['cat', 'dog']]],
            'allOf' => [
                [
                    'if' => ['properties' => ['petType' => ['const' => 'cat']], 'required' => ['petType']],
                    'then' => ['required' => ['meow'], 'properties' => ['meow' => ['type' => 'string']]],
                ],
                [
                    'if' => ['properties' => ['petType' => ['const' => 'dog']], 'required' => ['petType']],
                    'then' => ['required' => ['bark'], 'properties' => ['bark' => ['type' => 'string']]],
                ],
            ],
        ];

        // Iteration 1 rotation would select the dog conditional; the pin must
        // hold the cat branch AND keep the value out of the dog `if`, so the
        // result satisfies the complete schema, not just the pinned slice.
        $value = SchemaDataGenerator::generateOne($schema, null, 1, new CaseSelectionPlan(['/allOf' => 0]));

        $this->assertIsArray($value);
        $this->assertSame('cat', $value['petType']);
        $this->assertArrayHasKey('meow', $value);
        $this->assertTrue(SchemaValueValidator::isValid($value, $schema));
    }

    #[Test]
    public function pinned_conditional_branch_keeps_overlapping_conditionals_satisfiable(): void
    {
        // Two conditionals fire on the same `if`; the only valid state with
        // flag=true satisfies BOTH thens. Pinning one branch must not force
        // the other conditional out of existence.
        $schema = [
            'type' => 'object',
            'required' => ['flag'],
            'properties' => ['flag' => ['type' => 'boolean']],
            'allOf' => [
                [
                    'if' => ['properties' => ['flag' => ['const' => true]], 'required' => ['flag']],
                    'then' => ['required' => ['a'], 'properties' => ['a' => ['type' => 'string']]],
                ],
                [
                    'if' => ['properties' => ['flag' => ['const' => true]], 'required' => ['flag']],
                    'then' => ['required' => ['b'], 'properties' => ['b' => ['type' => 'string']]],
                ],
            ],
        ];

        $value = SchemaDataGenerator::generateOne($schema, null, 0, new CaseSelectionPlan(['/allOf' => 0]));

        $this->assertIsArray($value);
        $this->assertArrayHasKey('a', $value);
        $this->assertArrayHasKey('b', $value);
        $this->assertTrue(SchemaValueValidator::isValid($value, $schema));
    }

    #[Test]
    public function merge_combines_not_constraints_conjunctively(): void
    {
        $merged = SchemaDataGenerator::mergeSchemas(
            ['type' => 'string', 'not' => ['const' => 'a']],
            ['not' => ['const' => 'b']],
        );

        // ¬A ∧ ¬B ⟺ ¬(A ∨ B): both exclusions must survive the merge.
        $this->assertSame(['anyOf' => [['const' => 'a'], ['const' => 'b']]], $merged['not']);
    }

    #[Test]
    public function merge_treats_boolean_not_schemas_as_conjunction_operands(): void
    {
        // JSON Schema 2020-12 booleans: `not: false` is a no-op (nothing
        // matches false), `not: true` rejects everything. Neither may
        // displace or be displaced by a real exclusion.
        $exclusion = ['const' => 'forbidden'];

        $this->assertSame(
            $exclusion,
            SchemaDataGenerator::mergeSchemas(['not' => $exclusion], ['not' => false])['not'],
        );
        $this->assertSame(
            $exclusion,
            SchemaDataGenerator::mergeSchemas(['not' => false], ['not' => $exclusion])['not'],
        );
        $this->assertTrue(SchemaDataGenerator::mergeSchemas(['not' => $exclusion], ['not' => true])['not']);
        $this->assertFalse(SchemaDataGenerator::mergeSchemas(['not' => false], ['not' => false])['not']);
    }

    #[Test]
    public function merge_intersects_enum_domains(): void
    {
        // Both enums are assertions; plain array_merge would let the right
        // side displace the left and silently widen the admissible domain.
        $this->assertSame(
            ['b'],
            SchemaDataGenerator::mergeSchemas(['enum' => ['a', 'b']], ['enum' => ['c', 'b']])['enum'],
        );
        // Right-side order is preserved so unconflicted merges keep the
        // historical rotation picks bit-for-bit.
        $this->assertSame(
            ['b', 'a'],
            SchemaDataGenerator::mergeSchemas(['enum' => ['a', 'b']], ['enum' => ['b', 'a']])['enum'],
        );
        $this->assertSame(
            [],
            SchemaDataGenerator::mergeSchemas(['enum' => ['a']], ['enum' => ['c']])['enum'],
        );
    }

    #[Test]
    public function merge_intersects_type_constraints(): void
    {
        $this->assertSame(
            ['integer'],
            SchemaDataGenerator::mergeSchemas(
                ['type' => 'integer'],
                ['type' => ['string', 'integer']],
            )['type'],
        );
        // An unconflicted merge keeps the right side verbatim, string form
        // included, so historical output is untouched.
        $this->assertSame(
            'string',
            SchemaDataGenerator::mergeSchemas(['type' => ['string', 'null']], ['type' => 'string'])['type'],
        );
        $this->assertSame(
            [],
            SchemaDataGenerator::mergeSchemas(['type' => 'integer'], ['type' => 'string'])['type'],
        );
    }

    #[Test]
    public function merge_narrows_number_and_integer_to_integer(): void
    {
        // integer is the zero-fraction subtype of number (2020-12 §6.1.1):
        // the conjunction is integer in either direction, never empty.
        $this->assertSame(
            ['integer'],
            SchemaDataGenerator::mergeSchemas(['type' => 'integer'], ['type' => 'number'])['type'],
        );
        $this->assertSame(
            'integer',
            SchemaDataGenerator::mergeSchemas(['type' => 'number'], ['type' => 'integer'])['type'],
        );
        $this->assertSame(
            ['string', 'integer'],
            SchemaDataGenerator::mergeSchemas(
                ['type' => ['string', 'integer']],
                ['type' => ['string', 'number']],
            )['type'],
        );
    }

    #[Test]
    public function merge_marks_conflicting_value_domains_empty(): void
    {
        // A const conflicting with the other side's const or enum is a
        // static proof the conjunction is empty; the marker lets planned
        // generation prove a dead end instead of guessing from failures.
        $this->assertSame(
            [],
            SchemaDataGenerator::mergeSchemas(['const' => 'a'], ['const' => 'b'])['enum'],
        );
        $this->assertSame(
            [],
            SchemaDataGenerator::mergeSchemas(['const' => 'a'], ['enum' => ['b', 'c']])['enum'],
        );
        $this->assertSame(
            [],
            SchemaDataGenerator::mergeSchemas(['enum' => ['b', 'c']], ['const' => 'a'])['enum'],
        );
        // Compatible const/enum pairs stay untouched.
        $this->assertArrayNotHasKey(
            'enum',
            SchemaDataGenerator::mergeSchemas(['const' => 'a'], ['const' => 'a']),
        );
        $this->assertSame(
            ['a', 'b'],
            SchemaDataGenerator::mergeSchemas(['const' => 'a'], ['enum' => ['a', 'b']])['enum'],
        );
    }

    #[Test]
    public function merge_keeps_an_empty_enum_marker_through_later_merges(): void
    {
        // enum: [] states the conjunction is empty — whether user-authored
        // or a conflict marker from an earlier merge. Intersecting with any
        // later enum must stay empty; array_merge displacement would erase
        // the contradiction and forfeit the dead-end proof.
        $conflicted = SchemaDataGenerator::mergeSchemas(['const' => 'a'], ['const' => 'b']);
        $this->assertSame(
            [],
            SchemaDataGenerator::mergeSchemas($conflicted, ['enum' => ['a', 'b']])['enum'],
        );
        $this->assertSame(
            [],
            SchemaDataGenerator::mergeSchemas(['enum' => []], ['enum' => ['a']])['enum'],
        );
        $this->assertSame(
            [],
            SchemaDataGenerator::mergeSchemas(['enum' => ['a']], ['enum' => []])['enum'],
        );
    }

    #[Test]
    public function merge_intersects_enum_domains_by_json_equality(): void
    {
        // JSON Schema equality is mathematical for numbers (2020-12
        // §4.2.2): 1 and 1.0 are the same value, so neither enum empties
        // the other.
        $this->assertSame(
            [1.0],
            SchemaDataGenerator::mergeSchemas(['enum' => [1]], ['enum' => [1.0]])['enum'],
        );
        $this->assertSame(
            [1],
            SchemaDataGenerator::mergeSchemas(['enum' => [1.0]], ['enum' => [1]])['enum'],
        );
    }

    #[Test]
    public function planned_enum_generation_filters_values_excluded_by_not(): void
    {
        // Rotation alone cannot escape a long excluded prefix; the planned
        // path must restrict the finite enum domain to admissible values.
        $excluded = [];
        foreach (range(0, 8) as $i) {
            $excluded[] = ['const' => "v{$i}"];
        }
        $schema = [
            'type' => 'string',
            'enum' => ['v0', 'v1', 'v2', 'v3', 'v4', 'v5', 'v6', 'v7', 'v8', 'other'],
            'not' => ['anyOf' => $excluded],
        ];

        $value = SchemaDataGenerator::generateOne($schema, null, 10, new CaseSelectionPlan([]));

        $this->assertSame('other', $value);
    }

    #[Test]
    public function planned_not_generation_retries_nearby_iterations_before_falling_back(): void
    {
        // Iteration 1 rotates the enum onto the excluded value; the planned
        // path must probe nearby iterations instead of giving up on the
        // first miss.
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string', 'enum' => ['other', 'cat']]],
            'not' => ['properties' => ['kind' => ['const' => 'cat']], 'required' => ['kind']],
        ];

        $value = SchemaDataGenerator::generateOne($schema, null, 1, new CaseSelectionPlan([]));

        $this->assertIsArray($value);
        $this->assertSame('other', $value['kind']);
    }

    #[Test]
    public function pinned_none_match_branch_avoids_every_conditional(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['petType'],
            'properties' => ['petType' => ['type' => 'string']],
            'allOf' => [
                [
                    'if' => ['properties' => ['petType' => ['const' => 'cat']], 'required' => ['petType']],
                    'then' => ['required' => ['meow'], 'properties' => ['meow' => ['type' => 'string']]],
                ],
                [
                    'if' => ['properties' => ['petType' => ['const' => 'dog']], 'required' => ['petType']],
                    'then' => ['required' => ['bark'], 'properties' => ['bark' => ['type' => 'string']]],
                ],
            ],
        ];

        $value = SchemaDataGenerator::generateOne($schema, null, 0, new CaseSelectionPlan(['/allOf' => 2]));

        $this->assertIsArray($value);
        $this->assertNotContains($value['petType'], ['cat', 'dog']);
        $this->assertTrue(SchemaValueValidator::isValid($value, $schema));
    }

    #[Test]
    public function pinned_plan_reaches_a_nested_choice_point_through_pointers(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'aud' => [
                    'oneOf' => [
                        ['type' => 'string'],
                        ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $value = SchemaDataGenerator::generateOne(
            $schema,
            null,
            0,
            new CaseSelectionPlan([
                '/properties/aud' => SchemaChoicePoint::PRESENT,
                '/properties/aud/oneOf' => 1,
            ]),
        );

        $this->assertIsArray($value);
        $this->assertIsArray($value['aud']);
    }

    #[Test]
    public function keeps_an_https_uri_that_a_seed_already_generated(): void
    {
        $schema = ['type' => 'string', 'format' => 'uri', 'pattern' => '^https://'];

        // The first two draws of a seed were tried before the repair existed.
        // Their text depends on the Faker release, so it is drawn here too.
        $kept = [0, 0];
        for ($seed = 1; $seed <= 100; $seed++) {
            $faker = Factory::create();
            $faker->seed($seed);
            foreach ([$faker->url(), $faker->url()] as $draw => $uri) {
                if (str_starts_with($uri, 'https://')) {
                    $this->assertSame([$uri], SchemaDataGenerator::generate($schema, 1, $seed), "seed {$seed}");
                    $this->assertSame($uri, BranchCompleteCaseGenerator::generate($schema, $seed)[0]->value, "seed {$seed}");
                    $kept[$draw]++;

                    break;
                }
            }
        }

        $this->assertGreaterThan(0, $kept[0]);
        $this->assertGreaterThan(0, $kept[1]);
    }

    #[Test]
    public function generates_the_same_https_uri_for_the_same_seed(): void
    {
        $schema = ['type' => 'string', 'format' => 'uri', 'pattern' => '^https://'];
        $seeds = range(1, 20);
        $generate = static fn(int $seed): array => SchemaDataGenerator::generate($schema, 1, $seed);

        $this->assertSame(array_map($generate, $seeds), array_map($generate, $seeds));
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[Test]
    #[DataProvider('provideGenerates_a_format_value_its_sibling_keywords_acceptCases')]
    public function generates_a_format_value_its_sibling_keywords_accept(array $schema): void
    {
        for ($seed = 1; $seed <= 50; $seed++) {
            foreach (SchemaDataGenerator::generate($schema, 3, $seed) as $value) {
                $this->assertTrue(SchemaValueValidator::isValid($value, $schema), "seed {$seed}");
            }
        }
    }

    #[Test]
    public function leaves_a_format_on_its_own_unchanged(): void
    {
        $faker = Factory::create();
        $faker->seed(1);
        $this->assertSame(
            [$faker->url(), $faker->url(), $faker->url()],
            SchemaDataGenerator::generate(['type' => 'string', 'format' => 'uri'], 3, 1),
        );
    }

    #[Test]
    public function refuses_an_impossible_format_without_filling_a_large_max_length(): void
    {
        memory_reset_peak_usage();

        try {
            SchemaDataGenerator::generate(['type' => 'string', 'format' => 'uri', 'pattern' => '^ftp://', 'maxLength' => 1_000_000], 1, 1);
            $this->fail('Expected the generator to give up.');
        } catch (FuzzGenerationException) {
            // Filling it would take tens of MiB.
            $this->assertLessThan(memory_get_usage() + 8 * 1024 * 1024, memory_get_peak_usage());
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[Test]
    #[DataProvider('provideRefuses_a_format_value_it_cannot_reconcile_with_its_siblingsCases')]
    public function refuses_a_format_value_it_cannot_reconcile_with_its_siblings(array $schema): void
    {
        $this->expectException(FuzzGenerationException::class);

        SchemaDataGenerator::generate($schema, 1, 1);
    }

    #[Test]
    public function generates_anchored_sequences_of_fixed_width_classes_and_separators(): void
    {
        $cases = [
            '^[0-9]{4}-[0-9]{2}$' => '0000-00',
            '^[A-Z]{3}-[0-9]{4}$' => 'AAA-0000',
            '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$' => '0000-00-00 00:00:00',
        ];

        foreach ($cases as $pattern => $first) {
            $values = SchemaDataGenerator::generate(['type' => 'string', 'pattern' => $pattern], 5, seed: 1);

            $this->assertSame($first, $values[0]);
            foreach ($values as $value) {
                $this->assertMatchesRegularExpression('~' . $pattern . '~', $value);
            }
        }
    }

    #[Test]
    public function samples_class_sequences_reproducibly(): void
    {
        $schema = ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}$'];

        $values = SchemaDataGenerator::generate($schema, 3, seed: 42);
        $fallback = [SchemaDataGenerator::generateOne($schema, null, 1), SchemaDataGenerator::generateOne($schema, null, 2)];

        $this->assertSame($values, SchemaDataGenerator::generate($schema, 3, seed: 42));
        $this->assertNotSame($values, SchemaDataGenerator::generate($schema, 3, seed: 43));
        $this->assertCount(3, array_unique($values));
        $this->assertNotSame($fallback[0], $fallback[1]);
        foreach ($fallback as $value) {
            $this->assertMatchesRegularExpression('/^[0-9]{4}-[0-9]{2}$/', $value);
        }
    }

    #[Test]
    public function generates_class_sequences_with_literal_prefixes_escapes_and_implicit_widths(): void
    {
        foreach (['^[A-Z][0-9]{3}$', '^INV-[0-9]{6}$', '^[0-9]{2}\\.[0-9]{2}$', '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$'] as $pattern) {
            foreach (SchemaDataGenerator::generate(['type' => 'string', 'pattern' => $pattern], 3, seed: 1) as $value) {
                $this->assertMatchesRegularExpression('~' . $pattern . '~', $value);
            }
        }
        $this->assertSame('A000', SchemaDataGenerator::generate(['type' => 'string', 'pattern' => '^[A-Z][0-9]{3}$'], 1, seed: 1)[0]);
    }

    #[Test]
    public function combines_class_sequence_characters_across_classes(): void
    {
        $schema = [
            'type' => 'array',
            'items' => ['type' => 'string', 'pattern' => '^[01]-[01]$'],
            'uniqueItems' => true,
            'minItems' => 3,
            'maxItems' => 3,
        ];

        foreach (range(1, 5) as $seed) {
            foreach (SchemaDataGenerator::generate($schema, 3, seed: $seed) as $value) {
                $this->assertCount(3, array_unique($value));
            }
        }
        $this->assertSame(
            ['0-0', '1-0', '0-1'],
            array_map(
                static fn(int $iteration): string => SchemaDataGenerator::generateOne($schema['items'], null, $iteration),
                [0, 1, 2],
            ),
        );
    }

    #[Test]
    public function generates_a_class_sequence_with_a_newline_literal(): void
    {
        $value = SchemaDataGenerator::generate(['type' => 'string', 'pattern' => "^[0-9]{2}\n[0-9]{2}$"], 1, seed: 1)[0];

        $this->assertSame("00\n00", $value);
    }

    #[Test]
    public function generates_a_class_sequence_only_when_its_fixed_length_is_allowed(): void
    {
        $pattern = '^[0-9]{4}-[0-9]{2}$';

        $this->assertSame(['0000-00'], SchemaDataGenerator::generate(['type' => 'string', 'pattern' => $pattern, 'minLength' => 7, 'maxLength' => 7], 1, seed: 1));
        foreach ([['minLength' => 8], ['maxLength' => 6]] as $bounds) {
            try {
                SchemaDataGenerator::generate(['type' => 'string', 'pattern' => $pattern] + $bounds, 1, seed: 1);
                $this->fail('Expected the sequence to be refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('supported synthesis subset', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function refuses_a_class_sequence_over_budget_before_allocating(): void
    {
        foreach (['^[0-9]{6000}-[0-9]{6000}$', '^[0-9]{99999999999999999999}-[0-9]$', '^' . str_repeat('[0-9]', 33) . '$'] as $pattern) {
            memory_reset_peak_usage();

            try {
                SchemaDataGenerator::generate(['type' => 'string', 'pattern' => $pattern], 1, seed: 1);
                $this->fail('Expected the sequence to be refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('supported synthesis subset', $exception->getMessage());
                $this->assertLessThan(memory_get_usage() + 1024 * 1024, memory_get_peak_usage());
            }
        }

        $this->assertSame(
            [str_repeat('0', 32)],
            SchemaDataGenerator::generate(['type' => 'string', 'pattern' => '^' . str_repeat('[0-9]', 32) . '$'], 1, seed: 1),
        );
    }

    #[Test]
    #[DataProvider('provideKeeps_patterns_outside_the_class_sequence_subset_unsupportedCases')]
    public function keeps_patterns_outside_the_class_sequence_subset_unsupported(string $pattern): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('supported synthesis subset');

        SchemaDataGenerator::generate(['type' => 'string', 'pattern' => $pattern], 1, seed: 1);
    }

    #[Test]
    public function keeps_the_values_earlier_strategies_gave_sequence_patterns(): void
    {
        $this->assertSame(['abc', 'abc', 'abc'], SchemaDataGenerator::generate(['type' => 'string', 'pattern' => '^[a-z]{1}[a-z]{2}$'], 3, seed: 1));
        $schema = ['type' => 'string', 'pattern' => '^[a-z]{4}-[0-9]{1}$'];
        foreach (range(0, 9) as $iteration) {
            $this->assertSame('test-' . $iteration, SchemaDataGenerator::generateOne($schema, null, $iteration));
        }
        $this->assertSame(
            ['test-0', 'test-1', 'test-2', 'test-3', 'test-4', 'test-5', 'test-6', 'test-7', 'test-8', 'test-9'],
            SchemaDataGenerator::generate($schema, 10, seed: 1),
        );
    }

    #[Test]
    public function keeps_format_repair_draws_for_a_sequence_pattern_beside_a_format(): void
    {
        // The repair must not draw more for a pattern it could synthesize as class
        // sequences: it draws the same dates as for an equivalent pattern it cannot
        // synthesize. Compared with each other, not pinned, because faker's dates
        // differ between faker versions.
        $schema = ['type' => 'string', 'format' => 'date', 'pattern' => '^20[0-9]{2}-[0-9]{2}-[0-9]{2}$'];
        $unsynthesizable = ['pattern' => '^(?=20)[0-9]{4}-[0-9]{2}-[0-9]{2}$'] + $schema;

        foreach ([1, 2, 3, 7, 42] as $seed) {
            $values = SchemaDataGenerator::generate($schema, 3, seed: $seed);
            $this->assertSame(SchemaDataGenerator::generate($unsynthesizable, 3, seed: $seed), $values);
            foreach ($values as $value) {
                $this->assertMatchesRegularExpression('/^20\d{2}-\d{2}-\d{2}$/', $value);
            }
        }
    }

    #[Test]
    public function synthesizes_a_sibling_class_sequence_during_the_format_repair(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['target', 'month'],
            'properties' => [
                'target' => ['type' => 'string', 'format' => 'uri', 'pattern' => '^https://'],
                'month' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}$'],
            ],
        ];

        foreach (range(1, 5) as $seed) {
            foreach (SchemaDataGenerator::generate($schema, 3, seed: $seed) as $value) {
                $this->assertStringStartsWith('https://', $value['target']);
                $this->assertMatchesRegularExpression('/^[0-9]{4}-[0-9]{2}$/', $value['month']);
            }
        }
    }
}
