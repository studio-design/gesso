<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Conformance;

use const E_USER_WARNING;
use const GLOB_BRACE;
use const INF;
use const PATHINFO_FILENAME;

use Opis\JsonSchema\Parsers\Drafts\Draft06;
use Opis\JsonSchema\Parsers\Drafts\Draft07;
use Opis\JsonSchema\Parsers\Drafts\Draft201909;
use Opis\JsonSchema\Parsers\Drafts\Draft202012;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use Studio\Gesso\Internal\SpecDocumentDecoder;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\UnparsableSchemaScreen;
use Throwable;

use function array_is_list;
use function array_slice;
use function array_unique;
use function basename;
use function count;
use function file_get_contents;
use function glob;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function json_encode;
use function pathinfo;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;

/**
 * Doctor compiles only the schemas {@see UnparsableSchemaScreen} marks, so a
 * schema the screen lets through must never make
 * {@see SchemaValidatorRunner::compile()} throw. This checks that against
 * compile() itself, on the JSON Schema Test Suite, on every schema of the
 * fixture specs, and on a grid of each keyword opis parses (read from opis'
 * drafts, so a keyword a new opis release parses is probed without editing
 * this test) holding values of every JSON shape.
 */
final class UnparsableSchemaScreenTest extends TestCase
{
    /** Keywords opis reads beside its keyword parsers, or Gesso turns off. */
    private const EXTRA_KEYWORDS = [
        'minContains', 'maxContains', 'then', 'else', '$id', '$schema', '$anchor', '$defs', 'definitions', '$comment',
        '$dynamicRef', '$dynamicAnchor', '$recursiveRef', '$recursiveAnchor', '$vocabulary', 'nullable', 'examples',
        '$filters', '$slots', '$inject', '$pragma', '$map', '$globals', '$vars',
    ];
    private int $checked = 0;
    private int $throwing = 0;

    /** @var list<string> */
    private array $missed = [];

    #[Test]
    public function the_screen_marks_every_schema_opis_cannot_parse(): void
    {
        set_error_handler(static fn(): bool => true, E_USER_WARNING);

        try {
            $this->suite();
            $this->fixtureSpecs();
            $this->grid();
        } finally {
            restore_error_handler();
            OpenApiSchemaConverter::resetWarningStateForTesting();
            OpenApiSpecLoader::reset();
        }

        $this->assertSame([], array_slice($this->missed, 0, 20), sprintf('%d of %d schemas opis cannot parse pass the screen.', count($this->missed), $this->throwing));
        // The corpus must keep exercising both sides of the screen.
        $this->assertGreaterThan(30_000, $this->checked);
        $this->assertGreaterThan(10_000, $this->throwing);
    }

    /**
     * @param array<mixed> $node
     *
     * @return iterable<array<string, mixed>>
     */
    private static function schemaNodes(array $node, ?string $parentKey): iterable
    {
        if ($parentKey === 'schema' || $parentKey === 'itemSchema') {
            /** @var array<string, mixed> $node */
            yield $node;

            return;
        }
        foreach ($node as $key => $value) {
            if (!is_array($value) || $key === 'example' || $key === 'examples') {
                continue;
            }
            if ($key === 'schemas') {
                foreach ($value as $schema) {
                    if (is_array($schema)) {
                        /** @var array<string, mixed> $schema */
                        yield $schema;
                    }
                }

                continue;
            }
            yield from self::schemaNodes($value, is_string($key) ? $key : null);
        }
    }

