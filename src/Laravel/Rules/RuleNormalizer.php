<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\Rules;

use BackedEnum;
use Closure;
use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Contracts\Validation\ImplicitRule;
use Illuminate\Contracts\Validation\InvokableRule;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rules\ArrayRule;
use Illuminate\Validation\Rules\Date;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\StringRule;
use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;
use ReflectionProperty;
use Stringable;
use Studio\Gesso\Internal\RuleParity\FieldConstraints;

use function array_filter;
use function array_intersect;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function is_subclass_of;
use function max;
use function method_exists;
use function min;
use function preg_match;
use function str_starts_with;
use function strrchr;
use function substr;
use function trim;

/**
 * Reduces one field's Laravel rules to the constraints a schema keyword can
 * state, and names every rule it cannot reduce with a reason.
 *
 * @internal Part of `gesso:rules`; not a public contract.
 *
 * @phpstan-type SkippedRule array{rule: string, reason: string}
 * @phpstan-type Described array{name: string, parameters: list<mixed>, label: string, implicit: bool}
 */
final class RuleNormalizer
{
    private const RULE_NAMESPACE = 'Illuminate\Validation\Rules\\';

    /** Rules whose outcome depends on other fields or on a callback. */
    private const CONDITIONAL = '/\A(Required|Present|Missing|Prohibited|Exclude|Accepted|Declined)(If|Unless|With|Without)/';

    /** Accept a string as well as the JSON type, so no schema `type` equals them. */
    private const COERCING = ['Integer', 'Numeric', 'Boolean', 'Decimal'];

    /** The JSON type the `:strict` form of a coercing rule accepts. */
    private const STRICT = ['Integer' => 'integer', 'Numeric' => 'number', 'Boolean' => 'boolean'];

    private const DATABASE = ['Exists', 'Unique'];
    private const FILE = ['File', 'ImageFile', 'Image', 'Mimes', 'Mimetypes', 'Extensions', 'Dimensions'];

    /** Unconditional rules that also run on an absent field, but say nothing comparable. */
    private const IMPLICIT = ['Accepted', 'Declined', 'Exclude', 'Filled', 'Missing', 'Prohibited'];

    private function __construct() {}

