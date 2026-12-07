<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Request;

use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Validation\Support\HeaderNormalizer;
use Studio\Gesso\Validation\Support\NamedError;
use Studio\Gesso\Validation\Support\ParameterContent;
use Studio\Gesso\Validation\Support\ParameterStyleDeserializer;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\TypeCoercer;

use function array_filter;
use function array_values;
use function explode;
use function is_array;
use function is_string;
use function rawurldecode;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class CookieParameterValidator
{
    public function __construct(
        private readonly SchemaValidatorRunner $runner,
    ) {}

    /**
     * Validate `in: cookie` parameters declared by the matched operation (or
     * inherited from the path-level `parameters` block) against the
     * framework-parsed cookie map.
     *
     * `form` (the default) and the OpenAPI 3.2 `cookie` style are read the
     * same way: a non-exploded array or object is split on `,`, and an
     * exploded object is gathered from the cookies its schema can hold
     * ({@see ParameterStyleDeserializer}). An exploded array repeats the
     * cookie name, which a name → value map cannot carry, so only one of its
     * values reaches validation.
     *
     * OAS 3.2.1 §4.12.2.2: for `style: cookie`, "any apparent
     * percent-encoding MUST NOT be decoded". The map holds decoded values, so
     * in a 3.2 document a `style: cookie` parameter reads each cookie's raw
     * value from the `Cookie` header instead, when that value decodes to the
     * one in the map ({@see self::undecoded()}). `style: form` percent-encodes
     * (Appendix D), so its decoded value stays.
     *
     * @param list<array<string, mixed>> $parameters pre-collected merged parameters
     * @param array<array-key, mixed> $cookies caller-supplied request cookies
     * @param array<array-key, mixed> $headers caller-supplied request headers
     * @param null|string $scope names the operation in a loader-cached spec; see {@see SchemaValidatorRunner::validateNamed()}
     *
     * @return list<NamedError>
     */
    public function validate(
        string $method,
        string $matchedPath,
        array $parameters,
        array $cookies,
        array $headers,
        OpenApiVersion $version,
        ?string $jsonSchemaDialect = null,
        ?string $scope = null,
    ): array {
        $errors = [];
        $undecoded = null;

        foreach ($parameters as $param) {
            if (($param['in'] ?? null) !== 'cookie') {
                continue;
            }

            /** @var string $name */
            $name = $param['name'];
            $required = ($param['required'] ?? false) === true;

            $content = ParameterContent::of($param);
            if ($content !== null) {
                [$mediaType, $schema] = $content;
                if (!isset($cookies[$name])) {
                    if ($required) {
                        $errors[] = new NamedError($name, "[cookie.{$name}] required cookie is missing.", keyword: 'required');
                    }
                } elseif ($schema !== null && ParameterContent::isJson($mediaType)) {
                    $errors = [...$errors, ...ParameterContent::validateJson($this->runner, $name, "cookie.{$name}", $cookies[$name], $mediaType, $schema, $version, $jsonSchemaDialect, $scope)];
                }

                continue;
            }

            // Same reasoning as {@see HeaderParameterValidator}: a required
            // parameter without a schema would silently pass every request.
            if (!isset($param['schema']) || !is_array($param['schema'])) {
                if ($required) {
                    $errors[] = new NamedError($name, "[cookie.{$name}] required parameter has no schema for {$method} {$matchedPath} — cannot validate.");
                }

                continue;
            }

            /** @var array<string, mixed> $schema */
            $schema = $param['schema'];

            $values = $version === OpenApiVersion::V3_2 && ($param['style'] ?? null) === 'cookie'
                ? ($undecoded ??= self::undecoded($cookies, $headers))
                : $cookies;
            $value = $values[$name] ?? ParameterStyleDeserializer::spreadObject($name, $param, $schema, $values, $parameters);
            if ($value === null) {
                if ($required) {
                    $errors[] = new NamedError($name, "[cookie.{$name}] required cookie is missing.", keyword: 'required');
                }

                continue;
            }

            $coerced = TypeCoercer::coerce(ParameterStyleDeserializer::deserialize($value, $param, $schema), $schema);
            $errors = [...$errors, ...$this->runner->validateNamed($name, "cookie.{$name}", $schema, $coerced, $version, SchemaContext::Request, $jsonSchemaDialect, $scope)];
        }

        return $errors;
    }

    /**
     * `$cookies` with each value replaced by its raw `Cookie` header value
     * when that value decodes to it; with a repeated name, the first such
     * value. A value the header does not account for
     * (a decrypted Laravel cookie, a map that differs from the header) is
     * kept as the caller passed it.
     *
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $headers
     *
     * @return array<array-key, mixed>
     */
    private static function undecoded(array $cookies, array $headers): array
    {
        $lines = HeaderNormalizer::normalize($headers)['cookie'] ?? [];
        $lines = array_values(array_filter(is_array($lines) ? $lines : [$lines], is_string(...)));
        // One pair at a time: a repeated name keeps every candidate, and the
        // first one that decodes to the map's value wins.
        $matched = [];
        foreach ($lines as $line) {
            foreach (explode(';', $line) as $pair) {
                foreach (ParameterStyleDeserializer::parseCookieHeader([$pair], decode: false) as $name => $raw) {
                    if (!isset($matched[$name]) && isset($cookies[$name]) && $cookies[$name] === rawurldecode($raw)) {
                        $cookies[$name] = $raw;
                        $matched[$name] = true;
                    }
                }
            }
        }

        return $cookies;
    }
}
