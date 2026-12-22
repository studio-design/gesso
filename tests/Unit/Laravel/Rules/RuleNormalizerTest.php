<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Laravel\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\Internal\RuleParity\FieldConstraints;
use Studio\Gesso\Laravel\Rules\RuleNormalizer;

use function array_column;

enum RuleNormalizerStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}

enum RuleNormalizerPure
{
    case One;
}

final class RuleNormalizerTest extends TestCase
{
    /** @return iterable<string, array{mixed}> */
    public static function provideNull_and_absence_match_the_laravel_validatorCases(): iterable
    {
        foreach ([
            'required|string', 'sometimes|required|string', 'present|nullable|string', 'nullable|string', 'required|nullable|string',
            'string', 'array', 'list', 'integer', 'numeric', 'boolean', 'decimal:2', 'in:a,b', 'bail|required|max:3', 'sometimes|nullable|integer',
            'present|string',
        ] as $rules) {
            yield $rules => [$rules];
        }
        yield 'empty string among the values' => [[Rule::in(['', 'a'])]];
        yield 'enum object' => [[Rule::enum(RuleNormalizerStatus::class)]];
        yield 'nullable enum object' => [['nullable', Rule::enum(RuleNormalizerStatus::class)]];
    }

    /** @return iterable<string, array{mixed, string, string}> */
    public static function provideAn_unread_rule_is_named_with_its_reasonCases(): iterable
    {
        yield 'integer' => ['integer', 'integer', 'coercing_type'];
        yield 'conditional string' => ['required_if:kind,a', 'required_if:kind,a', 'conditional'];
        yield 'exclude' => ['exclude_unless:kind,a', 'exclude_unless:kind,a', 'conditional'];
        yield 'database' => ['unique:users,email', 'unique:users,email', 'database'];
        yield 'database object' => [[Rule::unique('users')], 'Illuminate\Validation\Rules\Unique', 'database'];
        yield 'format' => ['email', 'email', 'not_compared'];
        yield 'extension' => ['app_rule:1', 'app_rule:1', 'custom'];
        yield 'conditional rules' => [[Rule::when(true, 'max:3')], 'Illuminate\Validation\ConditionalRules', 'conditional'];
        yield 'closure' => [[static function (string $attribute, mixed $value, Closure $fail): void {}], Closure::class, 'custom'];
        yield 'password' => [[Password::min(8)], 'Illuminate\Validation\Rules\Password', 'not_compared'];
        yield 'file' => [[File::types(['pdf'])], 'Illuminate\Validation\Rules\File', 'not_compared'];
        yield 'pure enum' => [[Rule::enum(RuleNormalizerPure::class)], 'Illuminate\Validation\Rules\Enum', 'not_compared'];
        yield 'in on an array' => ['array|in:a,b', 'in:a,b', 'in_on_array'];
        yield 'closed keys' => ['array:a,b', 'array:a,b', 'not_compared'];
        yield 'bound that is not a number' => ['min:foo', 'min:foo', 'not_compared'];
    }

    /** The claims the comparison rests on, checked against Laravel instead of assumed. */
    #[Test]
    #[DataProvider('provideNull_and_absence_match_the_laravel_validatorCases')]
    public function null_and_absence_match_the_laravel_validator(mixed $rules): void
    {
        $constraints = self::constraints($rules);

        $this->assertSame(self::laravelAccepts([], $rules) ? 'optional' : 'required', $constraints->presence);
        if ($constraints->nullable !== null) {
            $this->assertSame(self::laravelAccepts(['f' => null], $rules), $constraints->nullable);
        }
    }

    #[Test]
    #[DataProvider('provideAn_unread_rule_is_named_with_its_reasonCases')]
    public function an_unread_rule_is_named_with_its_reason(mixed $rules, string $rule, string $reason): void
    {
        $this->assertSame([['rule' => $rule, 'reason' => $reason]], RuleNormalizer::normalize('f', $rules)['skipped']);
    }

    #[Test]
    public function sizes_combine_and_measure_what_laravel_measures(): void
    {
        $string = self::constraints('string|between:2,10|max:8');
        $this->assertSame([2, 8, 'string'], [$string->min, $string->max, $string->sizeOf]);

        $numeric = self::constraints(['string', 'integer', 'size:3']);
        $this->assertSame([3, 3, 'numeric'], [$numeric->min, $numeric->max, $numeric->sizeOf]);

        $this->assertSame(1.5, self::constraints('numeric|min:1.5')->min);
        $this->assertSame('file', self::constraints('file|max:100')->sizeOf);
        $this->assertNull(self::constraints('max:3')->sizeOf);
    }