    /**
     * `constraints` is null when the rules forbid sending the field, or drop it
     * unread (`exclude`): it is then right for the spec not to declare it.
     *
     * @return array{constraints: ?FieldConstraints, skipped: list<SkippedRule>}
     */
    public static function normalize(string $field, mixed $rules): array
    {
        $described = self::describeAll($rules);
        $names = [];
        foreach ($described as $rule) {
            $names[$rule['name']] = true;
        }

        $skipped = [];
        $complete = true;
        $implicit = false;
        $undecided = false;
        $strict = null;
        $enum = null;
        $min = null;
        $max = null;
        $skip = static function (array $rule, string $reason) use (&$skipped): void {
            $skipped[] = ['rule' => $rule['label'], 'reason' => $reason];
        };

        foreach ($described as $rule) {
            $name = $rule['name'];
            $parameters = $rule['parameters'];
            $implicit = $implicit || $rule['implicit'];
            if (in_array($name, ['Required', 'Present', 'Sometimes', 'Nullable', 'Bail', 'String', 'List'], true)) {
                continue;
            }
            if ($name === 'Array') {
                // `array:a,b` also closes the key set, which is not compared.
                if ($parameters !== []) {
                    $skip($rule, 'not_compared');
                }

                continue;
            }
            if (isset(self::STRICT[$name]) && $parameters === ['strict']) {
                $strict ??= self::STRICT[$name];

                continue;
            }
            if (in_array($name, self::COERCING, true)) {
                $skip($rule, 'coercing_type');

                continue;
            }
            if ($name === 'In' || $name === 'Enum') {
                $values = $name === 'In' ? self::strings($parameters) : ($parameters[0] ?? null);
                if (isset($names['Array']) || !is_array($values)) {
                    // On an `array` field Laravel checks the elements, not the field.
                    $skip($rule, isset($names['Array']) ? 'in_on_array' : 'not_compared');
                    $complete = false;

                    continue;
                }
                $enum = $enum === null ? $values : array_values(array_intersect($enum, $values));

                continue;
            }
            $bounds = self::bounds($name, $parameters);
            if ($bounds !== null) {
                $min = $bounds[0] === null ? $min : ($min === null ? $bounds[0] : max($min, $bounds[0]));
                $max = $bounds[1] === null ? $max : ($max === null ? $bounds[1] : min($max, $bounds[1]));

                continue;
            }

            $complete = false;
            $conditional = $name === 'ConditionalRules' || preg_match(self::CONDITIONAL, $name) === 1;
            $implicit = $implicit || $conditional || in_array($name, self::IMPLICIT, true);
            // Excluding drops the other rules; Rule::when() may add `nullable` or `sometimes`.
            $undecided = $undecided || $name === 'ConditionalRules' || str_starts_with($name, 'Exclude');
            if (!method_exists(Validator::class, 'validate' . $name) && $name !== 'ImageFile') {
                // A string registered with Validator::extend() may be implicit.
                $implicit = $implicit || !str_starts_with($name, '@');
            }
            $skip($rule, match (true) {
                $conditional => 'conditional',
                in_array($name, self::DATABASE, true) => 'database',
                str_starts_with($name, '@builtin') || method_exists(Validator::class, 'validate' . $name) || $name === 'ImageFile' => 'not_compared',
                default => 'custom',
            });
        }

        if (isset($names['Prohibited']) || isset($names['Missing']) || isset($names['Exclude'])) {
            return ['constraints' => null, 'skipped' => $skipped];
        }

        $has = static fn(string ...$any): bool => array_filter($any, static fn(string $name): bool => isset($names[$name])) !== [];
        // Laravel compares null as '' with the values of `in`.
        $rejectsNull = $has('String', 'Array', 'List', 'Enum', ...self::COERCING) || ($has('In') && !in_array('', $enum ?? [], true));

        return ['constraints' => new FieldConstraints(
            path: $field,
            presence: match (true) {
                $undecided => 'unknown',
                $has('Sometimes') => 'optional',
                $has('Required', 'Present') => 'required',
                default => $implicit ? 'unknown' : 'optional',
            },
            nullable: match (true) {
                $undecided => null,
                $has('Required') => false,
                $has('Nullable') => $implicit ? null : true,
                default => $rejectsNull ? false : null,
            },
            type: match (true) {
                $strict !== null => $strict,
                $has(...self::COERCING) => 'scalar',
                $has('List') => 'list',
                $has('Array') => 'array',
                $has('String') => 'string',
                default => null,
            },
            // The order of Laravel's Validator::getSize().
            sizeOf: match (true) {
                $has('Integer', 'Numeric', 'Decimal') => 'numeric',
                $has('Array', 'List') => 'array',
                $has(...self::FILE) => 'file',
                $has('String') => 'string',
                default => null,
            },
            enum: $enum,
            min: $min,
            max: $max,
            complete: $complete,
            rejectsEmpty: $has('Required'),
        ), 'skipped' => $skipped];
    }

    /** @return list<Described> */
    private static function describeAll(mixed $rules): array
    {
        $described = [];
        foreach (is_string($rules) ? explode('|', $rules) : (is_array($rules) ? $rules : [$rules]) as $rule) {
            // Laravel splits only these builders on `|`.
            $parts = $rule instanceof ArrayRule || $rule instanceof Date || $rule instanceof Numeric || $rule instanceof StringRule
                ? explode('|', (string) $rule)
                : [$rule];
            foreach ($parts as $part) {
                if ($part !== '' && $part !== null) {
                    $described[] = self::describe($part);
                }
            }
        }

        return $described;
    }

