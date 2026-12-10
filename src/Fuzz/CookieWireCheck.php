<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Internal\RequestUriBuilder;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Request\CookieParameterValidator;
use Studio\Gesso\Validation\Support\ParameterStyleDeserializer;
use Studio\Gesso\Validation\Support\ParameterStyleSerializer;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\TypeCoercer;
use WeakMap;

use function array_is_list;
use function array_key_exists;
use function array_keys;
use function implode;
use function is_array;
use function is_scalar;
use function is_string;
use function preg_match;
use function rawurldecode;
use function rawurlencode;
use function sprintf;

/**
 * The cookie half of {@see ParameterWireCheck}: the cookie map a case sends
 * (name → decoded value, as a cookie bag holds it), read back as
 * {@see CookieParameterValidator} reads it. A class of its own so that an
 * operation without cookie parameters does not load it.
 *
 * @internal Fuzz plumbing; not public API.
 */
final class CookieWireCheck
{
    /** A cookie name: an RFC 6265 §4.1.1 token. */
    private const NAME = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';

    /** @var null|WeakMap<ExploredCase, array<array-key, mixed>> the cookies the explorer generated, by case */
    private static ?WeakMap $generated = null;
    private readonly CookieParameterValidator $validator;

    /**
     * @param list<array<string, mixed>> $parameters the operation's collected Parameter Objects
     * @param array<string, array<string, mixed>> $declarations name => first `in: cookie` declaration
     */
    public function __construct(
        private readonly ParameterWireCheck $wire,
        private readonly array $parameters,
        private readonly array $declarations,
        private readonly string $method,
        private readonly string $matchedPath,
        private readonly OpenApiVersion $version,
        private readonly string $dialect,
        private readonly string $scope,
        SchemaValidatorRunner $runner,
    ) {
        $this->validator = new CookieParameterValidator($runner);
    }

    /**
     * Whether a cookie can be sent so that the validator reads the value
     * written: a token name, and in `style: cookie`, whose value is not
     * percent-decoded (OAS 3.2 §4.12.2.2), only unreserved characters, so
     * the raw `Cookie` header and the decoded map agree.
     *
     * ponytail: `style: cookie` values with reserved characters are not sent;
     * carry the raw `Cookie` header beside the map to send them.
     */
    public static function sendable(string $name, string $text, mixed $style): bool
    {
        return preg_match(self::NAME, $name) === 1 && match ($style) {
            'form' => true,
            'cookie' => rawurlencode($text) === $text,
            default => false,
        };
    }

    /**
     * The `Cookie` header that carries a name → value cookie map: each value
     * percent-encoded, as PHP decodes `$_COOKIE`, pairs joined by `; `
     * (RFC 6265 §4.2.1). `null` without cookies.
     *
     * @param array<array-key, mixed> $cookies
     */
    public static function header(array $cookies): ?string
    {
        if ($cookies === []) {
            return null;
        }
        $pairs = [];
        foreach ($cookies as $name => $value) {
            $pairs[] = $name . '=' . rawurlencode((string) RequestUriBuilder::serialise($value));
        }

        return implode('; ', $pairs);
    }

    /**
     * Remember `$cookies` as what the explorer generated for `$case`.
     *
     * @param array<array-key, mixed> $cookies
     */
    public static function generated(ExploredCase $case, array $cookies): void
    {
        self::$generated ??= new WeakMap();
        self::$generated[$case] = $cookies;
    }

    /** Let a copy of a case remember what was generated for the case. */
    public static function carryGenerated(ExploredCase $from, ExploredCase $to): void
    {
        if (self::$generated !== null && isset(self::$generated[$from])) {
            self::$generated[$to] = self::$generated[$from];
        }
    }

