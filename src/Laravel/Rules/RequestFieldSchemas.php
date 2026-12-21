<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\Rules;

use Studio\Gesso\Internal\RuleParity\SchemaFieldLookup;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Request\ParameterCollector;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;

use function array_key_last;
use function array_values;
use function in_array;
use function is_array;
use function preg_match_all;
use function str_contains;
use function strpos;
use function substr;

/**
 * Where an operation documents the input a FormRequest reads: the query on
 * GET and HEAD, otherwise the body first and then the query, the way
 * `Request::all()` merges them.
 *
 * @internal Part of `gesso:rules`; not a public contract.
 *
 * @phpstan-import-type Lookup from SchemaFieldLookup
 */
final readonly class RequestFieldSchemas
{
    private const FORM_TYPES = ['application/x-www-form-urlencoded', 'multipart/form-data'];

    /**
     * @param ?array<string, mixed> $body null when the method carries no body or its schema cannot be read
     * @param ?array<string, mixed> $query null when a 3.2 `in: querystring` parameter describes it, or a parameter is malformed
     * @param list<string> $defects the malformed parameters
     */
    private function __construct(
        public bool $documentsInput,
        private bool $readsBody,
        private ?array $body,
        private ?array $query,
        public array $defects,
    ) {}

    /**
     * @param array<string, mixed> $pathItem
     * @param array<string, mixed> $operation
     */
    public static function of(string $method, string $path, array $pathItem, array $operation, OpenApiVersion $version): self
    {
        $query = self::closedObject();
        $documentsQuery = false;
        $collected = ParameterCollector::collect($method, $path, $pathItem, $operation, $version);
        foreach ($collected->parameters as $parameter) {
            if ($parameter['in'] === 'querystring') {
                $query = null;
                $documentsQuery = true;

                break;
            }
            if ($parameter['in'] === 'query') {
                $documentsQuery = true;
                self::declare($query, self::segments((string) $parameter['name']), $parameter['schema'] ?? true, ($parameter['required'] ?? false) === true);
            }
        }
        $readsBody = !in_array($method, ['GET', 'HEAD'], true);

        return new self(
            $documentsQuery || ($readsBody && isset($operation['requestBody'])),
            $readsBody,
            $readsBody ? self::bodySchema($operation['requestBody'] ?? null) : null,
            $collected->specErrors === [] ? $query : null,
            array_values($collected->specErrors),
        );
    }

    /**
     * Null when the place the field belongs to has no schema to read.
     *
     * @return null|array{location: 'body'|'query', lookup: Lookup}
     */
    public function find(string $field): ?array
    {
        $query = $this->query === null ? null : ['location' => 'query', 'lookup' => SchemaFieldLookup::find($this->query, $field)];
        if (!$this->readsBody) {
            return $query;
        }
        $body = $this->body === null ? null : ['location' => 'body', 'lookup' => SchemaFieldLookup::find($this->body, $field)];
        if ($body !== null && $body['lookup']['schema'] !== null) {
            return $body;
        }
        if ($query === null) {
            // Absent from the body, the field may be in the query nobody can read.
            return $body !== null && $body['lookup']['stop'] !== null ? $body : null;
        }
        // The body wins over the query, so one that may hold the field settles it. A
        // free-form body does not name the field; a query parameter that does is meant.
        if ($body !== null && !in_array($body['lookup']['stop'], [null, 'not_compared'], true)) {
            return $body;
        }
        $documentedInQuery = $query['lookup']['schema'] !== null || $query['lookup']['stop'] !== null;

        return $documentedInQuery ? $query : $body;
    }

    /** @return ?array<string, mixed> */
    private static function bodySchema(mixed $requestBody): ?array
    {
        if ($requestBody === null) {
            // The operation documents no body, so it documents none of its fields.
            return self::closedObject();
        }
        $content = is_array($requestBody) && is_array($requestBody['content'] ?? null) ? $requestBody['content'] : [];
        $key = ContentTypeMatcher::findJsonContentType($content);
        foreach (self::FORM_TYPES as $type) {
            $key ??= ContentTypeMatcher::findContentTypeKey($type, $content);
        }
        $schema = $key !== null && is_array($content[$key]) ? ($content[$key]['schema'] ?? null) : null;

        return is_array($schema) && $schema !== [] ? $schema : null;
    }

    /** @return array<string, mixed> */
    private static function closedObject(): array
    {
        return ['type' => 'object', 'additionalProperties' => false];
    }

    /**
     * `filter[status]` is `filter.status` and `ids[]` is `ids` once PHP has parsed the query.
     *
     * @return non-empty-list<string>
     */
    private static function segments(string $name): array
    {
        if (!str_contains($name, '[')) {
            return [$name];
        }
        preg_match_all('/\[([^\]]*)\]/', $name, $matches);
        $segments = [substr($name, 0, (int) strpos($name, '[')), ...$matches[1]];
        if ($segments[array_key_last($segments)] === '') {
            unset($segments[array_key_last($segments)]);
        }

        return $segments === [] ? [$name] : $segments;
    }

    /**
     * @param array<string, mixed> $node
     * @param list<string> $segments
     */
    private static function declare(array &$node, array $segments, mixed $schema, bool $required): void
    {
        $name = $segments[0];
        unset($segments[0]);
        if ($name === '') {
            $node = ['type' => 'array', 'items' => is_array($node['items'] ?? null) ? $node['items'] : self::closedObject()];
            $child = &$node['items'];
        } else {
            if (($node['type'] ?? null) !== 'object') {
                $node = self::closedObject();
            }
            if ($segments === [] && $required) {
                $node['required'][] = $name;
            }
            $child = &$node['properties'][$name];
        }
        if ($segments === []) {
            $child = $schema;

            return;
        }
        if (!is_array($child)) {
            $child = self::closedObject();
        }
        self::declare($child, [...$segments], $schema, $required);
    }
}
