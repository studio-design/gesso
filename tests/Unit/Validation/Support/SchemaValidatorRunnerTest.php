<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;

use InvalidArgumentException;
use Opis\JsonSchema\Exceptions\DuplicateSchemaIdException;
use Opis\JsonSchema\Exceptions\InvalidKeywordException;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Exceptions\UnresolvedReferenceException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionProperty;
use stdClass;
use Studio\Gesso\IssueProperties;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\GroupsSchemaViolations;
use Studio\Gesso\Validation\Support\NamedError;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\SchemaViolation;
use WeakReference;

use function array_column;
use function array_fill;
use function array_fill_keys;
use function array_filter;
use function array_map;
use function array_pop;
use function array_unique;
use function array_values;
use function count;
use function gc_collect_cycles;
use function get_object_vars;
use function implode;
use function intdiv;
use function json_decode;
use function json_encode;
use function memory_get_usage;
use function range;
use function sprintf;
use function str_contains;
use function str_repeat;

class SchemaValidatorRunnerTest extends TestCase
{
    use GroupsSchemaViolations;

    protected function setUp(): void
    {
        parent::setUp();
        SchemaValidatorRunner::clearShared();
    }

    protected function tearDown(): void
    {
        SchemaValidatorRunner::configureSharedBudget(null);
        SchemaValidatorRunner::clearShared();
        parent::tearDown();
    }

    /** @return iterable<string, array{0: string, 1: string, 2: list<?array{string, list<string>, bool}>, 3?: int}> */
    public static function provideValidate_structured_names_missing_and_unexpected_membersCases(): iterable
    {
        $closed = '{"type":"object","properties":{"id":{"type":"integer"}},"additionalProperties":false}';
        $required = '{"type":"object","required":["id","name","sku","a/b~c","7"]}';
        $many = json_encode((object) array_fill_keys(array_map(static fn(int $i): string => "p{$i}", range(1, 21)), 1), JSON_THROW_ON_ERROR);

        yield 'missing, in required order' => [$required, '{"sku":2,"id":1}', [['missing', ['name', 'a/b~c', '7'], false]]];
        yield 'a present null is not missing' => [$required, '{"id":1,"name":null,"sku":2,"7":1}', [['missing', ['a/b~c'], false]]];
        yield 'missing, cut at max_errors' => [$required, '{}', [['missing', ['id', 'name'], true]], 2];
        yield 'unexpected, exact names' => [$closed, '{"extra, a":1,"id":1,"extra/b~":null,"123":1,"":1}', [['unexpected', ['extra, a', 'extra/b~', '123', ''], false]]];
        yield 'unexpected, 21 names' => [$closed, $many, [['unexpected', array_map(static fn(int $i): string => "p{$i}", range(1, 20)), true]]];
        yield 'an overlong name is left out' => [$closed, '{"' . str_repeat('é', 81) . '":1,"' . str_repeat('é', 80) . '":1}', [['unexpected', [str_repeat('é', 80)], true]]];
        yield 'withheld under a credential-like name' => [
            '{"type":"object","properties":{"token":' . $closed . '}}', '{"token":{"abc":1}}', [['unexpected', [], true]],
        ];
        yield 'missing names come from the spec, so they stay' => [
            '{"type":"object","properties":{"token":{"type":"object","required":["value"]}}}', '{"token":{}}', [['missing', ['value'], false]],
        ];
        yield 'unevaluatedProperties' => [
            '{"$schema":"https://json-schema.org/draft/2020-12/schema","type":"object","allOf":[{"properties":{"id":true}}],"unevaluatedProperties":false}',
            '{"id":1,"x":1}', [['unexpected', ['x'], false]],
        ];
        yield 'several issues' => [
            '{"type":"object","properties":{"n":{"type":"object","required":["a"]},"m":{"type":"string"},"o":{"type":"object","additionalProperties":false}}}',
            '{"n":{},"m":1,"o":{"x":1}}',
            [['missing', ['a'], false], null, ['unexpected', ['x'], false]],
        ];
        yield 'other keywords' => ['{"type":"object","minProperties":1}', '{}', [null]];
        yield 'a schema for additional members reports each value' => ['{"type":"object","additionalProperties":{"type":"string"}}', '{"x":1}', [null]];
    }

