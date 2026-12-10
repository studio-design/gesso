<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Conformance;

use const E_USER_WARNING;
use const GLOB_BRACE;
use const INF;
use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const NAN;
use const PATHINFO_FILENAME;

use Opis\JsonSchema\Exceptions\UnresolvedContentEncodingException;
use Opis\JsonSchema\Exceptions\UnresolvedContentMediaTypeException;
use Opis\JsonSchema\Exceptions\UnresolvedReferenceException;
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
use ValueError;

use function array_is_list;
use function array_key_exists;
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
use function str_contains;

/**
 * Doctor reports a schema as unparsable when {@see UnparsableSchemaScreen}
 * marks it and {@see SchemaValidatorRunner::compile()} throws; runtime
 * validation fails every body that reaches a subschema opis cannot parse.
 * This checks the two agree, on the JSON Schema Test Suite, on every schema
 * of the fixture specs, and on a grid of each keyword opis parses (read from
 * opis' drafts, so a keyword a new opis release parses is probed without
 * editing this test) holding values of every JSON shape, beside sibling
 * keywords, two levels down, under every OpenAPI version and JSON Schema
 * dialect Gesso converts to:
 *
 * - compile() throws ⇒ the screen marks the schema;
 * - compile() passes ⇒ validating sample instances throws nothing opis
 *   could have reported when parsing.
 */
final class UnparsableSchemaScreenTest extends TestCase
{
    /** Keywords opis reads beside its keyword parsers, or Gesso turns off. */
    private const EXTRA_KEYWORDS = [
        'minContains', 'maxContains', 'then', 'else', '$id', '$schema', '$anchor', '$defs', 'definitions', '$comment',
        '$dynamicRef', '$dynamicAnchor', '$recursiveRef', '$recursiveAnchor', '$vocabulary', 'nullable', 'examples',
        '$filters', '$slots', '$inject', '$pragma', '$map', '$globals', '$vars', 'x-ext',
    ];

    /**
     * Thrown only while validating, never while parsing, so doctor cannot see
     * them: references (the spec loader inlines every `$ref` before this
     * point), an unknown content encoding or media type, and opis' `ValueError`
     * from `idn-hostname` on an empty string, which depends on the data.
     */
    private const VALIDATION_ONLY = [UnresolvedReferenceException::class, UnresolvedContentEncodingException::class, UnresolvedContentMediaTypeException::class, ValueError::class];

    private const ID = 'https://example.test/s';
    private int $checked = 0;
    private int $throwing = 0;

    /** @var list<string> */
    private array $missed = [];

    protected function tearDown(): void
    {
        SchemaValidatorRunner::clearShared();
        parent::tearDown();
    }

    #[Test]
    public function doctor_reports_every_schema_runtime_validation_cannot_parse(): void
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

        $this->assertSame([], array_slice($this->missed, 0, 20), sprintf('%d of %d checked schemas disagree with opis.', count($this->missed), $this->checked));
        // The corpus must keep exercising both sides of the screen.
        $this->assertGreaterThan(50_000, $this->checked);
        $this->assertGreaterThan(20_000, $this->throwing);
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

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function nestIn(array $schema, int $depth): array
    {
        return $depth === 0 ? $schema : ['type' => 'object', 'properties' => ['p' => self::nestIn($schema, $depth - 1)]];
    }

    /** @return list<mixed> */
    private static function instances(): array
    {
        return [null, 1, 1.5, 's', '', [], [1, 'a'], new stdClass(), (object) ['a' => 1, 'p' => 1, 'x' => 'y'], true];
    }

    /**
     * Each instance placed where a schema `$depth` levels under `p` reads it.
     *
     * @param list<mixed> $instances
     *
     * @return list<mixed>
     */
    private static function reaching(array $instances, int $depth): array
    {
        $placed = [];
        foreach ($instances as $instance) {
            for ($i = 0; $i < $depth; $i++) {
                $instance = (object) ['p' => $instance];
            }
            $placed[] = $instance;
        }

        return $placed;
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
     * @param list<mixed> $instances
     */
    private function check(array $schema, OpenApiVersion $version, string $label, array $instances, ?DiscriminatorContext $discriminator = null, ?string $dialect = null): void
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
        } catch (Throwable) {
            $this->throwing++;
            if (!UnparsableSchemaScreen::mayFail($converted)) {
                $this->missed[] = 'screen let through ' . $label . ' ' . json_encode($converted, JSON_PARTIAL_OUTPUT_ON_ERROR);
            }

            return;
        }