    /**
     * The `-b` argument of a curl snippet: {@see self::header()}, with every
     * cookie redacted unless it still has the value the explorer generated
     * and its name is not sensitive; inside a non-exploded object, the
     * values of sensitive properties are redacted as in a query.
     * `$redact` false shows them all.
     *
     * @param list<array<string, mixed>> $parameters the case's Parameter Objects
     */
    public static function curl(ExploredCase $case, array $parameters, bool $redact): string
    {
        if (!$redact) {
            return (string) self::header($case->cookies);
        }
        $generated = self::$generated[$case] ?? null;
        $pairs = [];
        foreach ($case->cookies as $name => $value) {
            $name = (string) $name;
            $shown = $generated !== null && array_key_exists($name, $generated) && $generated[$name] === $value && !CurlCommandFormatter::isSensitiveName($name);
            $pairs[] = $shown ? self::shown($name, $value, RequestUriBuilder::declaration($parameters, 'cookie', $name)) : $name . '=' . CurlCommandFormatter::REDACTED_PLACEHOLDER;
        }

        return implode('; ', $pairs);
    }

    /**
     * The cookies a valid case sends for its generated cookie values
     * ({@see self::written()}), and why they would
     * not be read back as generated or accepted. An optional cookie that
     * cannot be sent or read back as generated is left out; a required one
     * is a problem.
     *
     * @param array<array-key, mixed> $values generated values by cookie name
     *
     * @return array{array<string, string>, list<string>}
     */
    public function valid(array $values): array
    {
        $entries = [];
        $problems = [];
        foreach ($values as $name => $value) {
            $name = (string) $name;
            $declaration = $this->declarations[$name] ?? null;
            if ($declaration === null) {
                continue;
            }
            $written = self::written($name, $value, $declaration);
            if ($written !== null) {
                $entries[$name] = $written;
            } elseif (($declaration['required'] ?? false) === true) {
                $problems[] = sprintf("cookie parameter '%s' cannot be sent as a cookie", $name);
            }
        }

        // One cookie's entries can change how another reads back.
        do {
            $cookies = [];
            foreach ($entries as $written) {
                foreach ($written as $key => $text) {
                    $cookies[(string) $key] = $text;
                }
            }
            $dropped = false;
            foreach (array_keys($entries) as $name) {
                $name = (string) $name;
                $declaration = $this->declarations[$name];
                $problem = ParameterWireCheck::comparison($declaration, $values[$name], $this->restored($declaration, $cookies));
                if ($problem === null) {
                    continue;
                }
                if (($declaration['required'] ?? false) === true) {
                    return [$cookies, [...$problems, sprintf("cookie parameter '%s' %s", $name, $problem)]];
                }
                unset($entries[$name]);
                $dropped = true;
            }
        } while ($dropped);

        foreach ($this->validator->validate($this->method, $this->matchedPath, $this->parameters, $cookies, [], $this->version, $this->dialect, $this->scope) as $error) {
            $problems[] = $error->message;
        }

        return [$cookies, $problems];
    }

    /**
     * The valid case's cookies with cookie parameter `$name` set to
     * `$value`, or removed: its own cookie and the ones its exploded object
     * claims are replaced. `null` when the value cannot be sent as cookies,
     * or no cookie parameter is named `$name`.
     *
     * @return null|array<string, mixed>
     */
    public function with(ExploredCase $valid, string $name, mixed $value, bool $remove): ?array
    {
        $declaration = $this->declarations[$name] ?? null;
        if ($declaration === null) {
            return null;
        }
        $cookies = $valid->cookies;
        unset($cookies[$name]);
        foreach (array_keys(ParameterStyleDeserializer::spreadObject($name, $declaration, self::schema($declaration), $valid->cookies, $this->parameters) ?? []) as $key) {
            unset($cookies[$key]);
        }
        if ($remove) {
            return $cookies;
        }
        $written = self::written($name, $value, $declaration);
        if ($written === null) {
            return null;
        }
        foreach ($written as $key => $text) {
            $cookies[(string) $key] = $text;
        }

        return $cookies;
    }