    #[Test]
    public function required_rejects_empty_values_like_the_laravel_validator(): void
    {
        foreach (['required|string', 'sometimes|required|string', 'present|string', 'string'] as $rules) {
            $this->assertSame(!self::laravelAccepts(['f' => ''], $rules), self::constraints($rules)->rejectsEmpty, $rules);
        }
        foreach (['required|array', 'present|array', 'array'] as $rules) {
            $this->assertSame(!self::laravelAccepts(['f' => []], $rules), self::constraints($rules)->rejectsEmpty, $rules);
        }
    }

    #[Test]
    public function value_sets_are_read_from_every_spelling(): void
    {
        $this->assertSame(['a', 'b,c'], self::constraints([Rule::in(['a', 'b,c'])])->enum);
        $this->assertSame(['1', '2'], self::constraints([['in', 1, 2]])->enum);
        $this->assertSame(['b'], self::constraints(['in:a,b', 'in:b,c'])->enum);
        $this->assertSame(['draft', 'published', 'archived'], self::constraints([Rule::enum(RuleNormalizerStatus::class)])->enum);
        $this->assertSame(['draft'], self::constraints([Rule::enum(RuleNormalizerStatus::class)->only(RuleNormalizerStatus::Draft)])->enum);
        $this->assertSame(['draft', 'published'], self::constraints([Rule::enum(RuleNormalizerStatus::class)->except(RuleNormalizerStatus::Archived)])->enum);
    }

    #[Test]
    public function an_unread_rule_leaves_presence_known_unless_it_may_set_it(): void
    {
        $this->assertSame('optional', self::constraints('string|unique:users')->presence);
        $this->assertFalse(self::constraints('string|unique:users')->complete);
        $this->assertTrue(self::constraints('integer|min:1')->complete);
        $this->assertSame('unknown', self::constraints('string|required_if:a,b')->presence);
        $this->assertSame('unknown', self::constraints('required|exclude_if:a,b')->presence);
        $this->assertSame('unknown', self::constraints('app_rule')->presence);
        $this->assertSame('optional', self::constraints([self::customRule(false)])->presence);
        $this->assertSame('unknown', self::constraints([self::customRule(true)])->presence);
        // Runs even for null, so `nullable` alone no longer settles it.
        $this->assertNull(self::constraints('nullable|required_if:a,b')->nullable);
    }

    /** `Rule::when()` may add `nullable` or `sometimes`, and is not evaluated. */
    #[Test]
    public function conditional_rules_leave_presence_and_null_unknown(): void
    {
        $this->assertTrue(self::laravelAccepts(['f' => null], ['string', Rule::when(true, 'nullable')]));
        $this->assertNull(self::constraints(['string', Rule::when(true, 'nullable')])->nullable);
        $this->assertTrue(self::laravelAccepts([], ['required', Rule::when(true, 'sometimes')]));
        $this->assertSame('unknown', self::constraints(['required', Rule::when(true, 'sometimes')])->presence);
    }

    #[Test]
    public function a_strict_type_rule_is_compared(): void
    {
        foreach (['integer:strict' => 'integer', 'numeric:strict' => 'number', 'boolean:strict' => 'boolean', 'integer' => 'scalar'] as $rule => $type) {
            $this->assertSame($type, self::constraints($rule)->type);
        }
        $this->assertSame([], RuleNormalizer::normalize('f', 'integer:strict')['skipped']);
    }

    #[Test]
    public function a_conditional_rule_object_is_not_evaluated(): void
    {
        $rule = Rule::requiredIf(static fn(): bool => throw new RuntimeException('evaluated'));

        $this->assertSame(['conditional'], array_column(RuleNormalizer::normalize('f', [$rule])['skipped'], 'reason'));
    }

    #[Test]
    public function a_field_the_rules_forbid_or_drop_has_no_constraints(): void
    {
        $this->assertNull(RuleNormalizer::normalize('f', 'prohibited')['constraints']);
        $this->assertNull(RuleNormalizer::normalize('f', 'missing')['constraints']);
        // Laravel drops the field before the rules after `exclude` run.
        $this->assertTrue(self::laravelAccepts(['f' => 123], 'exclude|string|max:2'));
        $this->assertNull(RuleNormalizer::normalize('f', 'exclude|string|max:2')['constraints']);
    }

    private static function constraints(mixed $rules): FieldConstraints
    {
        $constraints = RuleNormalizer::normalize('f', $rules)['constraints'];
        self::assertNotNull($constraints);

        return $constraints;
    }

    /** @param array<string, mixed> $data */
    private static function laravelAccepts(array $data, mixed $rules): bool
    {
        return (new Validator(new Translator(new ArrayLoader(), 'en'), $data, ['f' => $rules]))->passes();
    }

    private static function customRule(bool $implicit): ValidationRule
    {
        return new class ($implicit) implements ValidationRule {
            public function __construct(public bool $implicit) {}

            public function validate(string $attribute, mixed $value, Closure $fail): void {}
        };
    }
}