    /**
     * Issue #938: opis-only extension keywords are unknown keywords or literal
     * values, as any JSON Schema validator reads them.
     *
     * @return iterable<string, array{array<string, mixed>, mixed, string}>
     */
    public static function provideOpis_extension_keywords_are_read_as_json_schema_reads_themCases(): iterable
    {
        $ref = static fn(string $keyword): array => [
            'properties' => ['a' => ['$ref' => '#/$defs/i', $keyword => 'x']],
            '$defs' => ['i' => ['type' => 'integer']],
        ];

        yield 'allowFilters: $filters is ignored' => [['type' => 'string', '$filters' => 'nope'], 'x', 'valid'];
        yield 'allowSlots: $slots is ignored' => [['type' => 'integer', '$slots' => ['s' => false]], 5, 'valid'];
        yield 'allowSlots: a malformed $slots is ignored' => [['type' => 'integer', '$slots' => 'x'], 5, 'valid'];
        yield 'allowSlots: $inject beside $ref is ignored' => [$ref('$inject'), ['a' => 1], 'valid'];
        yield 'allowPragmas: a malformed $pragma is ignored' => [['type' => 'integer', '$pragma' => 'x'], 5, 'valid'];
        yield 'allowKeywordValidators: $pragma cast does not coerce' => [['type' => 'integer', '$pragma' => ['cast' => 'integer']], '5', 'invalid'];
        yield 'allowMappers: $map beside $ref is ignored' => [$ref('$map'), ['a' => 1], 'valid'];
        yield 'allowGlobals: $globals beside $ref is ignored' => [$ref('$globals'), ['a' => 1], 'valid'];
        yield 'allowTemplates: $ref is not a URI template' => [
            ['$ref' => '#/$defs/{x}', '$vars' => ['x' => 'a'], '$defs' => ['a' => ['type' => 'integer']]],
            's',
            UnresolvedReferenceException::class,
        ];
        yield 'allowRelativeJsonPointerInRef: $ref is not a relative pointer' => [
            ['properties' => ['a' => ['type' => 'integer'], 'b' => ['$ref' => '1/a']]],
            ['a' => 1, 'b' => 's'],
            UnresolvedReferenceException::class,
        ];
        $data = ['properties' => ['a' => ['const' => ['$data' => '/b']]]];
        yield 'allowDataKeyword: $data is not read from the instance' => [$data, ['a' => 1, 'b' => 1], 'invalid'];
        yield 'allowDataKeyword: $data is a literal value' => [$data, ['a' => ['$data' => '/b'], 'b' => 1], 'valid'];
        yield 'allowDataKeyword: a numeric keyword holding $data is a schema error' => [
            ['properties' => ['a' => ['minimum' => ['$data' => '/p']]]],
            ['a' => 1, 'p' => 0],
            InvalidKeywordException::class,
        ];
        yield 'allowExclusiveMinMaxAsBool: a boolean bound is a schema error' => [['minimum' => 5, 'exclusiveMinimum' => true], 6, InvalidKeywordException::class];
        // Kept on deliberately: the converter rewrites `dependencies` in every OAS version.
        yield 'keepDependenciesKeyword: dependencies is still enforced' => [['dependencies' => ['a' => ['b']]], ['a' => 1], 'invalid'];
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideRunners_with_different_max_errors_do_not_share_a_validatorCases(): iterable
    {
        yield 'capped first' => [1, 20];
        yield 'uncapped first' => [20, 1];
    }

    /**
     * @return iterable<string, array{callable(): void}>
     */
    public static function provideDropping_the_cached_specs_empties_the_shared_schemasCases(): iterable
    {
        yield 'clearCache()' => [OpenApiSpecLoader::clearCache(...)];
        yield 'reset()' => [OpenApiSpecLoader::reset(...)];
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function provideA_run_that_max_errors_cut_marks_its_last_violationCases(): iterable
    {
        // Each array caps on its own (5 + 5 + required + minProperties), so a
        // run collects more than max_errors and still cuts some.
        yield 'stop at the first error' => [1, 1, true];
        yield 'capped per array' => [5, 12, true];
        yield 'one below the largest array' => [14, 30, true];
        // Opis does not say whether a full array had more, so a full one reads as cut.
        yield 'exactly the largest array' => [15, 32, true];
        yield 'above every array' => [16, 32, false];
        yield 'unlimited' => [0, 32, false];
    }

    // ============================================================
    // A property that fails is not reported again by
    // additionalProperties (issues #159, #811)
    //
    // opis/json-schema before 2.6.2 left a property that failed its
    // `properties` or `patternProperties` schema unmarked as checked, so
    // `additionalProperties` evaluated it again and reported a second,
    // wrong error (opis/json-schema#148). composer.json requires 2.6.2,
    // so these tests pin opis's behaviour, including in the
    // lowest-dependency lane.
    // ============================================================

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string, string}>
     */
    public static function provideA_failed_property_is_not_reported_again_by_additional_propertiesCases(): iterable
    {
        $pattern = ['type' => 'object', 'patternProperties' => ['^x-' => ['type' => 'boolean']]];
        $declared = ['type' => 'object', 'properties' => ['R' => ['type' => 'integer']]];

        yield 'patternProperties, schema-valued additionalProperties' => [
            [...$pattern, 'additionalProperties' => ['type' => 'integer']], ['x-on' => 'maybe'], '/x-on', '/patternProperties/^x-/type',
        ];
        yield 'patternProperties, additionalProperties false' => [
            [...$pattern, 'additionalProperties' => false], ['x-on' => 'maybe'], '/x-on', '/patternProperties/^x-/type',
        ];
        yield 'properties, schema-valued additionalProperties' => [
            [...$declared, 'additionalProperties' => ['type' => 'boolean']], ['R' => 'abc'], '/R', '/properties/R/type',
        ];
        yield 'properties, additionalProperties false' => [
            [...$declared, 'additionalProperties' => false], ['R' => 'abc'], '/R', '/properties/R/type',
        ];
    }

    #[Test]
    public function pointers_escape_names_as_rfc_6901_and_nothing_more(): void
    {
        foreach (['x y' => '/x y', '名前' => '/名前', 'a%b' => '/a%b', 'a/b~c' => '/a~1b~0c', '' => '/'] as $name => $pointer) {
            $schema = (object) ['type' => 'object', 'properties' => (object) [$name => (object) ['type' => 'string']]];

            $violation = (new SchemaValidatorRunner(20))->validateStructured($schema, (object) [$name => 1])[0];

            $this->assertSame([$pointer, "/properties{$pointer}/type"], [$violation->instancePath, $violation->schemaPointer]);
        }
    }

    #[Test]
    public function the_display_path_keeps_control_characters_out_of_the_message(): void
    {
        $schema = (object) ['type' => 'object', 'additionalProperties' => (object) ['type' => 'string']];

        $violation = (new SchemaValidatorRunner(20))->validateStructured($schema, (object) ["é\n\e[31m" => 1])[0];

        $this->assertSame("/é\n\e[31m", $violation->instancePath);
        $this->assertSame('/é\n\033[31m', $violation->displayPath());
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[Test]
    #[DataProvider('provideOpis_extension_keywords_are_read_as_json_schema_reads_themCases')]
    public function opis_extension_keywords_are_read_as_json_schema_reads_them(array $schema, mixed $data, string $expected): void
    {
        $schema['$schema'] = 'https://json-schema.org/draft/2020-12/schema';
        $runner = new SchemaValidatorRunner(1);

        try {
            $verdict = $runner->validateStructured(ObjectConverter::convert($schema), ObjectConverter::convert($data)) === [] ? 'valid' : 'invalid';
        } catch (SchemaException $exception) {
            $verdict = $exception::class;
        }

        $this->assertSame($expected, $verdict);
    }

    #[Test]
    public function additional_items_is_still_enforced_under_draft_07(): void
    {
        // `keepAdditionalItemsKeyword` only matters under 2020-12, where an
        // array `items` (the only form `additionalItems` reads) is itself an error.
        $violations = (new SchemaValidatorRunner(1))->validateStructured(
            ObjectConverter::convert(['items' => [['type' => 'integer']], 'additionalItems' => false]),
            [1, 'x'],
        );

        $this->assertCount(1, $violations);
        $this->assertSame('additionalItems', $violations[0]->keyword);
    }

    #[Test]
    public function unevaluated_items_preserve_contains_bounds_and_error_paths(): void
    {
        $schema = ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'unevaluatedItems' => false];
        $strings = ['contains' => ['type' => 'string']];
        foreach ([1, 20] as $limit) {
            $runner = new SchemaValidatorRunner($limit);
            foreach ([
                [$strings + ['minContains' => 2], ['a'], 'minContains'],
                [$strings + ['minContains' => 0, 'maxContains' => 1], ['a', 'b'], 'maxContains'],
                [$strings + ['minContains' => 0, 'maxContains' => 1], [1], 'unevaluatedItems'],
                [['contains' => false, 'minContains' => 0], ['a'], 'unevaluatedItems'],
                [['prefixItems' => [true]], ['a', 'b'], 'unevaluatedItems'],
            ] as [$keywords, $data, $expected]) {
                $errors = $runner->validateStructured(ObjectConverter::convert($schema + $keywords), $data);
                $this->assertNotEmpty($errors);
                $this->assertSame($expected, $errors[0]->keyword);
                $this->assertSame('/' . $expected, $errors[0]->schemaPointer);
            }
            $errors = $runner->validateStructured(ObjectConverter::convert($schema + $strings), [1, 2]);
            $this->assertSame('/0', $errors[0]->instancePath);
            $this->assertSame('/contains/type', $errors[0]->schemaPointer);
            $this->assertCount($limit === 1 ? 1 : 2, $errors);
        }
    }

    #[Test]
    public function malformed_contains_is_a_compile_error_even_with_zero_minimum(): void
    {
        $this->expectException(InvalidKeywordException::class);
        (new SchemaValidatorRunner(1))->compile(ObjectConverter::convert([
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'contains' => 123,
            'minContains' => 0,
            'unevaluatedItems' => false,
        ]));
    }

    #[Test]
    public function validate_returns_empty_array_for_valid_data(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $schema = ObjectConverter::convert(['type' => 'integer']);

        $this->assertSame([], self::groupedErrors($runner, $schema, 42));
    }

    #[Test]
    public function accepts_at_agrees_with_validate_at_on_the_same_cached_location(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $schema = static fn(): mixed => ObjectConverter::convert(['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]]);

        foreach ([['id' => 1], ['id' => 'x'], []] as $value) {
            $data = ObjectConverter::convert($value === [] ? new stdClass() : $value);
            $this->assertSame(
                $runner->validateAt('loc', $schema, $data) === [],
                $runner->acceptsAt('loc', $schema, $data),
                json_encode($value, JSON_THROW_ON_ERROR),
            );
        }
    }

    #[Test]
    public function validate_returns_formatted_errors_for_invalid_data(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $schema = ObjectConverter::convert(['type' => 'integer']);

        $errors = self::groupedErrors($runner, $schema, 'not-an-int');

        $this->assertNotSame([], $errors);
        $this->assertArrayHasKey('/', $errors);
    }

    #[Test]
    public function validate_returns_nested_pointer_paths(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'count' => ['type' => 'integer'],
            ],
            'required' => ['count'],
        ]);
        $data = ObjectConverter::convert(['count' => 'not-an-int']);

        $errors = self::groupedErrors($runner, $schema, $data);

        $this->assertArrayHasKey('/count', $errors);
    }

    #[Test]
    public function equivalent_fresh_schema_objects_reuse_one_canonical_opis_schema(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $schema = [
            'type' => 'object',
            'required' => ['data'],
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['id', 'name'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
        $data = ObjectConverter::convert(['data' => [['id' => 1, 'name' => 'Ada']]]);

        gc_collect_cycles();
        $memoryBefore = memory_get_usage();
        for ($i = 0; $i < 1_000; $i++) {
            // Reproduce the real request/response-validator path: schema
            // conversion returns a fresh object graph on every assertion.
            $freshSchema = ObjectConverter::convert(
                OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1),
            );
            $this->assertSame([], self::groupedErrors($runner, $freshSchema, $data));
        }
        gc_collect_cycles();

        $retainedBytes = memory_get_usage() - $memoryBefore;
        $this->assertLessThan(
            4 * 1024 * 1024,
            $retainedBytes,
            sprintf(
                'Equivalent schema validations retained %.2f MiB; Opis schema identities are growing per assertion.',
                $retainedBytes / 1024 / 1024,
            ),
        );

        $this->assertCount(1, self::sharedSchemas());
    }

    #[Test]
    public function runners_with_the_same_max_errors_parse_a_schema_once(): void
    {
        $schema = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]];
        $data = ObjectConverter::convert(['id' => 1]);

        // Two runners, as two test cases build them, each handed a fresh
        // object graph of the same schema.
        $first = new SchemaValidatorRunner(20);
        $second = new SchemaValidatorRunner(20);
        $this->assertSame([], self::groupedErrors($first, ObjectConverter::convert($schema), $data));
        $parsedByTheFirst = self::sharedSchemas();
        $this->assertSame([], self::groupedErrors($second, ObjectConverter::convert($schema), $data));