    /**
     * {@see ParameterWireCheck::rejects()} for a cookie: the valid case's
     * cookies with the target's replaced ({@see self::with()}), read back as
     * {@see CookieParameterValidator} reads a cookie map.
     */
    public function rejects(ExploredCase $valid, string $name, SchemaMutation $mutation, bool $remove): bool
    {
        if (!isset($this->declarations[$name])) {
            return false;
        }
        if (!$remove) {
            $judged = $this->wire->judged($valid, 'cookie', $name, $mutation);
            if ($judged !== null) {
                return $judged;
            }
        }
        $cookies = $this->with($valid, $name, $mutation->value, $remove);
        if ($cookies === null) {
            return false;
        }
        $errors = $this->validator->validate($this->method, $this->matchedPath, $this->wire->targeting($name, 'cookie'), $cookies, [], $this->version, $this->dialect, $this->scope);
        if (!$remove) {
            return ParameterWireCheck::reported(ParameterWireCheck::violated($errors, $name), $mutation);
        }
        foreach ($errors as $error) {
            if ($error->name === $name && $error->keyword === $mutation->keyword && $error->instancePath === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cookies a value is sent as, name → decoded value: the pairs of a
     * `form` query parameter, which `style: cookie` shares (OAS 3.2
     * §4.12.6), so a scalar or a non-exploded array or object goes under its
     * own name (`R,100,G,200`) and an exploded object as one cookie per
     * property. `null` when it sends none, repeats a name (an exploded array
     * of two or more items, which a cookie map cannot carry), or one of them
     * cannot be sent ({@see self::sendable()}).
     *
     * @param array<string, mixed> $declaration
     *
     * @return null|array<string, string>
     */
    private static function written(string $name, mixed $value, array $declaration): ?array
    {
        $style = $declaration['style'] ?? 'form';
        $written = [];
        foreach (ParameterStyleSerializer::queryPairs($name, $value, ['style' => 'form'] + $declaration, false) as [$key, $text]) {
            $key = rawurldecode($key);
            $text = rawurldecode($text);
            if (isset($written[$key]) || !self::sendable($key, $text, $style)) {
                return null;
            }
            $written[$key] = $text;
        }

        return $written === [] ? null : $written;
    }

    /**
     * One cookie as {@see self::header()} writes it; a non-exploded object,
     * read back as the validator reads it, with the values of its sensitive
     * properties redacted.
     *
     * @param null|array<string, mixed> $declaration
     */
    private static function shown(string $name, mixed $value, ?array $declaration): string
    {
        $schema = $declaration === null ? [] : self::schema($declaration);
        $object = $declaration !== null && is_string($value) && TypeCoercer::isObjectSchema($schema)
            ? ParameterStyleDeserializer::deserialize($value, $declaration, $schema)
            : null;
        $redacted = is_array($object) && !array_is_list($object) ? CurlCommandFormatter::redactValues($object) : $object;
        if ($redacted === $object) {
            return (string) self::header([$name => $value]);
        }
        $pieces = [];
        foreach ((array) $redacted as $key => $item) {
            $pieces[] = rawurlencode((string) $key);
            $pieces[] = $item === CurlCommandFormatter::REDACTED_PLACEHOLDER ? $item : rawurlencode(is_scalar($item) ? (string) $item : '');
        }

        return $name . '=' . implode('%2C', $pieces);
    }

    /**
     * @param array<string, mixed> $declaration
     *
     * @return array<string, mixed>
     */
    private static function schema(array $declaration): array
    {
        /** @var array<string, mixed> */
        return is_array($declaration['schema'] ?? null) ? $declaration['schema'] : [];
    }

    /**
     * What {@see CookieParameterValidator} restores for a cookie parameter
     * from a cookie map before type coercion; `null` when it did not arrive.
     *
     * @param array<string, mixed> $parameter
     * @param array<array-key, mixed> $cookies
     */
    private function restored(array $parameter, array $cookies): mixed
    {
        /** @var string $name */
        $name = $parameter['name'];
        $schema = self::schema($parameter);
        $value = $cookies[$name] ?? ParameterStyleDeserializer::spreadObject($name, $parameter, $schema, $cookies, $this->parameters);

        return $value === null ? null : ParameterStyleDeserializer::deserialize($value, $parameter, $schema);
    }
}