    /** @return list<string> */
    private static function keywords(): array
    {
        $keywords = self::EXTRA_KEYWORDS;
        foreach ([new Draft06(), new Draft07(), new Draft201909(), new Draft202012()] as $draft) {
            foreach ($draft->keywords() as $parser) {
                $keyword = (new ReflectionProperty($parser, 'keyword'))->getValue($parser);
                if (is_string($keyword) && !in_array($keyword, $keywords, true)) {
                    $keywords[] = $keyword;
                }
            }
        }

        return array_unique($keywords);
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function check(array $schema, OpenApiVersion $version, string $label, ?DiscriminatorContext $discriminator = null, ?string $dialect = null): void
    {
        try {
            $converted = OpenApiSchemaConverter::convert($schema, $version, discriminator: $discriminator, jsonSchemaDialect: $dialect);
        } catch (Throwable) {
            return;
        }
        $object = ObjectConverter::convert($converted);
        if (!is_object($object)) {
            return;
        }
        $this->checked++;

        try {
            // A runner of its own: one remembers what it compiled.
            (new SchemaValidatorRunner(1))->compile($object);

            return;
        } catch (Throwable) {
            $this->throwing++;
        }
        if (!UnparsableSchemaScreen::mayFail($converted)) {
            $this->missed[] = $label . ' ' . json_encode($converted);
        }
    }

    private function suite(): void
    {
        $root = __DIR__ . '/../../../vendor/json-schema-org/json-schema-test-suite/tests';
        $this->assertDirectoryExists($root, 'Run `composer install` to fetch the pinned JSON Schema Test Suite.');
        foreach (['draft6', 'draft7', 'draft2019-09', 'draft2020-12'] as $suite) {
            foreach ([...glob("{$root}/{$suite}/*.json") ?: [], ...glob("{$root}/{$suite}/optional/*.json") ?: [], ...glob("{$root}/{$suite}/optional/format/*.json") ?: []] as $file) {
                // The decoder keeps `{}` apart from `[]` as the spec loader does; it wants an object root.
                $groups = SpecDocumentDecoder::decodeJson('{"g":' . file_get_contents($file) . '}', $file)['g'];
                foreach (is_array($groups) ? $groups : [] as $group) {
                    $schema = is_array($group) ? ($group['schema'] ?? null) : null;
                    if (!is_array($schema) || array_is_list($schema)) {
                        continue;
                    }
                    foreach ([OpenApiVersion::V3_0, OpenApiVersion::V3_1] as $version) {
                        /** @var array<string, mixed> $schema */
                        $this->check($schema, $version, $suite . '/' . basename($file));
                    }
                }
            }
        }
    }

    private function fixtureSpecs(): void
    {
        $dir = __DIR__ . '/../../fixtures/specs';
        OpenApiSpecLoader::configure($dir);
        foreach (glob($dir . '/*.{json,yaml,yml}', GLOB_BRACE) ?: [] as $file) {
            OpenApiSpecLoader::reset();
            OpenApiSpecLoader::configure($dir);

            try {
                $spec = OpenApiSpecLoader::load(pathinfo($file, PATHINFO_FILENAME));
                $version = OpenApiVersion::fromSpec($spec);
                $dialect = OpenApiSchemaDialect::fromSpec($spec, $version);
            } catch (Throwable) {
                continue;
            }
            $discriminator = new DiscriminatorContext($spec, true);
            foreach (self::schemaNodes($spec, null) as $schema) {
                $this->check($schema, $version, basename($file), $discriminator, $dialect);
            }
        }
    }

    /**
     * Each keyword, holding each probe value, beside each sibling, at the
     * root and one level down, under both conversion pipelines.
     */
    private function grid(): void
    {
        $object = static fn(array $members): stdClass => (object) $members;
        $probes = [
            null, true, false, 0, -1, 2, 1.5, 1.0, -0.5, INF, '', 'x', 'string', 'integer', '(', 'a\Z', '^a$',
            [], [1], ['a'], ['a', 'a'], ['string', 'bogus'], ['string', 'null'], [true], [false], [true, true], [['type' => 'string']], [[]], [[1]],
            new stdClass(), ['type' => 'string'], ['type' => 'bogus'], ['a' => 'b'], ['a' => ['b']], ['a' => ['type' => 'integer']], ['a' => 1], ['(' => ['type' => 'string']],
            ['$data' => '/x'], ['a' => $object([])], ['a' => true],
        ];
        $siblings = [
            [],
            ['type' => 'string'],
            ['type' => 'integer'],
            ['enum' => [1, 'a']],
            ['const' => 1],
            ['contains' => ['type' => 'integer'], 'minContains' => 2],
            ['items' => [['type' => 'integer']]],
            ['if' => ['type' => 'string']],
            ['minimum' => 1],
        ];
        foreach (self::keywords() as $keyword) {
            foreach ($probes as $probe) {
                foreach ($siblings as $sibling) {
                    $schema = [$keyword => $probe] + $sibling;
                    foreach ([OpenApiVersion::V3_0, OpenApiVersion::V3_1] as $version) {
                        $label = sprintf('%s %s=%s', $version->value, $keyword, json_encode($probe));
                        $this->check($schema, $version, $label);
                        $this->check(['type' => 'object', 'properties' => ['p' => $schema]], $version, 'nested ' . $label);
                    }
                }
            }
        }
    }
}