    /** @return Described */
    private static function describe(mixed $rule): array
    {
        if (is_object($rule)) {
            return self::describeObject($rule);
        }
        if (is_array($rule)) {
            /** @var array{string, list<mixed>} $parsed */
            $parsed = ValidationRuleParser::parse($rule);

            return ['name' => $parsed[0], 'parameters' => $parsed[1], 'label' => $parsed[0], 'implicit' => false];
        }
        $rule = is_scalar($rule) ? (string) $rule : '';
        /** @var array{string, list<mixed>} $parsed */
        $parsed = ValidationRuleParser::parse($rule);

        return ['name' => $parsed[0], 'parameters' => $parsed[1], 'label' => $rule, 'implicit' => false];
    }

    /**
     * Rule objects are read by class, never evaluated: a conditional one would
     * run its callback. `@builtin` and `@custom` mark names no string rule has.
     *
     * @return Described
     */
    private static function describeObject(object $rule): array
    {
        $class = $rule::class;
        // Laravel reads `$implicit` from ValidationRule classes the same way.
        $implicit = $rule instanceof ImplicitRule || ($rule->implicit ?? false) === true;
        $described = static fn(string $name, array $parameters = []): array => ['name' => $name, 'parameters' => array_values($parameters), 'label' => $class, 'implicit' => $implicit];

        if ($rule instanceof Enum) {
            return $described('Enum', [self::enumValues($rule)]);
        }
        if ($rule instanceof ConditionalRules) {
            return $described('ConditionalRules');
        }
        if ($rule instanceof In) {
            return self::describe((string) $rule);
        }
        if (str_starts_with($class, self::RULE_NAMESPACE)) {
            $name = substr((string) strrchr($class, '\\'), 1);
            $known = method_exists(Validator::class, 'validate' . $name) || $name === 'ImageFile' || preg_match(self::CONDITIONAL, $name) === 1;

            return $described($known ? $name : '@builtin ' . $name);
        }
        if ($rule instanceof Stringable && !$rule instanceof Rule && !$rule instanceof ValidationRule &&
            !$rule instanceof InvokableRule && !$rule instanceof CompilableRules && !$rule instanceof Closure) {
            return self::describe((string) $rule);
        }

        return $described('@custom');
    }

    /**
     * The backing values an Enum rule accepts, or null for an enum no request
     * value can match.
     *
     * @return ?list<string>
     */
    private static function enumValues(Enum $rule): ?array
    {
        $read = static fn(string $property): mixed => (new ReflectionProperty(Enum::class, $property))->getValue($rule);
        $type = $read('type');
        if (!is_string($type) || !is_subclass_of($type, BackedEnum::class)) {
            return null;
        }
        $only = $read('only');
        $except = $read('except');
        $values = [];
        foreach ($type::cases() as $case) {
            if (is_array($only) && $only !== [] ? in_array($case, $only, true) : !is_array($except) || !in_array($case, $except, true)) {
                $values[] = (string) $case->value;
            }
        }

        return $values;
    }

    /**
     * @param list<mixed> $parameters
     *
     * @return ?list<string>
     */
    private static function strings(array $parameters): ?array
    {
        $values = array_map(static fn(mixed $value): mixed => $value instanceof BackedEnum ? $value->value : $value, $parameters);

        return array_filter($values, static fn(mixed $value): bool => !is_scalar($value)) === []
            ? array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', $values)
            : null;
    }

    /**
     * @param list<mixed> $parameters
     *
     * @return null|array{null|float|int, null|float|int}
     */
    private static function bounds(string $name, array $parameters): ?array
    {
        $numbers = [];
        foreach ($parameters as $parameter) {
            $parameter = is_string($parameter) ? trim($parameter) : $parameter;
            if (!is_numeric($parameter)) {
                return null;
            }
            $numbers[] = $parameter + 0;
        }

        return match (implode(':', [$name, count($numbers)])) {
            'Min:1' => [$numbers[0], null],
            'Max:1' => [null, $numbers[0]],
            'Size:1' => [$numbers[0], $numbers[0]],
            'Between:2' => [$numbers[0], $numbers[1]],
            default => null,
        };
    }
}