        $this->assertCount(1, $parsedByTheFirst);
        $this->assertSame($parsedByTheFirst, self::sharedSchemas(), 'The second runner must reuse the validator and schema the first one parsed.');
    }

    #[Test]
    #[DataProvider('provideRunners_with_different_max_errors_do_not_share_a_validatorCases')]
    public function runners_with_different_max_errors_do_not_share_a_validator(int $first, int $second): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']]];
        $data = ObjectConverter::convert(['a' => 'not-int', 'b' => 'also-not-int']);

        // Whichever runner parses the schema first, each keeps its own cap.
        foreach ([$first, $second] as $maxErrors) {
            $this->assertCount(
                $maxErrors === 1 ? 1 : 2,
                (new SchemaValidatorRunner($maxErrors))->validateStructured(ObjectConverter::convert($schema), $data),
            );
        }

        $this->assertCount(2, self::sharedSchemas());
    }

    #[Test]
    public function schemas_declaring_the_same_id_are_validated_separately(): void
    {
        // One component, converted for a request and for a response: the same
        // `$id`, different schemas (`readOnly` is dropped from requests).
        $pet = [
            '$id' => 'https://example.test/schemas/pet',
            'type' => 'object',
            'required' => ['id'],
            'properties' => ['id' => ['type' => 'integer', 'readOnly' => true]],
        ];
        $convert = static fn(array $schema, SchemaContext $context): mixed => ObjectConverter::convert(
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1, $context),
        );
        $missingId = (object) [];

        foreach ([[SchemaContext::Request, SchemaContext::Response], [SchemaContext::Response, SchemaContext::Request]] as $order) {
            SchemaValidatorRunner::clearShared();
            foreach ($order as $context) {
                $errors = self::groupedErrors(new SchemaValidatorRunner(20), $convert($pet, $context), $missingId);
                $this->assertSame($context === SchemaContext::Response, $errors !== [], "{$context->name} context");
            }
        }

        // The same component inlined into two different schemas.
        $runner = new SchemaValidatorRunner(20);
        $this->assertSame([], self::groupedErrors(
            $runner,
            $convert(['type' => 'object', 'properties' => ['pet' => $pet]], SchemaContext::Response),
            ObjectConverter::convert(['pet' => ['id' => 1]]),
        ));
        $this->assertSame([], self::groupedErrors(
            $runner,
            $convert(['type' => 'array', 'items' => $pet], SchemaContext::Response),
            ObjectConverter::convert([['id' => 1]]),
        ));
    }

    #[Test]
    public function a_schema_opis_refuses_to_load_is_refused_on_every_call(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $duplicate = ['$id' => 'https://example.test/schemas/duplicate', 'type' => 'string'];

        for ($call = 1; $call <= 2; $call++) {
            try {
                $runner->validateStructured(
                    ObjectConverter::convert(['type' => 'object', 'properties' => ['a' => $duplicate, 'b' => $duplicate]]),
                    ObjectConverter::convert(['a' => 'x']),
                );
                $this->fail("Call {$call} accepted a schema that declares one \$id twice.");
            } catch (DuplicateSchemaIdException) {
                $this->assertSame([], self::sharedSchemas());
            }
        }
    }

    #[Test]
    public function the_least_recently_used_schema_is_dropped_once_the_budget_is_exceeded(): void
    {
        $budget = SchemaValidatorRunner::DEFAULT_MAX_SHARED_BYTES;
        $runner = new SchemaValidatorRunner(20);
        // Three of these fit in the budget, four do not.
        $validate = function (string $name) use ($runner, $budget): void {
            $schema = ObjectConverter::convert(['const' => $name, 'description' => str_repeat('x', intdiv($budget, 4))]);
            $this->assertSame([], self::groupedErrors($runner, $schema, $name));
        };
        $cached = static fn(): array => array_map(
            static fn(array $entry): string => $entry[1]->const,
            array_values(self::sharedSchemas()),
        );

        $validate('a');
        $validate('b');
        $validate('c');
        $validate('a');
        $this->assertSame(['b', 'c', 'a'], $cached());

        $dropped = WeakReference::create(array_values(self::sharedSchemas())[0][0]);
        $validate('d');
        $this->assertSame(['c', 'a', 'd'], $cached(), 'Only the least recently used schema is dropped.');
        gc_collect_cycles();
        $this->assertNull($dropped->get(), 'Dropping an entry must release its opis validator.');

        // A dropped schema is parsed again and validates as before.
        $validate('b');
        $this->assertSame(['a', 'd', 'b'], $cached());
        $this->assertLessThanOrEqual($budget, (new ReflectionProperty(SchemaValidatorRunner::class, 'sharedBytes'))->getValue());
    }

    #[Test]
    public function a_lower_budget_drops_schemas_the_default_keeps(): void
    {
        $runner = new SchemaValidatorRunner(20);
        // About 400 bytes charged each: three fit in the default, two in 1 KiB.
        $validateAll = function () use ($runner): void {
            foreach (['a', 'b', 'c'] as $name) {
                $schema = ObjectConverter::convert(['const' => $name, 'description' => str_repeat('x', 250)]);
                $this->assertSame([], self::groupedErrors($runner, $schema, $name));
            }
        };

        $validateAll();
        $this->assertCount(3, self::sharedSchemas());

        SchemaValidatorRunner::configureSharedBudget(1);
        $validateAll();
        $this->assertSame(['b', 'c'], array_map(static fn(array $entry): string => $entry[1]->const, array_values(self::sharedSchemas())));
        $this->assertLessThanOrEqual(1024, self::sharedBytes());
    }

    #[Test]
    public function changing_the_budget_forgets_every_schema_and_location(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $this->assertSame([], $runner->validateAt('here', static fn(): mixed => ObjectConverter::convert(['type' => 'integer']), 1));

        SchemaValidatorRunner::configureSharedBudget(512);
        $this->assertCount(1, self::sharedSchemas(), 'Applying the budget in force again keeps the cache.');
        $this->assertCount(1, self::locations());

        SchemaValidatorRunner::configureSharedBudget(128);
        $this->assertSame([], self::sharedSchemas());
        $this->assertSame([], self::locations());
        $this->assertSame(0, self::sharedBytes());
    }

    #[Test]
    public function the_budget_is_kept_across_spec_resets_and_null_restores_the_default(): void
    {
        $budget = new ReflectionProperty(SchemaValidatorRunner::class, 'maxSharedBytes');

        SchemaValidatorRunner::configureSharedBudget(PHP_INT_MAX);
        $this->assertSame((PHP_INT_MAX >> 10) << 10, $budget->getValue());

        SchemaValidatorRunner::configureSharedBudget(64);
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::clearCache();
        $this->assertSame(64 * 1024, $budget->getValue());

        SchemaValidatorRunner::configureSharedBudget(null);
        $this->assertSame(SchemaValidatorRunner::DEFAULT_MAX_SHARED_BYTES, $budget->getValue());
    }

    #[Test]
    public function a_zero_budget_keeps_the_latest_schema_and_reports_as_the_default_does(): void
    {
        $schemas = [
            ObjectConverter::convert(['type' => 'object', 'required' => ['a', 'b'], 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']]]),
            ObjectConverter::convert(['type' => 'array', 'items' => ['type' => 'string'], 'description' => str_repeat('x', 2048)]),
        ];
        $data = [ObjectConverter::convert(['a' => 'x', 'b' => 'y']), ['x', 1, 2]];
        $calls = static function () use ($schemas, $data): array {
            $seen = [];
            foreach ([1, 20, 1, 20] as $maxErrors) {
                $runner = new SchemaValidatorRunner($maxErrors);
                foreach ([0, 1, 0] as $i) {
                    $seen[] = [array_map(get_object_vars(...), $runner->validateStructured($schemas[$i], $data[$i])), count(self::sharedSchemas())];
                }
            }

            return $seen;
        };

        $default = $calls();
        SchemaValidatorRunner::configureSharedBudget(0);
        $zero = $calls();

        $this->assertSame(array_column($default, 0), array_column($zero, 0));
        $this->assertSame([1], array_values(array_unique(array_column($zero, 1))));
        $this->assertNotSame($default[0][0], $default[3][0], 'max_errors 1 and 20 must report differently, or the test proves nothing.');
    }

    #[Test]
    public function a_schema_larger_than_the_budget_is_kept_until_another_one_is_used(): void
    {
        $budget = SchemaValidatorRunner::DEFAULT_MAX_SHARED_BYTES;
        $runner = new SchemaValidatorRunner(20);
        $oversized = ObjectConverter::convert(['type' => 'string', 'description' => str_repeat('x', $budget)]);

        $this->assertSame([], self::groupedErrors($runner, $oversized, 'ok'));
        $this->assertCount(1, self::sharedSchemas());

        $this->assertSame([], self::groupedErrors($runner, ObjectConverter::convert(['type' => 'integer']), 1));
        $this->assertSame(['integer'], array_map(static fn(array $entry): string => $entry[1]->type, array_values(self::sharedSchemas())));
    }

    /**
     * @param callable(): void $drop
     */
    #[Test]
    #[DataProvider('provideDropping_the_cached_specs_empties_the_shared_schemasCases')]
    public function dropping_the_cached_specs_empties_the_shared_schemas(callable $drop): void
    {
        $this->assertSame([], (new SchemaValidatorRunner(20))->validateAt('here', static fn(): mixed => ObjectConverter::convert(['type' => 'integer']), 1));
        $this->assertCount(1, self::sharedSchemas());
        $this->assertCount(1, self::locations());

        $drop();

        $this->assertSame([], self::sharedSchemas());
        $this->assertSame([], self::locations());
        $this->assertSame(0, (new ReflectionProperty(SchemaValidatorRunner::class, 'sharedBytes'))->getValue());
    }

    #[Test]
    #[DataProvider('provideA_run_that_max_errors_cut_marks_its_last_violationCases')]
    public function a_run_that_max_errors_cut_marks_its_last_violation(int $maxErrors, int $collected, bool $truncated): void
    {
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'a' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'b' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
            'required' => ['x'],
            'minProperties' => 9,
        ]);
        $data = ObjectConverter::convert(['a' => array_fill(0, 15, 's'), 'b' => array_fill(0, 15, 's')]);

        $violations = (new SchemaValidatorRunner($maxErrors))->validateStructured($schema, $data);

        $this->assertCount($collected, $violations);
        $this->assertSame($truncated, array_pop($violations)?->truncated);
        $this->assertSame([], array_filter(array_map(static fn(SchemaViolation $violation): bool => $violation->truncated, $violations)));
    }

    #[Test]
    public function stopping_at_the_first_failing_keyword_may_hide_more(): void
    {
        $violations = (new SchemaValidatorRunner(1))->validateStructured(
            ObjectConverter::convert(['type' => 'integer', 'minimum' => 5, 'multipleOf' => 2]),
            3,
        );

        $this->assertCount(1, $violations);
        $this->assertTrue($violations[0]->truncated);
    }

    #[Test]
    public function keywords_failing_together_below_the_cap_are_not_a_cut(): void
    {
        // Two keywords fail at the root; opis groups them without a cap.
        $violations = (new SchemaValidatorRunner(2))->validateStructured(
            ObjectConverter::convert(['type' => 'integer', 'minimum' => 5, 'multipleOf' => 2]),
            3,
        );

        $this->assertCount(2, $violations);
        $this->assertFalse($violations[1]->truncated);
    }

    #[Test]
    public function a_required_list_that_reached_max_errors_may_hide_more(): void
    {
        $schema = ObjectConverter::convert(['type' => 'object', 'required' => ['a', 'b', 'c']]);
        $data = ObjectConverter::convert(['z' => 1]);

        $this->assertTrue((new SchemaValidatorRunner(2))->validateStructured($schema, $data)[0]->truncated);
        $this->assertFalse((new SchemaValidatorRunner(4))->validateStructured($schema, $data)[0]->truncated);
    }

    #[Test]
    public function a_redacted_named_value_stays_truncated(): void
    {
        $errors = (new SchemaValidatorRunner(1))->validateNamed(
            'token',
            'header.token',
            ['type' => 'array', 'items' => ['type' => 'integer']],
            ['a', 'b'],
            OpenApiVersion::V3_0,
            SchemaContext::Request,
        );

        $this->assertCount(1, $errors);
        $this->assertSame('<redacted>', $errors[0]->violation?->actual);
        $this->assertTrue($errors[0]->violation->truncated);
    }

    #[Test]
    public function violated_named_reports_the_keywords_and_pointers_validate_named_does(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['id', 'tags'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string', 'maxLength' => 2, 'enum' => ['ab']],
                'tags' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 1],
            ],
            'additionalProperties' => false,
        ];
        $value = ['name' => 'abcd', 'tags' => ['x', 2], 'extra' => true];
        $runner = new SchemaValidatorRunner(20);

        $named = array_map(
            static fn(NamedError $error): array => [$error->keyword, $error->instancePath],
            $runner->validateNamed('f', 'query.f', $schema, $value, OpenApiVersion::V3_1, SchemaContext::Request, scope: 'op'),
        );

        $this->assertGreaterThan(4, count($named));
        $this->assertSame($named, $runner->violatedNamed('query.f', $schema, $value, OpenApiVersion::V3_1, SchemaContext::Request, scope: 'op'));
        $this->assertSame([], $runner->violatedNamed('query.f', $schema, ['id' => 1, 'tags' => [1]], OpenApiVersion::V3_1, SchemaContext::Request, scope: 'op'));
    }

    #[Test]
    public function a_remembered_location_does_not_build_its_schema_again(): void
    {
        $built = 0;
        $schema = static function () use (&$built): mixed {
            $built++;

            return ObjectConverter::convert(['type' => 'integer']);
        };

        // Two runners, as two test cases build them.
        $this->assertSame([], (new SchemaValidatorRunner(20))->validateAt('here', $schema, 1));
        $this->assertCount(1, (new SchemaValidatorRunner(20))->validateAt('here', $schema, 'not an integer'));
        $this->assertSame(1, $built);
        $this->assertCount(1, self::sharedSchemas());

        // Another place holding the same schema builds it once, and shares
        // the parsed entry rather than adding one.
        $this->assertSame([], (new SchemaValidatorRunner(20))->validateAt('elsewhere', $schema, 2));
        $this->assertSame([], (new SchemaValidatorRunner(20))->validateAt('elsewhere', $schema, 3));
        $this->assertSame(2, $built);
        $this->assertCount(1, self::sharedSchemas());

        // A runner with another cap keeps its own validator, so it cannot
        // take the entry the location points to.
        $this->assertSame([], (new SchemaValidatorRunner(1))->validateAt('here', $schema, 4));
        $this->assertSame(3, $built);
        $this->assertCount(2, self::sharedSchemas());
    }

    #[Test]
    public function a_location_whose_schema_was_dropped_builds_it_again(): void
    {
        $budget = SchemaValidatorRunner::DEFAULT_MAX_SHARED_BYTES;
        $runner = new SchemaValidatorRunner(20);
        $built = [];
        // Three of these fit in the budget, four do not.
        $validate = static function (string $name, mixed $data) use ($runner, $budget, &$built): array {
            return $runner->validateAt($name, static function () use ($name, $budget, &$built): mixed {
                $built[] = $name;

                return ObjectConverter::convert(['const' => $name, 'description' => str_repeat('x', intdiv($budget, 4))]);
            }, $data);
        };

        foreach (['a', 'b', 'c', 'd', 'a', 'a'] as $name) {
            $this->assertSame([], $validate($name, $name));
        }

        $this->assertSame(['a', 'b', 'c', 'd', 'a'], $built, 'Only the dropped schema is built a second time.');
        $this->assertCount(1, $validate('a', 'b'));
    }

    #[Test]
    public function a_schema_opis_refuses_to_load_is_not_remembered_by_location(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $duplicate = ['$id' => 'https://example.test/schemas/duplicate', 'type' => 'string'];
        $built = 0;

        for ($call = 1; $call <= 2; $call++) {
            try {
                $runner->validateAt('here', static function () use ($duplicate, &$built): mixed {
                    $built++;

                    return ObjectConverter::convert(['type' => 'object', 'properties' => ['a' => $duplicate, 'b' => $duplicate]]);
                }, ObjectConverter::convert(['a' => 'x']));
                $this->fail("Call {$call} accepted a schema that declares one \$id twice.");
            } catch (DuplicateSchemaIdException) {
                $this->assertSame($call, $built);
            }
        }
    }

    #[Test]
    public function the_oldest_location_is_forgotten_once_too_many_are_remembered(): void
    {
        $limit = (new ReflectionClassConstant(SchemaValidatorRunner::class, 'MAX_LOCATIONS'))->getValue();
        $this->assertIsInt($limit);
        $runner = new SchemaValidatorRunner(20);
        $built = [];
        $validate = static function (int $place) use ($runner, &$built): void {
            $runner->validateAt("place {$place}", static function () use ($place, &$built): mixed {
                $built[] = $place;

                return ObjectConverter::convert(['type' => 'integer']);
            }, 1);
        };

        for ($place = 0; $place <= $limit; $place++) {
            $validate($place);
        }
        $this->assertCount($limit, self::locations());

        $built = [];
        $validate($limit);
        $validate(1);
        $validate(0);
        $this->assertSame([0], $built, 'Only the oldest location is forgotten.');
        $this->assertCount($limit, self::locations());
    }

    #[Test]
    public function constructor_rejects_negative_max_errors(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maxErrors must be 0 (unlimited) or a positive integer, got -1.');

        new SchemaValidatorRunner(-1);
    }

    #[Test]
    public function constructor_accepts_zero_as_unlimited(): void
    {
        $runner = new SchemaValidatorRunner(0);

        $this->assertSame([], self::groupedErrors($runner, ObjectConverter::convert(['type' => 'string']), 'ok'));
    }

    #[Test]
    public function max_errors_one_stops_at_first_error(): void
    {
        // Pin the `stop_at_first_error: true` branch that the constructor
        // enables when maxErrors === 1. With two independent violations, the
        // capped runner must return exactly one error; the uncapped runner
        // must surface both.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'a' => ['type' => 'integer'],
                'b' => ['type' => 'integer'],
            ],
            'required' => ['a', 'b'],
        ]);
        $data = ObjectConverter::convert(['a' => 'not-int', 'b' => 'also-not-int']);

        $cappedErrors = self::groupedErrors(new SchemaValidatorRunner(1), $schema, $data);
        $uncappedErrors = self::groupedErrors(new SchemaValidatorRunner(20), $schema, $data);

        $this->assertCount(1, $cappedErrors);
        $this->assertGreaterThan(1, count($uncappedErrors));
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $data
     */
    #[DataProvider('provideA_failed_property_is_not_reported_again_by_additional_propertiesCases')]
    #[Test]
    public function a_failed_property_is_not_reported_again_by_additional_properties(array $schema, array $data, string $instancePath, string $schemaPointer): void
    {
        $violations = (new SchemaValidatorRunner(0))->validateStructured(ObjectConverter::convert($schema), ObjectConverter::convert($data));

        $this->assertCount(1, $violations);
        $this->assertSame($instancePath, $violations[0]->instancePath);
        $this->assertSame($schemaPointer, $violations[0]->schemaPointer);
    }

    #[Test]
    public function additional_properties_cascade_is_dropped_when_all_listed_props_have_sub_errors(): void
    {
        // Issue #159 minimal repro. Both properties are declared, body
        // is well-shaped except for the `code` enum violation. The
        // additionalProperties cascade should NOT surface — only the
        // real `[/code]` error remains.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['message', 'code'],
            'properties' => [
                'message' => ['type' => 'string'],
                'code' => ['type' => 'string', 'enum' => ['allowedCode']],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['message' => 'oops', 'code' => 'notInEnum']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/code', $errors, 'real enum sub-error must remain');
        $this->assertArrayNotHasKey(
            '/',
            $errors,
            sprintf(
                'cascade additionalProperties error must be suppressed; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_keeps_real_extras_when_no_cascade(): void
    {
        // Genuine additional property: `extra` is not declared in the
        // schema, so the additionalProperties: false error is the actual
        // contract violation and must surface unchanged.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['id' => 1, 'extra' => 'nope']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/', $errors);
        $this->assertCount(1, $errors['/']);
        $this->assertStringContainsString('extra', $errors['/'][0]);
    }

    #[Test]
    public function additional_properties_partial_dedup_strips_only_cascade_names(): void
    {
        // Mixed case: `code` fails its enum (cascade artifact) AND
        // `extra` is genuinely undeclared. The kept message should
        // mention `extra` only — `code` is a cascade and must be
        // stripped, but the surrounding additionalProperties signal is
        // still load-bearing for `extra`.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['code'],
            'properties' => [
                'code' => ['type' => 'string', 'enum' => ['allowedCode']],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['code' => 'notInEnum', 'extra' => 'nope']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/code', $errors);
        $this->assertArrayHasKey('/', $errors);
        $this->assertCount(1, $errors['/']);
        $this->assertStringContainsString('extra', $errors['/'][0]);
        $this->assertStringNotContainsString(
            'code',
            $errors['/'][0],
            'cascading "code" name must be stripped from the additionalProperties message',
        );
    }

    #[Test]
    public function additional_properties_dedup_handles_nested_object_path(): void
    {
        // The cascade happens at a deeper path than `/`. The dedup
        // logic must use the path prefix correctly — `/wrapper/code`
        // sub-error neutralises the `wrapper.code` mention in the
        // `[/wrapper] additionalProperties` cascade message.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'wrapper' => [
                    'type' => 'object',
                    'required' => ['code'],
                    'properties' => [
                        'code' => ['type' => 'string', 'enum' => ['allowedCode']],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ]);
        $data = ObjectConverter::convert(['wrapper' => ['code' => 'notInEnum']]);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/wrapper/code', $errors);
        $this->assertArrayNotHasKey(
            '/wrapper',
            $errors,
            sprintf(
                'cascade at /wrapper must be suppressed; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_dedup_handles_single_listed_property(): void
    {
        // Single-property cascade: opis emits the message without a
        // comma. The parser must handle that form, otherwise a one-off
        // cascade leaks through.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['code'],
            'properties' => [
                'code' => ['type' => 'string', 'enum' => ['allowedCode']],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['code' => 'notInEnum']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/code', $errors);
        $this->assertArrayNotHasKey('/', $errors);
    }

    #[Test]
    public function additional_properties_partial_dedup_preserves_exact_message_format(): void
    {
        // Tighter than `partial_dedup_strips_only_cascade_names`: we pin the
        // *exact* rewritten message so a future refactor that decorates the
        // line (e.g. "extra (cascade-stripped)") fails this test instead of
        // silently changing the user-visible contract.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['code'],
            'properties' => [
                'code' => ['type' => 'string', 'enum' => ['allowedCode']],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['code' => 'notInEnum', 'extra' => 'nope']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertSame(
            ['Additional object properties are not allowed: extra'],
            $errors['/'] ?? null,
        );
    }

    #[Test]
    public function additional_properties_dedup_preserves_all_real_sub_errors(): void
    {
        // Issue #159's load-bearing invariant: the dedup must NEVER suppress
        // a real validation error. With two simultaneously-failing declared
        // properties, both `[/message]` and `[/code]` must survive while the
        // cascading `[/]` is dropped. A future refactor that conflated path-
        // walking with error-key matching could pass the single-sub-error
        // tests above while losing one of two co-failing sub-errors.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['message', 'code'],
            'properties' => [
                'message' => ['type' => 'string'],
                'code' => ['type' => 'string', 'enum' => ['allowedCode']],
            ],
            'additionalProperties' => false,
        ]);
        // Both `message` (wrong type, integer) and `code` (wrong enum) fail.
        $data = ObjectConverter::convert(['message' => 42, 'code' => 'notInEnum']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/message', $errors, 'first real sub-error must survive');
        $this->assertArrayHasKey('/code', $errors, 'second real sub-error must survive');
        $this->assertArrayNotHasKey('/', $errors, 'cascade must be dropped');
    }

    #[Test]
    public function additional_properties_dedup_is_no_op_when_root_schema_is_boolean(): void
    {
        // opis accepts `true`/`false` as top-level schemas. The dedup path
        // requires a stdClass root to introspect; the early-return must NOT
        // suppress real errors that come back when the boolean schema rejects
        // every value.
        $errors = self::groupedErrors(new SchemaValidatorRunner(0), false, ObjectConverter::convert(['x' => 1]));

        $this->assertNotSame([], $errors, 'real validation error must surface against `false` schema');
    }

    #[Test]
    public function additional_properties_dedup_reads_the_schema_that_raised_the_error(): void
    {
        // Under `allOf` several schemas constrain the same instance location,
        // each with `properties` of its own. `b` is declared by the enclosing
        // schema and genuinely additional to the branch that complained, so
        // locating the schema by walking the instance path from the root would
        // read the wrong `properties` and cancel a real violation.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => ['b' => ['type' => 'string']],
            'allOf' => [
                [
                    'properties' => ['a' => ['type' => 'string']],
                    'additionalProperties' => false,
                ],
            ],
        ]);
        $data = ObjectConverter::convert(['b' => 'y']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertNotSame(
            [],
            $errors,
            sprintf('the branch forbids `b`; got: %s', $this->formatErrors($errors)),
        );
    }

    #[Test]
    public function additional_properties_dedup_keeps_message_under_oneof_composition(): void
    {
        // oneOf routes the data through alternate sub-schemas — the cascade's
        // path doesn't resolve through plain `properties.<name>` walking. The
        // safe-degradation contract is "leave the message untouched"; if a
        // future refactor accidentally suppresses oneOf-branch
        // additionalProperties errors, this test catches it.
        $schema = ObjectConverter::convert([
            'oneOf' => [
                [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => ['a']],
                    ],
                    'additionalProperties' => false,
                ],
                [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => ['b']],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ]);
        // Real undeclared property — both branches must reject.
        $data = ObjectConverter::convert(['kind' => 'a', 'extra' => 'nope']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $foundExtraReport = false;
        foreach ($errors as $messages) {
            foreach ($messages as $message) {
                if (str_contains($message, 'extra')) {
                    $foundExtraReport = true;

                    break 2;
                }
            }
        }

        $this->assertTrue(
            $foundExtraReport,
            sprintf(
                'oneOf branch must surface its real additional-property error; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_dedup_handles_property_name_with_comma(): void
    {
        // Critical regression: the previous string-based implementation used
        // `explode(',', ...)` to parse the rendered message. A real undeclared
        // property literally named `"a,b"` would split into `["a", "b"]`, both
        // would compare-as-declared if the schema declared `a` and `b`, and
        // the cascade would silently swallow the real "a,b" violation.
        //
        // The current implementation reads the raw `args()['properties']`
        // array directly, so `"a,b"` arrives as a single token and is
        // correctly recognised as undeclared.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'a' => ['type' => 'string'],
                'b' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['a' => 'ok', 'b' => 'ok', 'a,b' => 'real-extra']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/', $errors);
        $this->assertCount(1, $errors['/']);
        $this->assertStringContainsString(
            'a,b',
            $errors['/'][0],
            'comma-bearing property name must reach the user as the real additional',
        );
    }

    #[Test]
    public function additional_properties_dedup_handles_empty_property_name(): void
    {
        // Critical regression: opis renders `Additional object properties are
        // not allowed: ` (trailing space) when the only undeclared property
        // is the empty-string key. The previous implementation stripped this
        // via `array_filter` on empty strings and dropped the message
        // entirely — a silent loss. The structural implementation reads the
        // empty string directly from `args()['properties']` and treats it as
        // a real (non-declared) value.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'a' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['a' => 'ok', '' => 'real-extra']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey(
            '/',
            $errors,
            'empty-string undeclared property must surface as a real additional violation',
        );
    }

    #[Test]
    public function additional_properties_dedup_handles_property_name_with_leading_whitespace(): void
    {
        // Critical regression: the previous implementation called `trim()` on
        // each parsed token. A real undeclared property named `' code'` (with
        // a leading space) would compare equal to a declared `'code'` after
        // trimming, silently swallowing the real violation. The structural
        // implementation compares strings exactly.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'code' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['code' => 'ok', ' code' => 'real-extra']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/', $errors);
        $this->assertCount(1, $errors['/']);
        // We don't assert on the rendered list format here because opis joins
        // the names with `', '` and a leading-space name would render as
        // `' code'` inside the comma list — visually ambiguous but
        // semantically correct. The presence of any error at `/` is the load-
        // bearing assertion.
    }

    // ============================================================
    // Array-boundary cascade dedup
    //
    // The walker steps through `items` for int segments — both single-
    // schema form (`items: <stdClass>`, the OAS 3.0/3.1 common case)
    // and Draft 07 tuple form (`items: [<stdClass>, ...]`, also the
    // shape OpenApiSchemaConverter lowers OAS 3.1 prefixItems to). A
    // cascade at `[/data/0]` whose listed names are all declared in
    // the items schema must be dropped just like the property-only
    // case.
    // ============================================================

    #[Test]
    public function additional_properties_cascade_is_dropped_through_array_items(): void
    {
        // Cascade at `/data/0` lists `name, plan` — both declared in items'
        // properties — so the whole message is a cascade artifact and must
        // be dropped. Only the real `format` failure survives.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['data'],
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['plan'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'plan' => ['type' => 'string', 'format' => 'date-time'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ]);
        $data = ObjectConverter::convert([
            'data' => [['name' => 'a', 'plan' => 'NOT-RFC']],
        ]);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/data/0/plan', $errors, 'real format sub-error must remain');
        $this->assertArrayNotHasKey(
            '/data/0',
            $errors,
            sprintf(
                'array-boundary cascade must be suppressed; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_cascade_is_dropped_through_nested_array_object_chain(): void
    {
        // Tower-of-cascades load-bearing assertion: schema goes
        // properties → items → properties → deep-property. A single
        // deep `format` failure must NOT produce a cascade line at
        // every intermediate object. All three cascade paths (root,
        // /data/0, /data/0/plan) must collapse to a single real error
        // at /data/0/plan/ts. A partial fix that descended through one
        // array boundary but not recursively would pass the simpler
        // tests above and still fail here.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['data'],
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['plan'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'plan' => [
                                'type' => 'object',
                                'required' => ['ts'],
                                'properties' => [
                                    'ts' => ['type' => 'string', 'format' => 'date-time'],
                                    'level' => ['type' => 'string'],
                                ],
                                'additionalProperties' => false,
                            ],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert([
            'data' => [['name' => 'a', 'plan' => ['ts' => 'NOT-RFC', 'level' => 'pro']]],
        ]);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/data/0/plan/ts', $errors, 'real format sub-error must remain');
        $this->assertArrayNotHasKey('/data/0/plan', $errors, 'inner-object cascade must drop');
        $this->assertArrayNotHasKey('/data/0', $errors, 'array-element cascade must drop');
        $this->assertArrayNotHasKey('/', $errors, 'root cascade must drop');
    }

    #[Test]
    public function additional_properties_cascade_is_dropped_through_tuple_form_items(): void
    {
        // Draft 07 tuple-form items (also: the lowered shape of OAS 3.1
        // prefixItems via OpenApiSchemaConverter). Each numeric segment
        // must descend into items[<n>], not into a single shared schema.
        // The `code` cascade at `/1` must be dropped because every
        // listed name is declared in the per-index sub-schema.
        $schema = ObjectConverter::convert([
            'type' => 'array',
            'items' => [
                ['type' => 'string'],
                [
                    'type' => 'object',
                    'required' => ['code'],
                    'properties' => [
                        'code' => ['type' => 'string', 'enum' => ['allowedCode']],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ]);
        $data = ObjectConverter::convert(['ok', ['code' => 'notInEnum']]);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/1/code', $errors, 'real enum sub-error must remain');
        $this->assertArrayNotHasKey(
            '/1',
            $errors,
            sprintf(
                'tuple-form cascade must be suppressed; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_dedup_degrades_safely_when_items_is_boolean_schema(): void
    {
        // `items: false` causes opis to short-circuit per-element — no
        // cascade ever fires at `/data/<n>`, so this test does not exercise
        // the walker's int-segment branch directly. What it pins is the
        // sibling-path safety contract: a real undeclared property at the
        // root (`extra`) MUST reach the user with the expected
        // additionalProperties message intact, even when the same body has
        // an array under a schema shape the walker cannot meaningfully
        // introspect. A future refactor that broadened the dedup to
        // suppress messages at `/` whenever any int-segmented sub-error
        // appeared in the tree would silently break this — and no other
        // test in the file would catch it.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => false,
                ],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['data' => [1], 'extra' => 'real']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey(
            '/',
            $errors,
            sprintf(
                'real additionalProperties violation at root must surface; got: %s',
                $this->formatErrors($errors),
            ),
        );
        $this->assertSame(
            ['Additional object properties are not allowed: extra'],
            $errors['/'],
            'kept message must name `extra` and only `extra`',
        );
    }

    #[Test]
    public function additional_properties_keeps_real_extras_inside_array_items(): void
    {
        // Bidirectional regression: when an item object actually carries
        // an undeclared property, the additionalProperties error at
        // `/data/0` must SURVIVE intact — only declared-name cascade
        // artifacts are filtered, real extras are preserved as-is.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ]);
        $data = ObjectConverter::convert([
            'data' => [['name' => 'a', 'rogue' => 'real-extra']],
        ]);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/data/0', $errors);
        $this->assertCount(1, $errors['/data/0']);
        $this->assertStringContainsString('rogue', $errors['/data/0'][0]);
        $this->assertStringNotContainsString(
            'name',
            $errors['/data/0'][0],
            'declared name must not appear in the kept additional-properties message',
        );
    }

    #[Test]
    public function additional_properties_dedup_preserves_message_for_out_of_range_tuple_index(): void
    {
        // Tuple-form `items: [s0, s1]` length is 2; data length is 3. opis
        // applies `additionalProperties: false` against the parent array's
        // *index 2* sub-validation context — the walker's `array_key_exists`
        // guard returns null at the bail (no s2 in the tuple), so any
        // cascade message at `/2` must be preserved. A future refactor that
        // fell through to a default schema or to `additionalItems` could
        // start filtering out names that ARE genuinely additional, which is
        // the false-negative direction this test guards against. We assert
        // by induction: a real undeclared property `rogue` at index 2 must
        // surface with `rogue` in the message regardless of the walker's
        // resolution choice for the out-of-range index.
        $schema = ObjectConverter::convert([
            'type' => 'array',
            'items' => [
                ['type' => 'string'],
                ['type' => 'string'],
            ],
            // Without additionalItems specified, opis treats Draft 07
            // tuple-overflow as allowed; constrain index 2 explicitly via a
            // schema attached to additionalItems so a cascade fires.
            'additionalItems' => [
                'type' => 'object',
                'properties' => [
                    'declared' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
        ]);
        $data = ObjectConverter::convert(['ok', 'ok', ['declared' => 'x', 'rogue' => 'real-extra']]);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $foundRogue = false;
        foreach ($errors as $messages) {
            foreach ($messages as $message) {
                if (str_contains($message, 'rogue')) {
                    $foundRogue = true;

                    break 2;
                }
            }
        }

        $this->assertTrue(
            $foundRogue,
            sprintf(
                'real additional `rogue` at out-of-range tuple index must reach the user; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_dedup_preserves_cascade_under_oneof_above_array(): void
    {
        // Composition keyword above an array boundary: `oneOf: [{ type:
        // object, properties: { data: { items: ... } } }, ...]`. The
        // walker's top-of-tree descent doesn't recognise `oneOf`, so each
        // path with `oneOf` between root and `items` resolves to null —
        // the cascade message is preserved. A real undeclared property at
        // a parallel path (`extra`) must still surface as a regular
        // additionalProperties violation without being entangled with the
        // oneOf branch's items walk.
        $schema = ObjectConverter::convert([
            'oneOf' => [
                [
                    'type' => 'object',
                    'properties' => [
                        'data' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                ],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                [
                    'type' => 'object',
                    'properties' => [
                        'data' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ]);
        $data = ObjectConverter::convert(['data' => [['name' => 'a', 'rogue' => 'real']], 'extra' => 'real']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $foundExtra = false;
        $foundRogue = false;
        foreach ($errors as $messages) {
            foreach ($messages as $message) {
                if (str_contains($message, 'extra')) {
                    $foundExtra = true;
                }
                if (str_contains($message, 'rogue')) {
                    $foundRogue = true;
                }
            }
        }

        $this->assertTrue(
            $foundExtra,
            sprintf(
                'real additional `extra` at root must reach the user under oneOf; got: %s',
                $this->formatErrors($errors),
            ),
        );
        $this->assertTrue(
            $foundRogue,
            sprintf(
                'real additional `rogue` inside an items branch under oneOf must reach the user; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_dedup_dispatches_correctly_with_mixed_properties_and_items(): void
    {
        // Pathological-but-legal: an object schema declaring both
        // `properties` and `items`. opis evaluates both keywords against
        // their applicable data shape (object → properties; array → items),
        // and the walker dispatches purely on segment type. This pin
        // protects the dispatch invariant against a future refactor that
        // collapsed the int/string branches into a single keyword lookup.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'list' => [
                    'type' => 'object',
                    // Both keywords present at the same level.
                    'properties' => [
                        'declared' => ['type' => 'string', 'enum' => ['allowed']],
                    ],
                    'items' => ['type' => 'integer'],
                    'additionalProperties' => false,
                ],
            ],
        ]);
        $data = ObjectConverter::convert(['list' => ['declared' => 'notAllowed']]);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        // Real enum failure must remain at the property's path.
        $this->assertArrayHasKey(
            '/list/declared',
            $errors,
            sprintf(
                'enum sub-error must surface despite mixed properties+items at parent; got: %s',
                $this->formatErrors($errors),
            ),
        );
        // Cascade at /list (lists `declared` → declared) must be dropped.
        $this->assertArrayNotHasKey(
            '/list',
            $errors,
            sprintf(
                'cascade with declared name must drop even when sibling `items` is present; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_dedup_handles_digit_only_property_name(): void
    {
        // PHP coerces all-digits string keys to int when materialised on a
        // stdClass. opis's `foreach ($properties as $name => $prop)` then
        // pushes int(42) onto fullPath() for a property declared as "42".
        // The walker's `is_int($segment)` branch takes over, finds no
        // `items` keyword, and bails to null. Result: the cascade is
        // preserved (no false-negative), but no dedup is applied for
        // digit-only property names. This test pins the no-op contract:
        // a real undeclared property `extra` must still reach the user even
        // when the schema declares a digit-only property whose sub-error
        // would otherwise be a cascade trigger.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                '42' => ['type' => 'string', 'enum' => ['allowed']],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['42' => 'notAllowed', 'extra' => 'real']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        // Real enum violation surfaces (even at the int-segment path).
        $foundEnum = false;
        $foundExtra = false;
        foreach ($errors as $messages) {
            foreach ($messages as $message) {
                if (str_contains($message, 'enum')) {
                    $foundEnum = true;
                }
                if (str_contains($message, 'extra')) {
                    $foundExtra = true;
                }
            }
        }

        $this->assertTrue(
            $foundEnum,
            sprintf(
                'enum violation on digit-only property must surface; got: %s',
                $this->formatErrors($errors),
            ),
        );
        $this->assertTrue(
            $foundExtra,
            sprintf(
                'real additional `extra` must surface even when schema has digit-only declared property; got: %s',
                $this->formatErrors($errors),
            ),
        );
    }

    #[Test]
    public function additional_properties_dedup_with_empty_array_data(): void
    {
        // Empty array under a cascade-capable schema: `data: []` produces
        // no per-element sub-errors, so opis emits no cascade for the
        // items schema. A separate root-level real `extra` must surface
        // unaffected, and there must be no spurious `/data/<n>` entry.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['data' => [], 'extra' => 'real']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        $this->assertArrayHasKey('/', $errors, 'real root cascade must survive');
        $this->assertSame(
            ['Additional object properties are not allowed: extra'],
            $errors['/'],
        );
        // No bogus per-element cascade.
        foreach ($errors as $path => $_) {
            $this->assertStringStartsNotWith(
                '/data/',
                $path,
                sprintf('no /data/<n> entry expected for empty array data; saw [%s]', $path),
            );
        }
    }

    #[Test]
    public function additional_properties_dedup_handles_mixed_boolean_object_tuple(): void
    {
        // Tuple-form `items: [true, <stdClass>]`. The boolean entry at
        // index 0 must NOT be descended into (`instanceof stdClass` filters
        // it), so a cascade at `/0` falls back to the safe path and the
        // real format/enum failure of index 1's sub-schema survives
        // independently. We pin the boolean-slot bail by putting an
        // undeclared property at index 0: it must reach the user.
        $schema = ObjectConverter::convert([
            'type' => 'array',
            'items' => [
                true,
                [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ]);
        // Index 0 is permitted by `true`; index 1 has a declared cascade
        // path that should still dedup correctly.
        $data = ObjectConverter::convert([['anything' => 'goes'], ['name' => 'a', 'rogue' => 'real']]);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        // Index 1 cascade must keep the real `rogue` (declared `name` filtered).
        $this->assertArrayHasKey('/1', $errors, 'real additional at index 1 must surface');
        $this->assertCount(1, $errors['/1']);
        $this->assertStringContainsString('rogue', $errors['/1'][0]);
        $this->assertStringNotContainsString(
            'name',
            $errors['/1'][0],
            'declared `name` must be filtered from the tuple-form cascade message',
        );
    }

    #[Test]
    public function additional_properties_dedup_handles_property_name_with_slash(): void
    {
        // Property names containing `/` produce JSON-Pointer-encoded path
        // segments (`a/b` → pointer `/a~1b`) when they appear as data keys.
        // The structural walker uses raw segments from `DataInfo::fullPath()`
        // so the slash-bearing name matches the schema's declaration without
        // any decoding work on our side. The previous implementation walked
        // the pointer string with `explode('/')` and silently failed to
        // resolve such schemas; the message was kept (safe direction), but
        // no actual dedup happened.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'a/b' => ['type' => 'string', 'enum' => ['allowed']],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['a/b' => 'notAllowed']);

        $errors = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);

        // The enum sub-error fires at the JSON-Pointer-encoded path.
        $this->assertArrayHasKey('/a~1b', $errors, 'enum sub-error must survive at the encoded path');
        $this->assertArrayNotHasKey(
            '/',
            $errors,
            'cascade for the slash-bearing declared name must be dropped',
        );
    }

    #[Test]
    public function prefix_items_with_items_true_matches_prefix_items_without_sibling_under_opis_draft07(): void
    {
        // handlePrefixItems omits `additionalItems` when the sibling is
        // `items: true`, relying on opis Draft 07 treating absent and
        // explicit-true identically. That assumption is opis-runtime-
        // dependent (parallel to the KNOWN_OPIS_FORMATS pin); this test
        // anchors it so a future opis upgrade that distinguishes the two
        // surfaces as a failure here rather than as a silent contract
        // shift in `handlePrefixItems`.
        $tuple = [['type' => 'string'], ['type' => 'integer']];
        $body = ObjectConverter::convert(['hello', 42, 'overflow-1', 'overflow-2']);
        $runner = new SchemaValidatorRunner(0);

        $absentSchema = ObjectConverter::convert(['type' => 'array', 'items' => $tuple]);
        $explicitTrueSchema = ObjectConverter::convert([
            'type' => 'array',
            'items' => $tuple,
            'additionalItems' => true,
        ]);

        $this->assertSame(
            self::groupedErrors($runner, $absentSchema, $body),
            self::groupedErrors($runner, $explicitTrueSchema, $body),
            'absent additionalItems must validate the same as additionalItems: true under opis Draft 07',
        );
    }

    #[Test]
    public function prefix_items_with_sibling_items_rejects_violating_overflow_after_converter_lowering(): void
    {
        // Issue #212 end-to-end regression: prior to the fix,
        // `handlePrefixItems` clobbered the sibling `items` constraint, so a
        // body whose overflow element violated `items: {type: boolean}`
        // would validate green — a silent contract bypass. Run the full
        // converter → validator path and assert the overflow violation
        // surfaces. Without the fix this assertion fails (errors === []).
        $converted = OpenApiSchemaConverter::convert(
            [
                'type' => 'array',
                'prefixItems' => [
                    ['type' => 'string'],
                    ['type' => 'integer'],
                ],
                'items' => ['type' => 'boolean'],
            ],
            OpenApiVersion::V3_1,
        );

        $errors = self::groupedErrors(
            new SchemaValidatorRunner(0),
            ObjectConverter::convert($converted),
            ObjectConverter::convert(['hello', 42, 'oops']),
        );

        $this->assertNotSame(
            [],
            $errors,
            'prefixItems + items: {type: boolean} must reject a string at the overflow index',
        );
    }

    // ============================================================
    // Structured output (issue #282, stage 2)
    //
    // validateStructured() is the source of truth; validate() derives
    // its pointer-keyed map from it. These tests pin the structured
    // entries (pointer + keyword + unprefixed message) and the
    // equivalence between the two views, including through the
    // cascade-dedup pipeline above.
    // ============================================================

    #[Test]
    public function validate_structured_returns_empty_list_for_valid_data(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $schema = ObjectConverter::convert(['type' => 'integer']);

        $this->assertSame([], $runner->validateStructured($schema, 42));
    }

    #[Test]
    public function validate_structured_carries_pointer_and_keyword_per_violation(): void
    {
        $runner = new SchemaValidatorRunner(0);
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'count' => ['type' => 'integer'],
            ],
            'required' => ['count', 'name'],
        ]);
        $data = ObjectConverter::convert(['count' => 'not-an-int']);

        $violations = $runner->validateStructured($schema, $data);

        $byPath = [];
        foreach ($violations as $violation) {
            $byPath[$violation->instancePath][] = $violation;
        }

        $this->assertArrayHasKey('/count', $byPath);
        $this->assertSame('type', $byPath['/count'][0]->keyword);
        $this->assertStringContainsString('integer', $byPath['/count'][0]->message);

        // RFC 6901: the document root is the empty pointer, NOT '/'.
        $this->assertArrayHasKey('', $byPath);
        $this->assertSame('required', $byPath[''][0]->keyword);
    }

    #[Test]
    public function validate_structured_distinguishes_root_from_empty_string_key(): void
    {
        // RFC 6901 pins '' = document root and '/' = the property whose name
        // is the empty string. opis's pathToString() renders both as '/';
        // the structured view must not inherit that ambiguity (the JSON
        // output's instance_path is a frozen compatibility surface), while
        // the legacy pointer-keyed map keeps rendering both as '/'.
        $runner = new SchemaValidatorRunner(0);

        $rootViolationSchema = ObjectConverter::convert(['type' => 'object']);
        $rootViolations = $runner->validateStructured($rootViolationSchema, 'not-an-object');
        $this->assertCount(1, $rootViolations);
        $this->assertSame('', $rootViolations[0]->instancePath);
        $this->assertSame('/', $rootViolations[0]->displayPath());
        $this->assertArrayHasKey('/', self::groupedErrors($runner, $rootViolationSchema, 'not-an-object'));

        $emptyKeySchema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                '' => ['type' => 'integer'],
            ],
        ]);
        $emptyKeyData = ObjectConverter::convert(['' => 'not-an-int']);
        $emptyKeyViolations = $runner->validateStructured($emptyKeySchema, $emptyKeyData);
        $this->assertCount(1, $emptyKeyViolations);
        $this->assertSame('/', $emptyKeyViolations[0]->instancePath);
        $this->assertSame('/', $emptyKeyViolations[0]->displayPath());
        $this->assertArrayHasKey('/', self::groupedErrors($runner, $emptyKeySchema, $emptyKeyData));
    }

    #[Test]
    public function validate_structured_flattening_matches_validate_output(): void
    {
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'properties' => [
                'a' => ['type' => 'integer'],
                'b' => ['type' => 'string', 'enum' => ['ok']],
            ],
            'required' => ['a', 'b', 'missing'],
        ]);
        $data = ObjectConverter::convert(['a' => 'not-int', 'b' => 'not-ok']);

        $mapView = self::groupedErrors(new SchemaValidatorRunner(0), $schema, $data);
        $structured = (new SchemaValidatorRunner(0))->validateStructured($schema, $data);

        $flattenedMap = [];
        foreach ($mapView as $path => $messages) {
            foreach ($messages as $message) {
                $flattenedMap[] = [$path, $message];
            }
        }
        // displayPath() bridges the one deliberate divergence: the map view
        // renders the RFC-6901 root pointer '' as the legacy '/'.
        $flattenedStructured = [];
        foreach ($structured as $violation) {
            $flattenedStructured[] = [$violation->displayPath(), $violation->message];
        }

        $this->assertNotSame([], $flattenedStructured);
        $this->assertSame($flattenedMap, $flattenedStructured);
    }

    #[Test]
    public function validate_structured_applies_cascade_suppression(): void
    {
        // Issue #159 repro through the structured view: the cascading
        // additionalProperties artifact at `/` must be suppressed, leaving
        // only the real enum violation with its keyword.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['message', 'code'],
            'properties' => [
                'message' => ['type' => 'string'],
                'code' => ['type' => 'string', 'enum' => ['allowedCode']],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['message' => 'oops', 'code' => 'notInEnum']);

        $violations = (new SchemaValidatorRunner(0))->validateStructured($schema, $data);

        $this->assertCount(1, $violations);
        $this->assertSame('/code', $violations[0]->instancePath);
        $this->assertSame('enum', $violations[0]->keyword);
    }

    #[Test]
    public function validate_structured_rewrites_partial_cascade_message(): void
    {
        // Mixed cascade: declared `code` is stripped from the
        // additionalProperties message while the genuinely-undeclared
        // `extra` survives, and the rewritten entry keeps its keyword.
        $schema = ObjectConverter::convert([
            'type' => 'object',
            'required' => ['code'],
            'properties' => [
                'code' => ['type' => 'string', 'enum' => ['allowedCode']],
            ],
            'additionalProperties' => false,
        ]);
        $data = ObjectConverter::convert(['code' => 'notInEnum', 'extra' => 'nope']);

        $violations = (new SchemaValidatorRunner(0))->validateStructured($schema, $data);

        $rewritten = null;
        foreach ($violations as $violation) {
            if ($violation->instancePath === '') {
                $rewritten = $violation;
            }
        }

        $this->assertNotNull($rewritten);
        $this->assertSame('additionalProperties', $rewritten->keyword);
        $this->assertSame('Additional object properties are not allowed: extra', $rewritten->message);
        $this->assertSame(['unexpected', ['extra'], false], self::members($rewritten->properties));
    }

    /** @param list<?array{string, list<string>, bool}> $expected */
    #[Test]
    #[DataProvider('provideValidate_structured_names_missing_and_unexpected_membersCases')]
    public function validate_structured_names_missing_and_unexpected_members(string $schema, string $data, array $expected, int $maxErrors = 0): void
    {
        $violations = (new SchemaValidatorRunner($maxErrors))->validateStructured(
            json_decode($schema, flags: JSON_THROW_ON_ERROR),
            json_decode($data, flags: JSON_THROW_ON_ERROR),
        );

        $this->assertSame($expected, array_map(static fn(SchemaViolation $violation): ?array => self::members($violation->properties), $violations));
    }

    #[Test]
    public function validate_named_withholds_unexpected_members_of_a_sensitive_parameter(): void
    {
        $validate = static fn(string $name): ?array => self::members((new SchemaValidatorRunner(0))->validateNamed(
            $name,
            'header.' . $name,
            ['type' => 'object', 'additionalProperties' => false],
            ['s3cr3t' => 'x'],
            OpenApiVersion::V3_1,
            SchemaContext::Request,
        )[0]->violation?->properties);

        $this->assertSame(['unexpected', ['s3cr3t'], false], $validate('X-Meta'));
        $this->assertSame(['unexpected', [], true], $validate('X-Api-Key'));
    }

    #[Test]
    public function violation_copies_keep_the_members(): void
    {
        $violation = new SchemaViolation('', 'required', 'm', properties: new IssueProperties('missing', ['id']));

        $this->assertSame($violation->properties, $violation->redacted()->withInstancePath('/a')->asTruncated()->properties);
    }

    /** @return null|array{string, list<string>, bool} */
    private static function members(?IssueProperties $properties): ?array
    {
        return $properties === null ? null : [$properties->kind, $properties->names, $properties->truncated];
    }

    /**
     * @return array<string, string>
     */
    private static function locations(): array
    {
        /** @var array<string, string> */
        return (new ReflectionProperty(SchemaValidatorRunner::class, 'locations'))->getValue();
    }

    private static function sharedBytes(): int
    {
        /** @var int */
        return (new ReflectionProperty(SchemaValidatorRunner::class, 'sharedBytes'))->getValue();
    }

    /**
     * @return array<string, array{Validator, object, int}>
     */
    private static function sharedSchemas(): array
    {
        /** @var array<string, array{Validator, object, int}> */
        return (new ReflectionProperty(SchemaValidatorRunner::class, 'shared'))->getValue();
    }

    /**
     * @param array<string, string[]> $errors
     */
    private function formatErrors(array $errors): string
    {
        $lines = [];
        foreach ($errors as $path => $messages) {
            foreach ($messages as $message) {
                $lines[] = sprintf('[%s] %s', $path, $message);
            }
        }

        return implode(' | ', $lines);
    }
}