        // A loaded spec has its references inlined; a corpus schema that
        // keeps one may recurse without bound once validated.
        $encoded = (string) json_encode($converted, JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (str_contains($encoded, '"$ref"') || str_contains($encoded, '"$dynamicRef"') || str_contains($encoded, '"$recursiveRef"')) {
            return;
        }
        foreach ($instances as $instance) {
            try {
                (new SchemaValidatorRunner(1))->validateStructured(ObjectConverter::convert($converted), ObjectConverter::convert($instance));
            } catch (Throwable $exception) {
                if (!in_array($exception::class, self::VALIDATION_ONLY, true)) {
                    $this->missed[] = sprintf('compile() passed but validating %s threw %s for %s %s', json_encode($instance, JSON_PARTIAL_OUTPUT_ON_ERROR), $exception::class, $label, json_encode($converted, JSON_PARTIAL_OUTPUT_ON_ERROR));
                }

                return;
            }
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
                    $instances = [];
                    foreach (is_array($group['tests'] ?? null) ? $group['tests'] : [] as $case) {
                        if (is_array($case) && array_key_exists('data', $case)) {
                            $instances[] = $case['data'];
                        }
                    }
                    foreach ([OpenApiVersion::V3_0, OpenApiVersion::V3_1] as $version) {
                        /** @var array<string, mixed> $schema */
                        $this->check($schema, $version, $suite . '/' . basename($file), $instances);
                    }
                }
            }
        }
    }

    private function fixtureSpecs(): void
    {
        $dir = __DIR__ . '/../../fixtures/specs';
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
                $this->check($schema, $version, basename($file), self::instances(), $discriminator, $dialect);
            }
        }
    }

    /**
     * Each keyword, holding each probe value: beside each sibling at the root
     * under OpenAPI 3.0 and 3.1, and alone at the root and one and two levels
     * down under every version and dialect.
     */
    private function grid(): void
    {
        $id = ['$id' => self::ID];
        $probes = [
            null, true, false, 0, -1, 2, 1.5, 1.0, -0.5, INF, NAN, '', 'x', 'string', 'integer', '(', 'a\Z', '^a$',
            [], [1], ['a'], ['a', 'a'], ['string', 'bogus'], ['string', 'null'], [true], [false], [true, true], [['type' => 'string']], [[]], [[1]],
            new stdClass(), ['type' => 'string'], ['type' => 'bogus'], ['a' => 'b'], ['a' => ['b']], ['a' => ['type' => 'integer']], ['a' => 1], ['(' => ['type' => 'string']],
            ['$data' => '/x'], ['a' => (object) []], ['a' => true],
            // Identifiers in data: opis registers them wherever they sit.
            $id, ['$anchor' => 'a1'], [$id], ['a' => $id], ['$id' => 'relative'],
            // A bound opis cannot read, one level down.
            ['type' => 'number', 'maximum' => INF], ['a' => ['maximum' => INF]], [['maximum' => INF]],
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
            // The same identifiers elsewhere in the schema, so a probe repeats them.
            ['x-ids' => [$id, ['$anchor' => 'a1'], ['$id' => 'relative']]],
        ];
        $pipelines = [
            [OpenApiVersion::V3_0, null],
            [OpenApiVersion::V3_1, null],
            [OpenApiVersion::V3_2, null],
            [OpenApiVersion::V3_1, 'http://json-schema.org/draft-06/schema#'],
            [OpenApiVersion::V3_1, OpenApiSchemaDialect::DRAFT_07],
            [OpenApiVersion::V3_2, 'https://json-schema.org/draft/2019-09/schema'],
        ];
        $instances = self::instances();
        foreach (self::keywords() as $keyword) {
            foreach ($probes as $probe) {
                foreach ($siblings as $sibling) {
                    foreach ([OpenApiVersion::V3_0, OpenApiVersion::V3_1] as $version) {
                        $this->check([$keyword => $probe] + $sibling, $version, sprintf('%s %s=%s', $version->value, $keyword, json_encode($probe, JSON_PARTIAL_OUTPUT_ON_ERROR)), $instances);
                    }
                }
                foreach ($pipelines as [$version, $dialect]) {
                    foreach ([1, 2] as $depth) {
                        $label = sprintf('%s %s depth %d %s=%s', $version->value, $dialect ?? '', $depth, $keyword, json_encode($probe, JSON_PARTIAL_OUTPUT_ON_ERROR));
                        $this->check(self::nestIn([$keyword => $probe] + $siblings[9], $depth), $version, $label, self::reaching($instances, $depth), dialect: $dialect);
                    }
                    $this->check([$keyword => $probe], $version, sprintf('%s %s %s=%s', $version->value, $dialect ?? '', $keyword, json_encode($probe, JSON_PARTIAL_OUTPUT_ON_ERROR)), $instances, dialect: $dialect);
                }
            }
        }
    }
}
