<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Helpers;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use stdClass;

use function array_diff;
use function array_keys;
use function array_values;
use function dirname;
use function file_get_contents;
use function get_object_vars;
use function implode;
use function is_array;
use function is_file;
use function is_int;
use function is_object;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_replace;

/**
 * Validates a Gesso JSON output document against its published JSON Schema
 * in `docs/schemas/` (issue #777).
 *
 * The published schemas are open and list in `required` only what every
 * producer of that `schema_version` guarantees. Producer tests check a
 * closed copy instead: every `type: object` node with `properties` rejects
 * undeclared keys and requires every declared key, so a field the code emits
 * but the schema does not describe (or the reverse) fails CI.
 */
trait AssertsJsonDocumentSchema
{
    /**
     * Keys the current producer legitimately omits, by the schema node (a
     * JSON pointer into the schema file) that declares them.
     */
    private const array PRODUCER_OPTIONAL_KEYS = [
        'coverage' => [
            '/$defs/spec' => ['schema_branches', 'spec_digest', 'strict_required', 'strict_additional_properties', 'test_index'],
            '/$defs/endpoint' => ['spec_error'],
        ],
        'coverage-gate' => ['' => ['report']],
        'suggest' => ['' => ['extends']],
        'laravel-rules' => ['/properties/unanalysed/items' => ['form_request', 'field', 'rule', 'detail']],
        'doctor' => ['/$defs/issue' => ['pointer', 'schema_pointer']],
        // One schema describes both output forms; their own tests pin which
        // keys each form carries.
        'explain' => ['' => ['code', 'title', 'summary', 'source', 'causes', 'fix', 'do_not', 'docs_url', 'codes']],
    ];

    /**
     * @return array<string, mixed> the document, decoded as an associative array
     */
    private static function assertMatchesPublishedSchema(string $document, string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded, "{$document} output is not a JSON object");
        // An Overlay's own top level is fixed by its specification.
        $version = $decoded['schema_version'] ?? $decoded['x-gesso']['schema_version'] ?? null;
        self::assertTrue(is_int($version), "{$document} output has no integer schema_version");

        $schema = self::closedJsonDocumentSchema(
            self::publishedJsonDocumentSchema($document, $version),
            self::PRODUCER_OPTIONAL_KEYS[$document] ?? [],
        );
        self::assertSame([], self::jsonDocumentSchemaErrors($schema, $json), "{$document} output does not match {$document}.v{$version}.schema.json:\n{$json}");

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function jsonDocumentSchemaFile(string $document, int $version): string
    {
        return dirname(__DIR__, 2) . "/docs/schemas/{$document}.v{$version}.schema.json";
    }

    private static function publishedJsonDocumentSchema(string $document, int $version): stdClass
    {
        $file = self::jsonDocumentSchemaFile($document, $version);
        if (!is_file($file)) {
            self::fail("No published schema {$file}");
        }
        $schema = json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $schema);

        return $schema;
    }

    /**
     * A fresh validator per call: opis caches a parsed schema by `$id`, so a
     * shared one would keep validating against whichever variant came first.
     *
     * @return list<string>
     */
    private static function jsonDocumentSchemaErrors(stdClass $schema, string $json): array
    {
        $error = (new Validator(max_errors: 20, stop_at_first_error: false))
            ->validate(json_decode($json, false, flags: JSON_THROW_ON_ERROR), $schema)
            ->error();
        if ($error === null) {
            return [];
        }

        $errors = [];
        foreach ((new ErrorFormatter())->format($error) as $pointer => $messages) {
            $errors[] = sprintf('%s: %s', $pointer, implode('; ', (array) $messages));
        }

        return $errors;
    }

    /** @param array<string, list<string>> $optional */
    private static function closedJsonDocumentSchema(stdClass $schema, array $optional): stdClass
    {
        $copy = json_decode(json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $copy);
        self::closeJsonDocumentSchemaNode($copy, '', $optional);

        return $copy;
    }

    /** @param array<string, list<string>> $optional */
    private static function closeJsonDocumentSchemaNode(mixed $node, string $pointer, array $optional): void
    {
        if (is_object($node)) {
            if (($node->type ?? null) === 'object' && isset($node->properties) && !isset($node->additionalProperties)) {
                $node->additionalProperties = false;
                $node->required = array_values(array_diff(array_keys(get_object_vars($node->properties)), $optional[$pointer] ?? []));
            }
            foreach (get_object_vars($node) as $key => $child) {
                self::closeJsonDocumentSchemaNode($child, $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key), $optional);
            }
        } elseif (is_array($node)) {
            foreach ($node as $index => $child) {
                self::closeJsonDocumentSchemaNode($child, "{$pointer}/{$index}", $optional);
            }
        }
    }
}
