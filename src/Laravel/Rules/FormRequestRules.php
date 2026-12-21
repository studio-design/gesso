<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\Rules;

use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_DOUBLE_COLON;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NEW;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_OBJECT_OPERATOR;
use const T_STATIC;
use const T_STRING;
use const T_VARIABLE;
use const T_WHITESPACE;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use PhpToken;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

use function array_filter;
use function array_slice;
use function array_values;
use function count;
use function file;
use function get_debug_type;
use function implode;
use function in_array;
use function is_a;
use function is_array;
use function is_file;
use function ltrim;
use function method_exists;
use function strrpos;
use function strtolower;
use function substr;

/**
 * Reads the `rules()` of the FormRequest a route action asks for, without
 * resolving it from the container (that would authorize and validate).
 *
 * `rules()` runs once per class, on a request with no input. One that reads
 * the request, the route or the user would return rules for that empty
 * request, so it is refused by reading its source. A read inside another
 * class it calls is not seen.
 *
 * @internal Part of `gesso:rules`; not a public contract.
 *
 * @phpstan-type Reading array{class: ?string, rules: ?array<array-key, mixed>, reason: ?string, detail: ?string}
 */
final class FormRequestRules
{
    /** Overriding one of these changes what is validated, or adds checks `rules()` does not show. */
    private const HOOKS = [
        'prepareForValidation', 'validationData', 'validationRules', 'validator', 'withValidator', 'after',
        'getValidatorInstance', 'createDefaultValidator', 'all', 'input',
    ];

    /** @var array<string, Reading> */
    private array $read = [];

    public function __construct(private readonly Application $app) {}

