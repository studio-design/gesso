<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const JSON_THROW_ON_ERROR;

use InvalidArgumentException;
use Opis\JsonSchema\Exceptions\InvalidKeywordException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Studio\Gesso\Fuzz\BranchCompleteCaseGenerator;
use Studio\Gesso\Fuzz\FuzzGenerationException;
use Studio\Gesso\Fuzz\PlannedSchemaCase;
use Studio\Gesso\Fuzz\SchemaDataGenerator;
use Studio\Gesso\Fuzz\SchemaValueValidator;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiSchemaConverter;

use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function json_encode;
use function range;
use function set_time_limit;
use function sort;

class BranchCompleteCaseGeneratorTest extends TestCase
{
    /**
     * The studio-auth#1520 incident shape: a primitive-only inline `oneOf`
     * (`string | string[]`) inside an optional property. Rotation with an
     * unlucky case count misses branches; branch-complete generation must
     * cover both `oneOf` branches and both presence states.
     *
     * @var array<string, mixed>
     */
    private const INCIDENT_SHAPE = [
        'type' => 'object',
        'required' => ['active'],
        'properties' => [
            'active' => ['type' => 'boolean'],
            'aud' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
        ],
    ];

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideKeeps_an_otherwise_empty_object_valid_under_its_name_and_value_constraintsCases(): iterable
    {
        $bounded = ['type' => 'integer', 'exclusiveMinimum' => 5];

        yield 'additionalProperties' => [['type' => 'object', 'additionalProperties' => $bounded]];
        yield 'additionalProperties string' => [['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 3]]];
        yield 'additionalProperties with an omittable property' => [[
            'type' => 'object',
            'properties' => ['a' => ['type' => 'string']],
            'additionalProperties' => $bounded,
        ]];
        yield 'additionalProperties with maxProperties' => [['type' => 'object', 'maxProperties' => 3, 'additionalProperties' => $bounded]];
        yield 'nested additionalProperties' => [[
            'type' => 'object',
            'required' => ['m'],
            'properties' => ['m' => ['type' => 'object', 'additionalProperties' => $bounded]],
        ]];
        yield 'patternProperties' => [['type' => 'object', 'patternProperties' => ['^prop' => $bounded]]];
        yield 'propertyNames' => [['type' => 'object', 'propertyNames' => ['pattern' => '^x']]];
        yield 'unevaluatedProperties' => [['type' => 'object', 'unevaluatedProperties' => false]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideResolves_a_discriminated_one_of_met_through_all_ofCases(): iterable
    {
        yield 'allOf member' => [['allOf' => [self::discriminatedPet(), ['type' => 'object']]]];
        yield 'nested allOf member' => [['allOf' => [['allOf' => [self::discriminatedPet()]], ['type' => 'object']]]];
    }

    #[Test]
    public function covers_every_branch_of_an_optional_primitive_only_one_of(): void
    {
        $cases = BranchCompleteCaseGenerator::generate(self::INCIDENT_SHAPE, seed: 1);

        $sawString = false;
        $sawArray = false;
        $sawOmitted = false;
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            if (!isset($case->value['aud'])) {
                $sawOmitted = true;

                continue;
            }
            $sawString = $sawString || is_string($case->value['aud']);
            $sawArray = $sawArray || is_array($case->value['aud']);
        }

        $this->assertTrue($sawString, 'no case pinned the string branch of aud');
        $this->assertTrue($sawArray, 'no case pinned the array branch of aud');
        $this->assertTrue($sawOmitted, 'no case omitted the optional aud property');
    }

    #[Test]
    public function derives_one_case_per_choice_point_branch_pair_plus_extras(): void
    {
        // Choice points: aud presence (2 branches) + aud oneOf (2 branches).
        $this->assertCount(4, BranchCompleteCaseGenerator::generate(self::INCIDENT_SHAPE, seed: 1));
        $this->assertCount(6, BranchCompleteCaseGenerator::generate(self::INCIDENT_SHAPE, seed: 1, extraCases: 2));
    }

    #[Test]
    public function pinned_cases_carry_their_target_choice_point(): void
    {
        $cases = BranchCompleteCaseGenerator::generate(self::INCIDENT_SHAPE, seed: 1, extraCases: 1);

        $targets = [];
        foreach ($cases as $case) {
            if ($case->plan->targetPointer !== null) {
                $targets[] = $case->plan->targetPointer . '@' . $case->plan->targetBranch;
            }
        }

        $this->assertSame([
            '/properties/aud@0',
            '/properties/aud@1',
            '/properties/aud/oneOf@0',
            '/properties/aud/oneOf@1',
        ], $targets);
        $this->assertNull($cases[4]->plan->targetPointer);
    }

    #[Test]
    public function every_generated_case_satisfies_the_converted_schema(): void
    {
        $cases = BranchCompleteCaseGenerator::generate(self::INCIDENT_SHAPE, seed: 1, extraCases: 2);

        foreach ($cases as $case) {
            $this->assertTrue(SchemaValueValidator::isValid($case->value, self::INCIDENT_SHAPE));
        }
    }

    #[Test]
    public function covers_both_nullable_branches(): void
    {
        $cases = BranchCompleteCaseGenerator::generate(['type' => ['string', 'null']], seed: 1);

        $values = array_map(static fn(PlannedSchemaCase $case): mixed => $case->value, $cases);

        $this->assertContains(null, $values);
        $sawString = false;
        foreach ($values as $value) {
            $sawString = $sawString || is_string($value);
        }
        $this->assertTrue($sawString, 'no case pinned the non-null branch');
    }

    #[Test]
    public function covers_both_reachable_nullable_enum_branches(): void
    {
        $schema = [
            'type' => ['string', 'null'],
            'enum' => [null, 'member', 'alternate'],
        ];

        $cases = BranchCompleteCaseGenerator::generate($schema, seed: 1);
        $values = array_map(static fn(PlannedSchemaCase $case): mixed => $case->value, $cases);

        $this->assertCount(2, $cases);
        $this->assertContains(null, $values);
        $this->assertContains('member', $values);
        foreach ($cases as $case) {
            $this->assertTrue(SchemaValueValidator::isValid($case->value, $schema));
            $this->assertSame('/type', $case->plan->targetPointer);
        }
    }

    #[Test]
    public function is_deterministic_for_a_fixed_schema_and_seed(): void
    {
        $first = BranchCompleteCaseGenerator::generate(self::INCIDENT_SHAPE, seed: 7, extraCases: 3);
        $second = BranchCompleteCaseGenerator::generate(self::INCIDENT_SHAPE, seed: 7, extraCases: 3);

        $this->assertSame(
            json_encode(array_map(static fn(PlannedSchemaCase $case): mixed => $case->value, $first)),
            json_encode(array_map(static fn(PlannedSchemaCase $case): mixed => $case->value, $second)),
        );
    }

    #[Test]
    public function generates_a_single_case_for_a_schema_without_choice_points(): void
    {
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'object',
            'required' => ['id'],
            'properties' => ['id' => ['type' => 'integer']],
        ], seed: 1);

        $this->assertCount(1, $cases);
        $this->assertNull($cases[0]->plan->targetPointer);
    }

    #[Test]
    public function rejects_negative_extra_cases(): void
    {
        $this->expectException(InvalidArgumentException::class);

        BranchCompleteCaseGenerator::generate(self::INCIDENT_SHAPE, seed: 1, extraCases: -1);
    }

    #[Test]
    public function propagates_loud_enumeration_failures(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('enumeration');

        BranchCompleteCaseGenerator::generate([
            'oneOf' => [
                ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
                ['type' => 'boolean'],
            ],
        ], seed: 1);
    }

    #[Test]
    public function covers_the_else_branch_of_an_all_of_conditional(): void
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

        $kinds = [];
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $kinds[$case->value['kind']] = true;
        }

