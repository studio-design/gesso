<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Request;

use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Support\ParameterContent;
use Studio\Gesso\Validation\Support\TypeCoercer;

use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function strtolower;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ParameterCollector
{
    /**
     * Per OpenAPI 3.x: "If `in` is `header` and the `name` field is `Accept`,
     * `Content-Type` or `Authorization`, the parameter definition SHALL be
     * ignored." These are controlled by content negotiation and security
     * schemes; surfacing them through parameter validation would duplicate
     * (and often disagree with) the framework's own handling.
     */
    private const RESERVED_HEADER_NAMES = ['accept', 'content-type', 'authorization'];

    /**
     * Merge path-level and operation-level parameters. Operation-level entries
     * override path-level ones with the same `name` + `in` (per OpenAPI spec).
     *
     * Malformed entries are surfaced as errors rather than silently skipped,
     * because for a contract-testing tool the absence of an error means
     * "validated and OK" — silently dropping a parameter would leave drift
     * invisible. `$ref` entries never reach this method: `OpenApiSpecLoader`
     * resolves internal refs and throws on external/circular/unresolvable ones
     * at load time.
     *
     * `$version` enables the version-specific rules ({@see self::defect()});
     * `gesso doctor` and the request validator both pass it, so they agree.
     *
     * @param array<string, mixed> $pathSpec
     * @param array<string, mixed> $operation
     */
    public static function collect(string $method, string $matchedPath, array $pathSpec, array $operation, ?OpenApiVersion $version = null): CollectionResult
    {
        $merged = [];
        $errors = [];

        foreach ([$pathSpec['parameters'] ?? [], $operation['parameters'] ?? []] as $source) {
            if (!is_array($source)) {
                continue;
            }

            foreach ($source as $param) {
                if (!is_array($param)) {
                    $errors[] = "Malformed parameter entry for {$method} {$matchedPath}: expected object, got scalar.";

                    continue;
                }

                if (!isset($param['in'], $param['name']) || !is_string($param['in']) || !is_string($param['name'])) {
                    $errors[] = "Malformed parameter entry for {$method} {$matchedPath}: 'name' and 'in' must be strings.";

                    continue;
                }

                // OAS 3.0/3.1/3.2 Parameter Object `name`: "If `in` is "header"
                // and the `name` field is "Accept", "Content-Type" or
                // "Authorization", the parameter definition SHALL be ignored."
                // Ignored means ignored: drop the entry without an error, like
                // `ResponseHeaderValidator` does for a response `Content-Type`
                // header. The `in === 'header'` guard keeps e.g.
                // `in: query, name: accept` in scope as an ordinary parameter.
                if ($param['in'] === 'header' && in_array(strtolower($param['name']), self::RESERVED_HEADER_NAMES, true)) {
                    continue;
                }

                $key = $param['in'] . ':' . $param['name'];
                $defect = self::defect($param, $version);
                if ($defect !== null) {
                    // An operation-level entry still overrides the path-level
                    // one, so a malformed override is not replaced by it.
                    unset($merged[$key]);
                    $errors[] = "Malformed parameter '{$param['in']}.{$param['name']}' for {$method} {$matchedPath}: {$defect}.";

                    continue;
                }

                $merged[$key] = $param;
            }
        }

        $queryParameters = 0;
        $queryStringParameters = 0;
        foreach ($merged as $param) {
            if ($param['in'] === 'query') {
                $queryParameters++;
            } elseif ($param['in'] === 'querystring') {
                $queryStringParameters++;
            }
        }

        if ($queryStringParameters > 1) {
            $errors[] = "OpenAPI 3.2 permits at most one 'in: querystring' parameter for {$method} {$matchedPath}.";
        }
        if ($queryStringParameters > 0 && $queryParameters > 0) {
            $errors[] = "OpenAPI 3.2 forbids mixing 'in: querystring' with 'in: query' parameters for {$method} {$matchedPath}.";
        }

        return new CollectionResult(array_values($merged), $errors);
    }

    /**
     * Why a parameter declaration is invalid, or null.
     *
     * OAS 3.2.1 §4.12.2.2: "The Cookie header prohibits unencoded commas
     * [...], therefore `"explode": false` is invalid with `"in": "cookie"`
     * (both `"style": "form"` and `"style": "cookie"`)." `explode` changes
     * only an array or an object, so a primitive is left alone. 3.0 and 3.1
     * have no such rule.
     *
     * @param array<string, mixed> $param
     */
    private static function defect(array $param, ?OpenApiVersion $version): ?string
    {
        $defect = ParameterContent::defect($param);
        if ($defect !== null || $version !== OpenApiVersion::V3_2 || $param['in'] !== 'cookie' || ($param['explode'] ?? null) !== false) {
            return $defect;
        }

        $schema = $param['schema'] ?? null;
        if (!is_array($schema) || (!TypeCoercer::isArraySchema($schema) && !TypeCoercer::isObjectSchema($schema))) {
            return null;
        }

        return "OpenAPI 3.2 forbids 'explode: false' on an array or object cookie parameter, because the Cookie header prohibits unencoded commas";
    }
}
