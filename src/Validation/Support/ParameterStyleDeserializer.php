<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use Opis\JsonSchema\Helper;
use Studio\Gesso\Spec\RecursiveSchema;

use function array_chunk;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_pad;
use function array_values;
use function count;
use function explode;
use function implode;
use function is_array;
use function is_scalar;
use function is_string;
use function ltrim;
use function preg_match;
use function rawurldecode;
use function str_contains;
use function str_ends_with;
use function str_ireplace;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use function urldecode;

/**
 * Turns a parameter's serialized string back into the value its schema
 * describes, following the declared `style` / `explode` (OAS 3.2 §4.12.3,
 * Style Examples §4.12.6):
 *
 * - `simple` (path, header): `a,b` → list; objects `R,100,G,200` or, exploded,
 *   `R=100,G=200` → map.
 * - `label` (path): strips the leading `.`; elements are joined by `,`, or by
 *   `.` when exploded.
 * - `matrix` (path): strips `;name=`; an exploded array repeats it
 *   (`;id=1;id=2`) and an exploded object drops it (`;R=100;G=200`).
 * - `form` + `explode: false`, `pipeDelimited`, `spaceDelimited` (query), and
 *   `form` / `cookie` + `explode: false` (cookie): split on `,` / `|` / space
 *   into a list, or into a map for objects.
 *
 * Primitives come back as one string with the `label` / `matrix` prefix
 * stripped. Exploded `form` / `cookie` values arrive already split into
 * separate keys, and `deepObject` values already nested, so they pass through
 * ({@see self::spreadObject()} gathers an exploded object). So does anything
 * this class cannot read — a malformed `style` / `explode`, a missing prefix,
 * an odd-length key/value list — and the schema then reports the mismatch.
 *
 * Splitting happens before percent-decoding wherever the encoded form is
 * available, because RFC 6570 expansion percent-encodes a delimiter inside a
 * value (`%2C`) and joins elements with the literal one. Path values arrive
 * encoded and are decoded per piece with `rawurldecode()`; headers are never
 * percent-decoded (OAS 3.2 §4.12.2.2), and cookies arrive already decoded
 * (PHP's `$_COOKIE`, {@see self::parseCookieHeader()}) or, for an OpenAPI 3.2
 * `style: cookie`, deliberately undecoded, so neither is decoded here. Query values arrive decoded, so the caller may supply the
 * raw wire value; it is used only when it decodes to
 * the framework-parsed value — PSR-7 allows the parsed query map to diverge
 * from the URI, and the parsed map is what the application saw. Without a
 * usable raw value the decoded string is split as a best effort.
 *
 * Parameters with no `in` (form-body `encoding` entries) are read as query
 * parameters.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ParameterStyleDeserializer
{
    /**
     * @param array<string, mixed> $parameter
     * @param array<string, mixed> $schema
     * @param null|string $rawValue the query parameter's percent-encoded wire value, when the caller has access to the raw query string
     */
    public static function deserialize(mixed $value, array $parameter, array $schema, ?string $rawValue = null): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        [$wire, $decode] = match ($parameter['in'] ?? 'query') {
            'path' => [$value, rawurldecode(...)],
            'header', 'cookie' => [$value, static fn(string $piece): string => $piece],
            // PSR-7 allows the parsed query map to diverge from the URI; only
            // trust the raw value when it decodes to what the application saw.
            default => $rawValue !== null && urldecode($rawValue) === $value
                ? [$rawValue, urldecode(...)]
                : [$value, static fn(string $piece): string => $piece],
        };
        $untouched = $decode($wire);

        $style = ParameterStyle::of($parameter);
        if ($style === null) {
            return $untouched;
        }
        $kind = self::kind($schema);

        $pieces = self::pieces($wire, $style, $kind, self::name($parameter), $wire === $rawValue);
        if ($pieces === null) {
            return $untouched;
        }

        if ($kind === null) {
            return $decode($pieces[0]);
        }

        if ($kind === 'array') {
            return array_map($decode, $pieces);
        }

        $object = [];
        if ($style->explode) {
            foreach ($pieces as $pair) {
                $pair = explode('=', $pair, 2);
                if (count($pair) !== 2) {
                    return $untouched;
                }
                $object[$decode($pair[0])] = $decode($pair[1]);
            }

            return $object;
        }

        if (count($pieces) % 2 !== 0) {
            return $untouched;
        }
        foreach (array_chunk($pieces, 2) as [$key, $item]) {
            $object[$decode($key)] = $decode($item);
        }

        return $object;
    }

    /**
     * The leading delimiter a `label` / `matrix` value must start with
     * (OAS 3.2 §4.12.5: it "MUST be included"), when `$value` lacks it.
     * `null` when the value has it, or the style has none.
     *
     * @param array<string, mixed> $parameter
     * @param array<string, mixed> $schema
     */
    public static function missingPrefix(string $value, array $parameter, array $schema): ?string
    {
        $prefix = ParameterStyle::of($parameter)?->prefix(self::kind($schema), self::name($parameter));
        if ($prefix === null) {
            return null;
        }

        return str_starts_with($value, $prefix) ? null : $prefix;
    }

    /**
     * The value a query parameter carries, deserialized by its style:
     * `$queryParams[$name]`, or the object {@see self::spreadObject()}
     * rebuilds from per-property keys. A single raw pair is split before
     * percent-decoding; repeated keys mean the exploded form was used and
     * there is nothing to split. `null` when the parameter was not sent.
     *
     * @param array<string, mixed> $parameter
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $queryParams the framework-parsed query map
     * @param list<array<string, mixed>> $parameters every parameter of the operation
     * @param array<string, list<string>> $rawValues {@see self::parseRawValues()} of the raw query string, `[]` when unavailable
     */
    public static function queryValue(array $parameter, array $schema, array $queryParams, array $parameters, array $rawValues): mixed
    {
        $name = self::name($parameter);
        $value = $queryParams[$name] ?? self::spreadObject($name, $parameter, $schema, $queryParams, $parameters);
        if ($value === null) {
            return null;
        }

        $rawList = $rawValues[$name] ?? null;
        $rawValue = $rawList !== null && count($rawList) === 1 ? $rawList[0] : null;

        return self::deserialize($value, $parameter, $schema, $rawValue);
    }

    /**
     * A header as looked up from a normalized header map, as a list of its
     * occurrences: `[]` when absent, one element for a single value
     * (HeaderBag's `list<string>` unwrapped), and two or more when the header
     * was repeated and its schema is not an array. Repeated string lines of
     * an array schema are joined with `,` into one value (RFC 9110 §5.3),
     * which is the `style: simple` array serialization.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<mixed>
     */
    public static function headerOccurrences(mixed $raw, array $schema): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            return [$raw];
        }
        if (count($raw) > 1 && TypeCoercer::isArraySchema($schema) && array_filter($raw, is_string(...)) === $raw) {
            $raw = [implode(',', $raw)];
        }

        return array_values($raw);
    }

    /**
     * The value a header carries ({@see self::headerOccurrences()}),
     * deserialized by the `style` / `explode` of its Parameter or Header
     * Object. `null` when absent, repeated against a non-array schema, or
     * not a scalar.
     *
     * @param array<string, mixed> $definition the Parameter or Header Object
     * @param array<string, mixed> $schema
     */
    public static function headerValue(array $definition, array $schema, mixed $raw): mixed
    {
        $occurrences = self::headerOccurrences($raw, $schema);
        $value = count($occurrences) === 1 ? $occurrences[0] : null;

        return is_scalar($value) ? self::deserialize($value, ['in' => 'header'] + $definition, $schema) : null;
    }

    /**
     * Parse a raw query string into parameter name → percent-encoded values
     * in wire order. Names are decoded (to match framework-parsed maps);
     * values are kept encoded so non-exploded styles can be split before
     * decoding. WireQueryParser (PSR-7, the MockHttpClient fake) builds on this.
     *
     * @return array<string, list<string>>
     */
    public static function parseRawValues(string $rawQueryString): array
    {
        $values = [];
        foreach (explode('&', $rawQueryString) as $pair) {
            [$encodedName, $encodedValue] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($encodedName);
            if ($name === '') {
                continue;
            }

            $values[$name][] = $encodedValue;
        }

        return $values;
    }

    /**
     * Rebuild an object parameter whose properties travel as values of their
     * own: an exploded `form` query object (`R=100&G=200`), an exploded
     * `form` / `cookie` cookie object (`R=100; G=200`), and a `deepObject`
     * (`color[R]=100`) when the query map was not parsed with PHP's bracket
     * syntax — the client-side PSR-7 adapter and the MockHttpClient fake keep
     * `color[R]` as a flat key. Frameworks hand a `deepObject` over already
     * nested, under `$name`.
     *
     * An exploded object owns every key that no other parameter of the
     * operation in the same location declares and that its schema can hold
     * as a property ({@see self::admitsProperty()}). Two such objects that can
     * both hold a key each receive it: OpenAPI leaves that serialization
     * ambiguous.
     *
     * @param array<string, mixed> $parameter
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $values the location's name → value map (query parameters or cookies)
     * @param list<array<string, mixed>> $parameters every parameter of the operation
     *
     * @return null|array<string, mixed> `null` when no property was sent
     */
    public static function spreadObject(string $name, array $parameter, array $schema, array $values, array $parameters): ?array
    {
        if (!TypeCoercer::isObjectSchema($schema)) {
            return null;
        }

        $in = $parameter['in'] ?? 'query';
        $spread = ParameterStyle::objectSpread($parameter);
        $object = [];
        if ($spread === 'deepObject') {
            foreach ($values as $key => $value) {
                $key = (string) $key;
                if (str_starts_with($key, "{$name}[") && str_ends_with($key, ']')) {
                    $object[substr($key, strlen($name) + 1, -1)] = $value;
                }
            }
        } elseif ($spread !== null) {
            $others = [];
            foreach ($parameters as $other) {
                if (($other['in'] ?? null) === $in && is_string($other['name'] ?? null) && $other['name'] !== $name) {
                    $others[] = $other['name'];
                }
            }

            foreach ($values as $key => $value) {
                $key = (string) $key;
                if (!self::claimedByOther($key, $others) && self::admitsProperty($schema, $key)) {
                    $object[$key] = $value;
                }
            }
        }

        return $object === [] ? null : $object;
    }

    /**
     * Parse `Cookie` request header lines (RFC 6265 §4.2: `n1=v1; n2=v2`)
     * into name → value, for adapters that have no framework-parsed cookie
     * map. Values are `rawurldecode()`d, as PHP does for `$_COOKIE`, unless
     * `$decode` is false; a repeated name keeps its last value.
     *
     * @param list<string> $lines
     *
     * @return array<string, string>
     */
    public static function parseCookieHeader(array $lines, bool $decode = true): array
    {
        $cookies = [];
        foreach ($lines as $line) {
            foreach (explode(';', $line) as $pair) {
                $pair = trim($pair);
                if ($pair === '' || !str_contains($pair, '=')) {
                    continue;
                }

                [$name, $value] = explode('=', $pair, 2);
                $name = trim($name);
                if ($name === '') {
                    continue;
                }

                $value = ltrim($value);
                $cookies[$name] = $decode ? rawurldecode($value) : $value;
            }
        }

        return $cookies;
    }

    /**
     * Whether another parameter declares the key, directly or as one of its
     * `deepObject` members (`filter[age]`).
     *
     * @param list<string> $others
     */
    private static function claimedByOther(string $key, array $others): bool
    {
        foreach ($others as $other) {
            if ($key === $other || (str_starts_with($key, "{$other}[") && str_ends_with($key, ']'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the object schema can hold `$key` as a property: it is declared
     * in `properties`, matches a `patternProperties` pattern (with the regex
     * conversion opis applies), or neither `additionalProperties` nor
     * `unevaluatedProperties` is `false`. `allOf` branches all constrain the
     * same object, so every one of them must admit it.
     *
     * @param array<string, mixed> $schema
     */
    private static function admitsProperty(array $schema, string $key): bool
    {
        $schema = RecursiveSchema::unfold($schema);
        $properties = $schema['properties'] ?? null;
        $admitted = is_array($properties) && array_key_exists($key, $properties);

        $patterns = $schema['patternProperties'] ?? null;
        foreach (is_array($patterns) ? $patterns : [] as $pattern => $_) {
            if ($admitted) {
                break;
            }
            $admitted = @preg_match(Helper::patternToRegex((string) $pattern), $key) === 1;
        }

        $admitted = $admitted || (($schema['additionalProperties'] ?? true) !== false && ($schema['unevaluatedProperties'] ?? true) !== false);
        if (!$admitted) {
            return false;
        }

        $branches = $schema['allOf'] ?? null;
        foreach (is_array($branches) ? $branches : [] as $branch) {
            if (is_array($branch) && !self::admitsProperty($branch, $key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return null|'array'|'object'
     */
    private static function kind(array $schema): ?string
    {
        return TypeCoercer::isArraySchema($schema) ? 'array' : (TypeCoercer::isObjectSchema($schema) ? 'object' : null);
    }

    /**
     * @param array<string, mixed> $parameter
     */
    private static function name(array $parameter): string
    {
        $name = $parameter['name'] ?? null;

        return is_string($name) ? $name : '';
    }

    /**
     * Strip the style's prefix and split the rest into still-encoded pieces:
     * one piece for a primitive, the elements for an array, and for an
     * object either `key=value` pairs (exploded) or alternating keys and
     * values. `null` when the value does not have the declared shape, or
     * when the style leaves nothing to split.
     *
     * @param null|'array'|'object' $kind
     *
     * @return null|list<string>
     */
    private static function pieces(string $wire, ParameterStyle $serialization, ?string $kind, string $name, bool $isRawQuery): ?array
    {
        $prefix = $serialization->prefix($kind, $name);
        if (!str_starts_with($wire, $prefix)) {
            return null;
        }
        $wire = substr($wire, strlen($prefix));
        $delimiter = $serialization->delimiter($kind, $name);
        [$style, $explode] = [$serialization->style, $serialization->explode];

        if ($style === 'label' || ($style === 'matrix' && $explode && $kind !== null)) {
            // The delimiter alone tells the pieces apart.
        } elseif ($style === 'matrix') {
            // `;color` alone is the empty value; otherwise `=` must follow.
            if ($wire !== '' && !str_starts_with($wire, '=')) {
                return null;
            }
            $wire = substr($wire, 1);
        } elseif ($kind !== null && $explode && $style !== 'simple') {
            // An exploded query value arrives already split into repeated keys.
            return null;
        }

        if ($kind === null) {
            return [$wire];
        }

        if ($isRawQuery && $style === 'spaceDelimited') {
            // The space delimiter itself can only appear percent-encoded on
            // the wire: `%20` (RFC 6570 expansion) or `+` (form-urlencoding).
            // A literal plus in data stays `%2B` and is untouched by the
            // normalization.
            $wire = str_replace('%20', '+', $wire);
            $delimiter = '+';
        } elseif ($isRawQuery && $style === 'pipeDelimited') {
            // The OAS Style Examples serialize the pipeDelimited delimiter
            // percent-encoded (`blue%7Cblack%7Cbrown`) because `|` is not a
            // legal query character, but clients also send it literally.
            // Normalizing makes both split; a pipe inside a value is
            // consequently unrepresentable (undefined per OAS Appendix E).
            $wire = str_ireplace('%7C', '|', $wire);
        }

        return explode($delimiter, $wire);
    }
}