    /** @return Reading */
    public function forRoute(Route $route): array
    {
        try {
            $parameters = $route->signatureParameters(['subClass' => FormRequest::class]);
        } catch (Throwable $e) {
            return self::refuse(null, 'action_not_reflectable', $e->getMessage());
        }
        // For a method that does not exist Laravel answers "no parameters".
        // getActionMethod() answers the class name for an invokable controller.
        $controller = $route->getControllerClass();
        $method = $controller === null ? '' : Str::afterLast((string) $route->getAction('uses'), '@');
        if ($controller !== null && !method_exists($controller, $method)) {
            return self::refuse(null, 'action_not_reflectable', $route->getActionName() . ' does not exist');
        }
        $classes = [];
        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType) {
                $classes[] = $type->getName();
            }
        }
        if (count($classes) !== 1) {
            return $classes === []
                ? self::refuse(null, 'no_form_request')
                : self::refuse(null, 'multiple_form_requests', implode(', ', $classes));
        }

        return $this->read[$classes[0]] ??= $this->read($classes[0]);
    }

    /**
     * What `$method`, or a method of the request it calls, reads besides
     * constants: a reason and the expression, or null when nothing is found.
     *
     * @param ReflectionClass<FormRequest> $concrete
     * @param array<string, true> $seen
     *
     * @return null|array{string, string}
     */
    private static function dependency(ReflectionClass $concrete, ReflectionMethod $method, array &$seen): ?array
    {
        $key = strtolower($method->class . '::' . $method->name);
        if (isset($seen[$key])) {
            return null;
        }
        $seen[$key] = true;
        $file = $method->getFileName();
        if ($file === false || !is_file($file)) {
            return ['rules_depend_on_request', $method->name . '() has no readable source'];
        }
        $start = (int) $method->getStartLine();
        $source = implode('', array_slice((array) file($file), $start - 1, (int) $method->getEndLine() - $start + 1));
        $tokens = array_values(array_filter(
            PhpToken::tokenize('<?php ' . $source),
            static fn(PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));

        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? null;
            $member = $tokens[$i + 2] ?? null;
            $calls = ($tokens[$i + 3]->text ?? '') === '(';
            $called = null;
            if ($token->is(T_VARIABLE) && $token->text === '$this') {
                if ($next === null || $member === null || !$next->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) || !$member->is(T_STRING)) {
                    return ['rules_depend_on_request', '$this'];
                }
                $name = $member->text;
                if (!$calls) {
                    if ($concrete->hasProperty($name) && !is_a(FormRequest::class, $concrete->getProperty($name)->class, true)) {
                        continue;
                    }

                    return ['rules_depend_on_request', '$this->' . $name];
                }
                $called = $concrete->hasMethod($name) ? $concrete->getMethod($name) : null;
                if ($called === null || self::isFrameworkMethod($called)) {
                    return [self::frameworkRead($name), '$this->' . $name . '()'];
                }
            } elseif ($next !== null && $member !== null && $calls && $next->is(T_DOUBLE_COLON) && $member->is(T_STRING)) {
                $scope = strtolower($token->text);
                if ($token->is(T_STATIC) || $scope === 'self' || $scope === 'parent') {
                    $owner = $scope === 'parent' ? $method->getDeclaringClass()->getParentClass() : $concrete;
                    $called = $owner !== false && $owner->hasMethod($member->text) ? $owner->getMethod($member->text) : null;
                    if ($called === null || self::isFrameworkMethod($called)) {
                        return [self::frameworkRead($member->text), $token->text . '::' . $member->text . '()'];
                    }
                } else {
                    $reason = match (self::shortName($token)) {
                        'request' => 'rules_depend_on_request',
                        'route' => 'rules_read_route',
                        'auth' => 'rules_read_user',
                        default => null,
                    };
                    if ($reason !== null) {
                        return [$reason, $token->text . '::' . $member->text . '()'];
                    }
                }
            } elseif ($next !== null && $next->text === '(' && in_array(self::shortName($token), ['request', 'auth'], true) &&
                !($tokens[$i - 1] ?? $token)->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW])) {
                return [self::shortName($token) === 'auth' ? 'rules_read_user' : 'rules_depend_on_request', $token->text . '()'];
            }

            $nested = $called === null ? null : self::dependency($concrete, $called, $seen);
            if ($nested !== null) {
                return $nested;
            }
        }

        return null;
    }

    private static function frameworkRead(string $method): string
    {
        return match (strtolower($method)) {
            'route' => 'rules_read_route',
            'user' => 'rules_read_user',
            default => 'rules_depend_on_request',
        };
    }

    /** Declared by FormRequest or something it extends or uses, not by the application. */
    private static function isFrameworkMethod(ReflectionMethod $method): bool
    {
        return is_a(FormRequest::class, $method->class, true);
    }

    private static function shortName(PhpToken $token): ?string
    {
        if (!$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            return null;
        }
        $name = ltrim($token->text, '\\');
        $separator = strrpos($name, '\\');

        return strtolower($separator === false ? $name : substr($name, $separator + 1));
    }

    /** @return Reading */
    private static function refuse(?string $class, string $reason, ?string $detail = null): array
    {
        return ['class' => $class, 'rules' => null, 'reason' => $reason, 'detail' => $detail];
    }

    /** @return Reading */
    private function read(string $class): array
    {
        /** @var class-string<FormRequest> $class */
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if (!$reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
            return self::refuse($class, 'form_request_not_instantiable');
        }
        foreach (self::HOOKS as $hook) {
            if ($reflection->hasMethod($hook) && !self::isFrameworkMethod($reflection->getMethod($hook))) {
                return self::refuse($class, 'has_validation_hook', $hook . '()');
            }
        }
        if (!$reflection->hasMethod('rules')) {
            return self::refuse($class, 'no_rules');
        }

        $rules = $reflection->getMethod('rules');
        foreach ($rules->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && is_a($type->getName(), Request::class, true)) {
                return self::refuse($class, 'rules_depend_on_request', 'rules($' . $parameter->getName() . ')');
            }
        }
        $seen = [];
        $dependency = self::dependency($reflection, $rules, $seen);
        if ($dependency !== null) {
            return self::refuse($class, $dependency[0], $dependency[1]);
        }

        try {
            $request = new $class();
            $request->setContainer($this->app);
            $returned = $this->app->call([$request, 'rules']);
        } catch (Throwable $e) {
            return self::refuse($class, 'rules_threw', $e::class . ': ' . $e->getMessage());
        }
        if (!is_array($returned)) {
            return self::refuse($class, 'rules_threw', 'rules() returned ' . get_debug_type($returned) . ', not an array.');
        }

        return $returned === []
            ? self::refuse($class, 'no_rules')
            : ['class' => $class, 'rules' => $returned, 'reason' => null, 'detail' => null];
    }
}