        $this->assertArrayHasKey('a', $kinds, 'no case took the then branch');
        $this->assertArrayHasKey('b', $kinds, 'no case took the else branch');
    }

    #[Test]
    public function covers_every_subtype_of_a_discriminator_style_conditional_all_of(): void
    {
        // Discriminator lowering produces this shape: a closed enum plus one
        // if/then pair per subtype. The none-match branch is unsatisfiable
        // here; its probe case must be dropped, not fail the whole run.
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

        $cases = BranchCompleteCaseGenerator::generate($schema, seed: 1);

        $byType = [];
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            $byType[$case->value['petType']] = $case->value;
        }

        $this->assertCount(2, $cases);
        $this->assertArrayHasKey('meow', $byType['cat']);
        $this->assertArrayHasKey('bark', $byType['dog']);
    }

    #[Test]
    public function covers_overlapping_conditionals_without_forcing_exclusivity(): void
    {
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

        $sawBothThens = false;
        $sawNoneMatch = false;
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $sawBothThens = $sawBothThens ||
                (isset($case->value['a'], $case->value['b']));
            $sawNoneMatch = $sawNoneMatch || $case->value['flag'] === false;
        }

        $this->assertTrue($sawBothThens, 'no case satisfied the jointly-firing conditionals');
        $this->assertTrue($sawNoneMatch, 'no case exercised the none-match state');
    }

    #[Test]
    public function keeps_a_reachable_none_match_probe_despite_rotation_misalignment(): void
    {
        // The probe case's iteration rotates the enum onto the excluded
        // discriminator value; one failed generation must not be read as
        // "the none-match state is unreachable".
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string', 'enum' => ['other', 'cat']]],
            'allOf' => [
                [
                    'if' => ['properties' => ['kind' => ['const' => 'cat']], 'required' => ['kind']],
                    'then' => ['required' => ['meow'], 'properties' => ['meow' => ['type' => 'string']]],
                ],
            ],
        ];

        $kinds = [];
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $kinds[$case->value['kind']] = true;
        }

        $this->assertArrayHasKey('other', $kinds, 'the reachable none-match probe was dropped');
    }

    #[Test]
    public function covers_a_none_match_probe_behind_a_long_enum(): void
    {
        // Ten enum values, nine conditionals, and a preceding choice point
        // shifting the probe's iteration: blind retry windows cannot reach
        // the one admissible value, so the excluded set must be filtered out
        // of the enum domain deterministically instead.
        $conditionals = [];
        $excluded = [];
        foreach (range(0, 8) as $i) {
            $conditionals[] = [
                'if' => ['properties' => ['kind' => ['const' => "v{$i}"]], 'required' => ['kind']],
                'then' => ['required' => ["p{$i}"], 'properties' => ["p{$i}" => ['type' => 'string']]],
            ];
            $excluded[] = "v{$i}";
        }
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'oneOf' => [['type' => 'object']],
            'properties' => ['kind' => ['type' => 'string', 'enum' => [...$excluded, 'other']]],
            'allOf' => $conditionals,
        ];

        $kinds = [];
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $kinds[$case->value['kind']] = true;
        }

        $this->assertArrayHasKey('other', $kinds, 'the reachable none-match state behind a long enum was dropped');
    }

    #[Test]
    public function covers_choice_points_inside_a_suppressed_else(): void
    {
        // Overlapping ifs: whenever conditional 0 fires, conditional 1 fires
        // too, so its else — and the optional fallback inside it — is only
        // realizable in the none-match state. The fallback presence branch
        // must be generated from that stable context.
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
                    'else' => ['properties' => ['fallback' => ['type' => 'string']]],
                ],
            ],
        ];

        $sawFallback = false;
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $sawFallback = $sawFallback || isset($case->value['fallback']);
        }

        $this->assertTrue($sawFallback, 'no case realized the optional property inside the suppressed else');
    }

    #[Test]
    public function preserves_an_existing_property_not_when_suppressing_conditionals(): void
    {
        // The property already excludes `forbidden`; suppressing the cat
        // conditional must add to that exclusion, not replace it — otherwise
        // the none-match probe generates `forbidden`, fails validation, and
        // is dropped even though `other` is admissible.
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => [
                'type' => 'string',
                'enum' => ['other', 'forbidden', 'cat'],
                'not' => ['const' => 'forbidden'],
            ]],
            'allOf' => [
                [
                    'if' => ['properties' => ['kind' => ['const' => 'cat']], 'required' => ['kind']],
                    'then' => ['required' => ['meow'], 'properties' => ['meow' => ['type' => 'string']]],
                ],
            ],
        ];

        $kinds = [];
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $kinds[$case->value['kind']] = true;
        }

        $this->assertArrayHasKey('other', $kinds, 'the none-match state lost the pre-existing not exclusion');
        $this->assertArrayNotHasKey('forbidden', $kinds);
    }

    #[Test]
    public function preserves_a_base_not_across_an_else_merge(): void
    {
        // The suppressed conditional's else carries its own kind.not; merging
        // it must not displace the base exclusion of `forbidden`. Otherwise
        // the none-match probe generates `forbidden`, fails validation, and
        // is dropped even though `other` is admissible.
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => [
                'type' => 'string',
                'enum' => ['other', 'forbidden', 'elseForbidden', 'cat'],
                'not' => ['const' => 'forbidden'],
            ]],
            'allOf' => [
                [
                    'if' => ['properties' => ['kind' => ['const' => 'cat']], 'required' => ['kind']],
                    'then' => ['required' => ['meow'], 'properties' => ['meow' => ['type' => 'string']]],
                    'else' => ['properties' => ['kind' => ['not' => ['const' => 'elseForbidden']]]],
                ],
            ],
        ];

        $kinds = [];
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $kinds[$case->value['kind']] = true;
        }

        $this->assertArrayHasKey('other', $kinds, 'the none-match state lost the base not across the else merge');
        $this->assertArrayNotHasKey('forbidden', $kinds);
        $this->assertArrayNotHasKey('elseForbidden', $kinds);
    }

    #[Test]
    public function preserves_a_base_not_across_a_boolean_not_merge(): void
    {
        // `not: false` in the else is a semantic no-op (2020-12 boolean
        // schema); it must not displace the base exclusion of `forbidden`.
        $schema = [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => [
                'type' => 'string',
                'enum' => ['other', 'forbidden', 'cat'],
                'not' => ['const' => 'forbidden'],
            ]],
            'allOf' => [
                [
                    'if' => ['properties' => ['kind' => ['const' => 'cat']], 'required' => ['kind']],
                    'then' => ['required' => ['meow'], 'properties' => ['meow' => ['type' => 'string']]],
                    'else' => ['properties' => ['kind' => ['not' => false]]],
                ],
            ],
        ];

        $kinds = [];
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $kinds[$case->value['kind']] = true;
        }

        $this->assertArrayHasKey('other', $kinds, 'the none-match state lost the base not to a boolean no-op');
        $this->assertArrayNotHasKey('forbidden', $kinds);
    }

    #[Test]
    public function generates_valid_values_for_a_one_of_with_a_boolean_true_branch(): void
    {
        // OpenAPI 3.1 admits boolean Schema Objects. With a `true` sibling,
        // no other oneOf branch can ever be the sole match, so the valid
        // values are exactly those matching nothing else — here, any string
        // except `x`.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'oneOf' => [true, ['const' => 'x']],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsString($case->value);
            $this->assertNotSame('x', $case->value);
        }
    }

    #[Test]
    public function applies_a_boolean_true_if_and_covers_its_then_choice_points(): void
    {
        // `if: true` makes the `then` unconditional; ignoring it generates an
        // empty object that fails the self-check, and the choice point inside
        // the `then` would never be covered.
        $schema = [
            'type' => 'object',
            'if' => true,
            'then' => [
                'required' => ['choice'],
                'properties' => ['choice' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]],
            ],
        ];

        $sawString = false;
        $sawInteger = false;
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $this->assertArrayHasKey('choice', $case->value);
            $sawString = $sawString || is_string($case->value['choice']);
            $sawInteger = $sawInteger || is_int($case->value['choice']);
        }

        $this->assertTrue($sawString, 'no case pinned the string branch under the unconditional then');
        $this->assertTrue($sawInteger, 'no case pinned the integer branch under the unconditional then');
    }

    #[Test]
    public function skips_an_unsatisfiable_boolean_then_and_covers_the_else(): void
    {
        // `then: false` makes the if-holds side unsatisfiable (2020-12
        // boolean schema); only the else branch is generatable. Pinning the
        // then side would crash the run before the reachable else case.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'if' => ['const' => 'x'],
            'then' => false,
            'else' => ['const' => 'y'],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertSame('y', $case->value);
        }
    }

    #[Test]
    public function covers_presence_of_a_boolean_true_property(): void
    {
        // `properties: {x: true}` admits any value for x; both presence
        // states are reachable and must each appear in a case.
        $sawPresent = false;
        $sawOmitted = false;
        foreach (BranchCompleteCaseGenerator::generate([
            'type' => 'object',
            'properties' => ['x' => true],
        ], seed: 1) as $case) {
            $this->assertIsArray($case->value);
            if (array_key_exists('x', $case->value)) {
                $sawPresent = true;
            } else {
                $sawOmitted = true;
            }
        }

        $this->assertTrue($sawPresent, 'no case included the boolean-true property');
        $this->assertTrue($sawOmitted, 'no case omitted the boolean-true property');
    }

    #[Test]
    public function never_includes_a_boolean_false_property(): void
    {
        // Nothing matches `false`, so presence is unreachable; the only
        // valid shape omits x.
        foreach (BranchCompleteCaseGenerator::generate([
            'type' => 'object',
            'required' => ['id'],
            'properties' => ['id' => ['type' => 'integer'], 'x' => false],
        ], seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $this->assertArrayNotHasKey('x', $case->value);
        }
    }

    #[Test]
    public function folds_a_conditional_with_a_false_then_into_permanent_suppression(): void
    {
        // `then: false` means the if side is unsatisfiable: the conditional
        // is not a choice at all — every valid value violates the if and
        // satisfies the else.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'allOf' => [['if' => ['const' => 'x'], 'then' => false, 'else' => ['const' => 'y']]],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertSame('y', $case->value);
        }
    }

    #[Test]
    public function folds_a_conditional_with_a_false_else_into_a_mandatory_condition(): void
    {
        // `else: false` means the if must always hold — again no choice.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'allOf' => [['if' => ['const' => 'a'], 'then' => true, 'else' => false]],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertSame('a', $case->value);
        }
    }

    #[Test]
    public function generates_items_for_a_boolean_true_items_schema(): void
    {
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'array',
            'minItems' => 1,
            'items' => true,
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            $this->assertNotSame([], $case->value);
        }
    }

    #[Test]
    public function does_not_reach_past_a_boolean_false_prefix_item(): void
    {
        // prefixItems[0] is false, so any array with one or more elements is
        // invalid: the oneOf behind it is unreachable and must not produce a
        // forced-size plan.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'array',
            'prefixItems' => [false, ['oneOf' => [['const' => 'x'], ['const' => 'y']]]],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertSame([], $case->value);
        }
    }

    #[Test]
    public function drops_a_one_of_branch_made_unreachable_by_exclusivity(): void
    {
        // `x` matches both branches, so the const branch can never be the
        // sole match; its case is dropped, not a crash.
        $cases = BranchCompleteCaseGenerator::generate([
            'oneOf' => [['type' => 'string'], ['const' => 'x']],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsString($case->value);
            $this->assertNotSame('x', $case->value);
        }
    }

    #[Test]
    public function drops_an_else_branch_made_unreachable_by_a_const(): void
    {
        $cases = BranchCompleteCaseGenerator::generate([
            'const' => 'x',
            'if' => ['const' => 'x'],
            'then' => true,
            'else' => ['const' => 'y'],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertSame('x', $case->value);
        }
    }

    #[Test]
    public function drops_an_omission_branch_made_unreachable_by_min_properties(): void
    {
        // minProperties: 1 with additionalProperties: false means the only
        // optional property can never be omitted.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'object',
            'minProperties' => 1,
            'additionalProperties' => false,
            'properties' => ['a' => ['type' => 'string']],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            $this->assertArrayHasKey('a', $case->value);
        }
    }

    #[Test]
    public function drops_a_presence_branch_made_unreachable_by_conflicting_consts(): void
    {
        // const: a ∧ const: b is a contradiction; the empty-enum marker
        // must survive the later enum merge so the present branch is a
        // proven dead end, not a loud search failure.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'object',
            'properties' => [
                'p' => [
                    'allOf' => [
                        ['const' => 'a'],
                        ['const' => 'b'],
                        ['enum' => ['a', 'b']],
                    ],
                ],
            ],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            $this->assertArrayNotHasKey('p', $case->value);
        }
    }

    #[Test]
    public function covers_an_omission_branch_reachable_through_pattern_properties(): void
    {
        // additionalProperties: false only forbids names that neither
        // `properties` nor `patternProperties` evaluates, so minProperties
        // can be met by a pattern-matched name and omission stays reachable.
        $schema = [
            'type' => 'object',
            'minProperties' => 1,
            'properties' => ['a' => ['type' => 'string']],
            'patternProperties' => ['^x$' => ['type' => 'string']],
            'additionalProperties' => false,
        ];

        $sawOmitted = false;
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertTrue(
                SchemaValueValidator::isValid($case->value, $schema),
                'case ' . json_encode($case->value) . ' is invalid',
            );
            if (is_array($case->value) && !array_key_exists('a', $case->value)) {
                $sawOmitted = true;
            }
        }

        $this->assertTrue($sawOmitted, 'no case omitted the optional property');
    }

    #[Test]
    public function drops_a_conditional_branch_made_unreachable_by_a_folded_suppression(): void
    {
        // The first conditional's then: false permanently forbids x; the
        // second conditional's satisfied side needs x and is unreachable.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'allOf' => [
                ['if' => ['const' => 'x'], 'then' => false],
                ['if' => ['const' => 'x'], 'then' => ['minLength' => 1]],
            ],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsString($case->value);
            $this->assertNotSame('x', $case->value);
        }
    }

    #[Test]
    public function stays_loud_when_the_schema_itself_is_unsatisfiable(): void
    {
        // Dropping unreachable-branch cases must not swallow a schema no
        // value can satisfy: the fallback case still fails loudly.
        $this->expectException(FuzzGenerationException::class);

        BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'oneOf' => [['const' => 'x'], ['const' => 'x']],
        ], seed: 1);
    }

    #[Test]
    public function generates_items_when_the_items_keyword_is_omitted(): void
    {
        // Omitted items is the empty schema (2020-12 §10.3.1.2): elements
        // are unconstrained, not forbidden.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'array',
            'minItems' => 1,
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            $this->assertNotSame([], $case->value);
        }
    }

    #[Test]
    public function covers_the_none_match_state_when_it_is_reachable(): void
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
            ],
        ];

        $sawNonCat = false;
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $sawNonCat = $sawNonCat || $case->value['petType'] !== 'cat';
        }

        $this->assertTrue($sawNonCat, 'no case exercised the none-match state of the conditional');
    }

    #[Test]
    public function covers_same_pointer_choice_points_with_different_content_per_context(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['v'],
            'anyOf' => [
                ['properties' => ['v' => ['oneOf' => [['const' => 'x'], ['const' => 'y']]]]],
                ['properties' => ['v' => ['oneOf' => [['const' => 1], ['const' => 2]]]]],
            ],
        ];

        $values = [];
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $values[json_encode($case->value['v'])] = true;
        }

        foreach (['"x"', '"y"', '1', '2'] as $expected) {
            $this->assertArrayHasKey($expected, $values, "branch producing {$expected} was never generated");
        }
    }

    #[Test]
    public function covers_branches_that_only_exist_under_a_later_composition_branch(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['v'],
            'anyOf' => [
                ['properties' => ['v' => ['oneOf' => [['const' => 'x'], ['const' => 'y']]]]],
                ['properties' => ['v' => ['oneOf' => [['const' => 'x'], ['const' => 'y'], ['const' => 'z']]]]],
            ],
        ];

        $values = [];
        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $values[$case->value['v']] = true;
        }

        $this->assertArrayHasKey('z', $values, 'the third branch of the wider rediscovery was never generated');
    }

    #[Test]
    public function covers_a_choice_point_inside_an_empty_by_default_array(): void
    {
        // The pinned case must force at least one item so the branch under
        // `items` is actually exercised even though minItems allows [].
        $schema = [
            'type' => 'array',
            'minItems' => 0,
            'items' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
        ];

        $cases = BranchCompleteCaseGenerator::generate($schema, seed: 1);

        $sawString = false;
        $sawInteger = false;
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            foreach ($case->value as $item) {
                $sawString = $sawString || is_string($item);
                $sawInteger = $sawInteger || is_int($item);
            }
        }

        $this->assertTrue($sawString, 'no case exercised the string items branch');
        $this->assertTrue($sawInteger, 'no case exercised the integer items branch');
    }

    #[Test]
    public function covers_each_any_of_branch_constrained_by_an_all_of_enum(): void
    {
        // The allOf enum narrows each anyOf branch: branch 0 admits only
        // `b`, branch 1 only `c`. A whole-schema check alone cannot tell a
        // case that took branch 0 from one that merely passed via branch 1.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'anyOf' => [
                ['enum' => ['a', 'b']],
                ['const' => 'c'],
            ],
            'allOf' => [
                ['enum' => ['c', 'b']],
            ],
        ], seed: 1);

        $byBranch = [];
        foreach ($cases as $case) {
            if ($case->plan->targetPointer === '/anyOf') {
                $byBranch[$case->plan->targetBranch] = $case->value;
            }
        }

        $this->assertSame('b', $byBranch[0] ?? null, 'branch 0 never produced its only admissible value');
        $this->assertSame('c', $byBranch[1] ?? null);
    }

    #[Test]
    public function covers_each_any_of_branch_constrained_by_an_all_of_type(): void
    {
        // Both branches stay reachable under the allOf type union; each
        // pinned case must produce a value of its own branch's type.
        $cases = BranchCompleteCaseGenerator::generate([
            'anyOf' => [
                ['type' => 'string'],
                ['type' => 'integer'],
            ],
            'allOf' => [
                ['type' => ['string', 'integer']],
            ],
        ], seed: 1);

        $byBranch = [];
        foreach ($cases as $case) {
            if ($case->plan->targetPointer === '/anyOf') {
                $byBranch[$case->plan->targetBranch] = $case->value;
            }
        }

        $this->assertIsString($byBranch[0] ?? null);
        $this->assertIsInt($byBranch[1] ?? null, 'the integer branch was never actually taken');
    }

    #[Test]
    public function drops_an_any_of_case_that_cannot_take_its_target_branch(): void
    {
        // The allOf forces strings, so the integer branch is unreachable;
        // its case must be dropped, not kept mislabeled with a value that
        // only passes through the string branch.
        $cases = BranchCompleteCaseGenerator::generate([
            'anyOf' => [
                ['type' => 'integer'],
                ['type' => 'string'],
            ],
            'allOf' => [
                ['type' => 'string'],
            ],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsString($case->value);
            if ($case->plan->targetPointer === '/anyOf') {
                $this->assertSame(1, $case->plan->targetBranch, 'the unreachable integer branch was kept');
            }
        }
    }

    #[Test]
    public function drops_a_conditional_case_whose_value_matches_a_suppressed_if(): void
    {
        // The node const forces `x`, so the none-match state (no `if`
        // firing) is unreachable — but `x` is valid for the whole schema,
        // so only a per-branch check can tell the case was mislabeled.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'const' => 'x',
            'allOf' => [
                ['if' => ['const' => 'x'], 'then' => ['minLength' => 1]],
            ],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertSame('x', $case->value);
            if ($case->plan->targetPointer === '/allOf') {
                $this->assertSame(0, $case->plan->targetBranch, 'the unreachable none-match state was kept');
            }
        }
    }

    #[Test]
    public function drops_an_else_case_whose_value_satisfies_the_if(): void
    {
        // The node const forces the `if` to fire, so the else side is
        // unreachable — yet its generated value `x` passes the whole
        // schema through the then side.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'const' => 'x',
            'if' => ['const' => 'x'],
            'then' => ['minLength' => 1],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertSame('x', $case->value);
            if ($case->plan->targetPointer === '/if') {
                $this->assertSame(0, $case->plan->targetBranch, 'the unreachable else side was kept');
            }
        }
    }

    #[Test]
    public function covers_a_pattern_branch_narrowed_by_an_all_of_pattern(): void
    {
        // `pattern` cannot be merged conjunctively, so the branch view loses
        // the branch's own pattern to the allOf one; a single failed
        // candidate must not be read as proof the branch is unreachable —
        // "A" satisfies branch 0.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'anyOf' => [
                ['pattern' => '^[A-Z]+$'],
                ['const' => 'z'],
            ],
            'allOf' => [
                ['pattern' => '^[A-Za-z]+$'],
            ],
        ], seed: 1);

        $byBranch = [];
        foreach ($cases as $case) {
            if ($case->plan->targetPointer === '/anyOf') {
                $byBranch[$case->plan->targetBranch] = $case->value;
            }
        }

        $this->assertArrayHasKey(0, $byBranch, 'the reachable uppercase branch was silently dropped');
        $this->assertMatchesRegularExpression('/^[A-Z]+$/', $byBranch[0]);
        $this->assertSame('z', $byBranch[1] ?? null);
    }

    #[Test]
    public function stays_loud_when_a_target_search_cannot_conclude(): void
    {
        // Digits and lowercase are disjoint, so branch 0 is unreachable —
        // but the generator cannot prove that: its candidates vary without
        // ever succeeding. That must fail explicitly, not drop silently.
        $this->expectException(FuzzGenerationException::class);

        BranchCompleteCaseGenerator::generate([
            'type' => 'string',
            'anyOf' => [
                ['pattern' => '^[0-9]+$'],
                ['const' => 'z'],
            ],
            'allOf' => [
                ['pattern' => '^[a-z]+$'],
            ],
        ], seed: 1);
    }

    #[Test]
    public function generates_integer_cases_for_an_integer_narrowed_by_number(): void
    {
        // integer is a subtype of number (2020-12 §6.1.1): the conjunction
        // is integer, not the empty set.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'integer',
            'allOf' => [['type' => 'number']],
            'anyOf' => [['minimum' => 0], ['maximum' => -1]],
        ], seed: 1);

        $byBranch = [];
        foreach ($cases as $case) {
            $this->assertIsInt($case->value);
            if ($case->plan->targetPointer === '/anyOf') {
                $byBranch[$case->plan->targetBranch] = $case->value;
            }
        }

        $this->assertGreaterThanOrEqual(0, $byBranch[0] ?? -1);
        $this->assertLessThanOrEqual(-1, $byBranch[1] ?? 0);
    }

    #[Test]
    public function covers_enum_branches_with_numerically_equal_values(): void
    {
        // 1 and 1.0 are the same mathematical value (2020-12 §4.2.2); the
        // enum conjunction admits it.
        $cases = BranchCompleteCaseGenerator::generate([
            'allOf' => [['enum' => [1]], ['enum' => [1.0]]],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            // JSON Schema equality, not PHP identity: the generated value
            // may surface as int 1 or float 1.0 depending on merge order.
            $this->assertTrue(SchemaValueValidator::isValid($case->value, ['const' => 1]));
        }
    }

    #[Test]
    public function covers_a_presence_branch_gated_by_a_dependent_schema(): void
    {
        // dependentSchemas applies its subschema to the whole object when
        // `a` is present (2020-12 §10.2.2.4): {a, b: 4} is valid, but only
        // one of b's five untargeted rotations produces it. An identical
        // presence observation across a too-narrow search must not be read
        // as proof the present branch is unreachable.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'object',
            'required' => ['b'],
            'properties' => [
                'a' => ['type' => 'string'],
                'b' => ['anyOf' => [
                    ['const' => 0],
                    ['const' => 1],
                    ['const' => 2],
                    ['const' => 3],
                    ['const' => 4],
                ]],
            ],
            'dependentSchemas' => [
                'a' => ['properties' => ['b' => ['const' => 4]]],
            ],
        ], seed: 1);

        $present = null;
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            if (array_key_exists('a', $case->value)) {
                $present = $case->value;
            }
        }

        $this->assertNotNull($present, 'the reachable present branch of a was silently dropped');
        $this->assertSame(4, $present['b']);
    }

    #[Test]
    public function stays_loud_when_a_dependent_schema_gates_a_synthesized_pattern(): void
    {
        // {"host": "b.example.com"} is valid, but the pattern synthesizer
        // deterministically produces a different label. Generator
        // determinism is not a proof that no other value exists on the
        // schema: without a static unreachability proof the present branch
        // must fail loudly, never be dropped silently.
        $this->expectException(FuzzGenerationException::class);

        BranchCompleteCaseGenerator::generate([
            'type' => 'object',
            'properties' => [
                'host' => [
                    'type' => 'string',
                    'pattern' => '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\\.)+example\\.com$',
                ],
            ],
            'dependentSchemas' => [
                'host' => ['properties' => ['host' => ['const' => 'b.example.com']]],
            ],
        ], seed: 1);
    }

    #[Test]
    public function drops_a_present_case_whose_property_was_trimmed(): void
    {
        // maxProperties 1 with a required sibling means `b` can never be
        // present; the trim removes it, so keeping the case would label a
        // b-less object as covering b's presence.
        $cases = BranchCompleteCaseGenerator::generate([
            'type' => 'object',
            'maxProperties' => 1,
            'required' => ['a'],
            'properties' => [
                'a' => ['type' => 'string'],
                'b' => ['type' => 'string'],
            ],
        ], seed: 1);

        $this->assertNotSame([], $cases);
        foreach ($cases as $case) {
            $this->assertIsArray($case->value);
            if ($case->plan->targetPointer === '/properties/b' && $case->plan->targetBranch === 0) {
                $this->assertArrayHasKey('b', $case->value, 'a present-targeted case lost its property to the trim');
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[Test]
    #[DataProvider('provideKeeps_an_otherwise_empty_object_valid_under_its_name_and_value_constraintsCases')]
    public function keeps_an_otherwise_empty_object_valid_under_its_name_and_value_constraints(array $schema): void
    {
        $converted = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $cases = BranchCompleteCaseGenerator::generate($converted, seed: 1, extraCases: 3);

        $this->assertNotSame([], $cases);
        foreach ($cases as $index => $case) {
            SchemaValueValidator::assertValid($case->value, $converted, $index);
        }
    }

    #[Test]
    public function keeps_the_plan_less_filler_member_an_additional_properties_schema_accepts(): void
    {
        $this->assertSame(
            [['property0' => 'value'], ['property0' => 'value'], ['property0' => 'value']],
            SchemaDataGenerator::generate(['type' => 'object', 'additionalProperties' => ['type' => 'string']], 3, seed: 1),
        );
    }

    /**
     * Name-aware filling is a retry after the historical generation failed,
     * so values that generated before keep their seeded output (#988).
     */
    #[Test]
    public function keeps_the_seeded_output_of_objects_that_generated_before_name_aware_filling(): void
    {
        $optional = ['a' => ['type' => 'string'], 'b' => ['type' => 'integer'], 'c' => ['type' => 'boolean']];
        $enumNames = OpenApiSchemaConverter::convert(
            ['type' => 'object', 'properties' => $optional, 'minProperties' => 2, 'propertyNames' => ['enum' => ['a', 'b', 'c']]],
            OpenApiVersion::V3_1,
        );
        $closed = OpenApiSchemaConverter::convert(
            ['type' => 'object', 'properties' => $optional, 'minProperties' => 2, 'additionalProperties' => false, 'patternProperties' => ['_id$' => ['type' => 'integer']]],
            OpenApiVersion::V3_1,
        );
        $nested = OpenApiSchemaConverter::convert(
            ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'minProperties' => 1, 'propertyNames' => ['pattern' => '^k']]],
            OpenApiVersion::V3_1,
        );
        $bounded = OpenApiSchemaConverter::convert(
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'integer']], 'maxProperties' => 3, 'propertyNames' => ['pattern' => '^[a-z]$']],
            OpenApiVersion::V3_1,
        );
        // Member names, not faker-produced values: the names show which
        // historical round was adopted and do not vary across faker versions.
        $names = static fn(array $schema): array => array_map(
            static fn(PlannedSchemaCase $case): array => array_keys((array) $case->value),
            BranchCompleteCaseGenerator::generate($schema, seed: 7),
        );

        $this->assertSame([['a', 'b', 'c'], ['b', 'c'], ['a', 'b', 'c'], ['a', 'c'], ['a', 'b', 'c'], ['a', 'b']], $names($enumNames));
        $this->assertSame([['a', 'b', 'c'], ['b', 'c'], ['a', 'b', 'c'], ['a', 'c'], ['a', 'b', 'c'], ['a', 'b']], $names($closed));
        $this->assertSame([[]], $names($nested));
        $this->assertSame([['a'], [], ['b'], ['a']], $names($bounded));
        $this->assertSame('[{},{},{},{}]', json_encode(SchemaDataGenerator::generate($nested, 4, seed: 7), JSON_THROW_ON_ERROR));
    }

    /**
     * Case 0 rotates every optional property out; the name-aware retry
     * brings declared ones back to meet minProperties instead of failing.
     */
    #[Test]
    public function meets_min_properties_with_declared_names_when_the_rotation_left_them_out(): void
    {
        $schema = OpenApiSchemaConverter::convert(
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'integer'], 'c' => ['type' => 'boolean']], 'minProperties' => 2, 'propertyNames' => ['enum' => ['a', 'b', 'c']]],
            OpenApiVersion::V3_1,
        );

        foreach (SchemaDataGenerator::generate($schema, 4, seed: 7) as $index => $value) {
            $this->assertIsArray($value);
            $this->assertGreaterThanOrEqual(2, count($value), (string) $index);
        }
    }

    #[Test]
    public function fills_past_a_declared_property_that_takes_a_filler_name(): void
    {
        // On a collision the filler loop never grew the object; a regression
        // would hang, so cap the run instead of waiting on the suite.
        set_time_limit(10);

        try {
            $values = SchemaDataGenerator::generate(
                ['type' => 'object', 'properties' => ['property1' => ['type' => 'string']], 'maxProperties' => 4],
                3,
                seed: 1,
            );
        } finally {
            set_time_limit(0);
        }

        $this->assertIsArray($values[1]);
        $this->assertSame(['property1', 'property2', 'property3', 'property4'], array_keys($values[1]));
    }

    /**
     * The converted `Pet` of #993: branches leave `kind` open, so a route to
     * the sibling under the selected branch is ruled out only by `oneOf`
     * exclusivity. It is dropped there and realized under its own branch.
     */
    #[Test]
    public function drops_a_discriminator_route_under_the_branch_it_does_not_select(): void
    {
        $animal = static fn(string $member): array => [
            'type' => 'object',
            'required' => ['kind', $member],
            'properties' => ['kind' => ['type' => 'string'], $member => ['type' => 'boolean']],
            'additionalProperties' => false,
        ];
        $route = static fn(string $value, array $then): array => [
            'if' => ['properties' => ['kind' => ['enum' => [$value]]], 'required' => ['kind']],
            'then' => $then,
        ];
        $cat = $animal('meow');
        $dog = $animal('bark');
        $schema = ['oneOf' => [$cat, $dog], 'allOf' => [
            ['properties' => ['kind' => ['enum' => ['cat', 'dog', 'Cat', 'Dog']]], 'required' => ['kind']],
            $route('cat', $cat),
            $route('dog', $dog),
            $route('Cat', $cat),
            $route('Dog', $dog),
        ]];

        $cases = BranchCompleteCaseGenerator::generate($schema, seed: 1);

        $this->assertSame(
            [
                ['/oneOf' => 0],
                ['/oneOf' => 1],
                ['/oneOf' => 0, '/allOf' => 0],
                ['/oneOf' => 0, '/allOf' => 2],
                ['/oneOf' => 1, '/allOf' => 1],
                ['/oneOf' => 1, '/allOf' => 3],
            ],
            array_map(static fn(PlannedSchemaCase $case): array => $case->plan->selections, $cases),
        );
        foreach ($cases as $index => $case) {
            SchemaValueValidator::assertValid($case->value, $schema, $index);
        }
    }

    /**
     * A default mapping lowers to `if: {not: <known values>}`. With no route
     * firing, the value must hold a known value that no route matches, so
     * the none-match state is unreachable and no case targets it (#993).
     */
    #[Test]
    public function proves_the_none_match_state_of_a_default_mapping_unreachable(): void
    {
        $known = ['properties' => ['kind' => ['enum' => ['cat']]], 'required' => ['kind']];
        $cat = [
            'type' => 'object',
            'required' => ['kind', 'lives'],
            'properties' => ['kind' => ['const' => 'cat'], 'lives' => ['type' => 'integer']],
            'additionalProperties' => false,
        ];
        $other = [
            'type' => 'object',
            'required' => ['name'],
            'properties' => ['kind' => ['not' => ['enum' => ['cat']]], 'name' => ['type' => 'string']],
            'additionalProperties' => false,
        ];
        $schema = ['oneOf' => [$cat, $other], 'allOf' => [
            ['if' => ['not' => $known], 'then' => $other],
            ['if' => $known, 'then' => $cat],
        ]];

        $cases = BranchCompleteCaseGenerator::generate($schema, seed: 1);

        $this->assertSame(
            [
                ['/oneOf' => 0],
                ['/oneOf' => 1],
                ['/oneOf' => 0, '/allOf' => 1],
                ['/oneOf' => 1, '/allOf' => 0],
                ['/oneOf' => 1, '/allOf' => 0, '/properties/kind' => 0],
                ['/oneOf' => 1, '/allOf' => 0, '/properties/kind' => 1],
            ],
            array_map(static fn(PlannedSchemaCase $case): array => $case->plan->selections, $cases),
        );
        foreach ($cases as $index => $case) {
            SchemaValueValidator::assertValid($case->value, $schema, $index);
        }
    }

    #[Test]
    public function turns_the_last_resort_flag_off_after_a_generation_that_fails_every_pass(): void
    {
        try {
            BranchCompleteCaseGenerator::generate(
                ['type' => 'array', 'minItems' => 3, 'uniqueItems' => true, 'items' => ['enum' => ['a', 'b']]],
                seed: 1,
            );
            $this->fail('three unique items from two values generated');
        } catch (FuzzGenerationException) {
        }

        $this->assertFalse((new ReflectionProperty(SchemaDataGenerator::class, 'lastResort'))->getValue());
    }

    #[Test]
    public function still_refuses_an_empty_enum_the_spec_wrote(): void
    {
        // Only the generator's own conflict marker reads as `false` (#989);
        // an `enum: []` from the spec stays the schema error opis reports.
        $this->expectException(InvalidKeywordException::class);

        BranchCompleteCaseGenerator::generate(['anyOf' => [['enum' => []], ['type' => 'integer']]], seed: 1);
    }

    #[Test]
    public function fills_a_unique_array_past_the_item_the_plan_pins(): void
    {
        // Every item a plan pins to one discriminated branch is the same
        // object; only the first is kept pinned, later items are released (#994).
        $cases = BranchCompleteCaseGenerator::generate(
            ['type' => 'array', 'minItems' => 2, 'uniqueItems' => true, 'items' => self::discriminatedPet()],
            seed: 1,
        );

        $this->assertSame(['cat', 'dog', 'cat', 'dog'], array_map(
            static fn(PlannedSchemaCase $case): mixed => self::kindsOf($case->value)[0] ?? null,
            $cases,
        ));
        foreach ($cases as $case) {
            $kinds = self::kindsOf($case->value);
            sort($kinds);
            $this->assertSame(['cat', 'dog'], $kinds);
        }
    }

    #[Test]
    public function still_fails_a_unique_array_larger_than_its_item_domain(): void
    {
        $this->expectException(FuzzGenerationException::class);

        BranchCompleteCaseGenerator::generate(
            ['type' => 'array', 'minItems' => 3, 'uniqueItems' => true, 'items' => self::discriminatedPet()],
            seed: 1,
        );
    }

    #[Test]
    public function fills_an_unpinned_unique_array_beside_a_discriminated_one_of_met_through_all_of(): void
    {
        // The last pass resolves the allOf-wrapped pet; the unique week days
        // carry no pins to release, so they keep the full retry budget.
        $schema = [
            'type' => 'object',
            'required' => ['pet', 'days'],
            'properties' => [
                'pet' => ['allOf' => [self::discriminatedPet(), ['type' => 'object']]],
                'days' => ['type' => 'array', 'minItems' => 7, 'uniqueItems' => true, 'items' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 6]],
                'note' => ['type' => 'string'],
            ],
        ];

        foreach (BranchCompleteCaseGenerator::generate($schema, seed: 1) as $case) {
            $this->assertIsArray($case->value);
            $this->assertCount(7, $case->value['days']);
        }
    }

    #[Test]
    public function drops_dead_discriminator_routes_of_a_prefix_item(): void
    {
        $cases = BranchCompleteCaseGenerator::generate(
            ['type' => 'array', 'prefixItems' => [self::discriminatedPet()]],
            seed: 1,
        );

        $this->assertSame([
            ['/items' => 1, '/prefixItems/0/oneOf' => 0],
            ['/items' => 1, '/prefixItems/0/oneOf' => 1],
            ['/items' => 1, '/prefixItems/0/oneOf' => 0, '/prefixItems/0/allOf' => 0],
            ['/items' => 1, '/prefixItems/0/oneOf' => 1, '/prefixItems/0/allOf' => 1],
        ], self::selectionsOf($cases));
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[Test]
    #[DataProvider('provideResolves_a_discriminated_one_of_met_through_all_ofCases')]
    public function resolves_a_discriminated_one_of_met_through_all_of(array $schema): void
    {
        $cases = BranchCompleteCaseGenerator::generate($schema, seed: 1);

        $this->assertSame([
            ['/oneOf' => 0],
            ['/oneOf' => 1],
            ['/oneOf' => 0, '/allOf' => 0],
            ['/oneOf' => 1, '/allOf' => 1],
        ], self::selectionsOf($cases));
        $this->assertSame(['cat', 'dog', 'cat', 'dog'], array_map(
            static fn(PlannedSchemaCase $case): mixed => self::kindsOf([$case->value])[0] ?? null,
            $cases,
        ));
    }

    #[Test]
    public function still_rejects_a_second_composition_keyword_met_through_all_of(): void
    {
        $this->expectException(InvalidArgumentException::class);

        BranchCompleteCaseGenerator::generate(
            ['allOf' => [
                self::discriminatedPet(),
                ['oneOf' => [['type' => 'object'], ['type' => 'object', 'minProperties' => 1]]],
            ]],
            seed: 1,
        );
    }

    #[Test]
    public function generates_format_values_their_sibling_pattern_accepts(): void
    {
        $uri = ['type' => 'string', 'format' => 'uri', 'pattern' => '^https://'];
        $hostname = ['type' => 'string', 'format' => 'hostname', 'pattern' => '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\\.)+example\\.com$'];

        foreach ([$uri, $hostname, ['type' => ['string', 'null']] + $hostname] as $schema) {
            for ($seed = 1; $seed <= 50; $seed++) {
                foreach (BranchCompleteCaseGenerator::generate($schema, $seed) as $case) {
                    $this->assertTrue(SchemaValueValidator::isValid($case->value, $schema), "seed {$seed}");
                }
            }
        }

        // A seed that generated before keeps its value.
        $this->assertSame('https://borer.com/odit-fugit-ab-eos.html', BranchCompleteCaseGenerator::generate($uri, 17)[0]->value);
    }

    #[Test]
    public function refuses_a_format_its_sibling_pattern_contradicts(): void
    {
        $this->expectException(FuzzGenerationException::class);

        BranchCompleteCaseGenerator::generate(['type' => ['string', 'null'], 'format' => 'uri', 'pattern' => '^[0-9]+$'], 1);
    }

    /**
     * The converted form of a discriminated `oneOf` whose branches pin the
     * property with `const`: the branches, plus one `if`/`then` route per
     * explicit and implicit mapping value.
     *
     * @return array<string, mixed>
     */
    private static function discriminatedPet(): array
    {
        $subtype = static fn(string $kind): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['const' => $kind]],
        ];
        $route = static fn(string $value, string $kind): array => [
            'if' => ['properties' => ['kind' => ['enum' => [$value]]], 'required' => ['kind']],
            'then' => $subtype($kind),
        ];

        return [
            'oneOf' => [$subtype('cat'), $subtype('dog')],
            'allOf' => [
                ['properties' => ['kind' => ['enum' => ['cat', 'dog', 'Cat', 'Dog']]], 'required' => ['kind']],
                $route('cat', 'cat'),
                $route('dog', 'dog'),
                $route('Cat', 'cat'),
                $route('Dog', 'dog'),
            ],
        ];
    }

    /**
     * @param list<PlannedSchemaCase> $cases
     *
     * @return list<array<string, int>>
     */
    private static function selectionsOf(array $cases): array
    {
        return array_map(static fn(PlannedSchemaCase $case): array => $case->plan->selections, $cases);
    }

    /**
     * @return list<mixed>
     */
    private static function kindsOf(mixed $items): array
    {
        $kinds = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $kinds[] = is_array($item) ? $item['kind'] ?? null : null;
        }

        return $kinds;
    }
}
