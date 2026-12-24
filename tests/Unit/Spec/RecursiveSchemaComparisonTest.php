<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use const E_USER_WARNING;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use Closure;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use stdClass;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

use function array_key_first;
use function array_keys;
use function array_map;
use function bin2hex;
use function count;
use function file_put_contents;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function preg_replace;
use function random_bytes;
use function restore_error_handler;
use function serialize;
use function set_error_handler;
use function str_contains;
use function str_starts_with;
use function substr_count;
use function sys_get_temp_dir;
use function unserialize;

/**
 * Seeded random recursive schemas, judged twice: by Gesso, and by something
 * that knows nothing about how Gesso handles recursion (opis reading the
 * original document; the same document written out to a fixed depth).
 *
 * Each comparison also runs against a converted schema damaged on purpose, so
 * it is shown to notice the mistakes it is there for.
 */
final class RecursiveSchemaComparisonTest extends TestCase
{
    use RemovesDirectories;

    private const NAMES = ['A', 'B', 'C', 'D', 'E'];
    private const DEFINITION = 'gesso:///schema#/$defs/';
    private Randomizer $random;
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gesso-comparison-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        // Random discriminators and formats warn; the verdicts are what counts.
        set_error_handler(static fn(): bool => true, E_USER_WARNING);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        OpenApiSpecLoader::reset();
        $this->removeDir($this->dir);
    }

    /** @return iterable<string, array{Closure(array<array-key, mixed>): array<array-key, mixed>}> */
    public static function provideThe_comparison_notices_a_damaged_schemaCases(): iterable
    {
        // `A_2` is `A` with the keywords beside a reference to it.
        yield 'keywords beside a reference lost' => [self::damageProperties(static fn(string $reference): string => (string) preg_replace('/_\d+$/', '', $reference))];
        yield 'every property pointed at one definition' => [static fn(array $schema): array => self::damageProperties(static fn(): string => self::DEFINITION . array_key_first($schema['$defs'] ?? []))($schema)];
        yield 'required dropped from the definitions' => [static function (array $schema): array {
            foreach (array_keys($schema['$defs'] ?? []) as $name) {
                $schema['$defs'][$name] = self::damage(static function (array $node): array {
                    unset($node['required']);

                    return $node;
                })($schema['$defs'][$name]);
            }

            return $schema;
        }];
    }

    #[Test]
    public function verdicts_equal_opis_reading_the_document_itself(): void
    {
        $this->assertGreaterThan(5000, $this->compareWithOpis(static fn(array $schema): array => $schema, fail: true));
    }

    /** @param Closure(array<array-key, mixed>): array<array-key, mixed> $damage */
    #[Test]
    #[DataProvider('provideThe_comparison_notices_a_damaged_schemaCases')]
    public function the_comparison_with_opis_notices_a_damaged_schema(Closure $damage): void
    {
        $this->assertGreaterThan(0, $this->compareWithOpis($damage, fail: false));
    }

    #[Test]
    public function verdicts_equal_the_unfolded_document(): void
    {
        $this->assertGreaterThan(5000, $this->compareWithUnfolding(null));
    }

    /** @param Closure(array<array-key, mixed>): array<array-key, mixed> $damage */
    #[Test]
    #[DataProvider('provideThe_comparison_notices_a_damaged_schemaCases')]
    public function the_comparison_with_the_unfolding_notices_a_damaged_schema(Closure $damage): void
    {
        $this->assertGreaterThan(0, $this->compareWithUnfolding($damage));
    }

    /**
     * Only what properties refer to: a reference applied to the same value
     * could then go round for ever.
     *
     * @param Closure(string): string $damage
     *
     * @return Closure(array<array-key, mixed>): array<array-key, mixed>
     */
    private static function damageProperties(Closure $damage): Closure
    {
        return self::damage(static function (array $node) use ($damage): array {
            foreach (is_array($node['properties'] ?? null) ? $node['properties'] : [] as $name => $property) {
                if (str_starts_with((string) ($property['$ref'] ?? ''), self::DEFINITION)) {
                    $node['properties'][$name]['$ref'] = $damage($property['$ref']);
                }
            }

            return $node;
        });
    }

    /**
     * @param Closure(array<array-key, mixed>): array<array-key, mixed> $edit
     *
     * @return Closure(array<array-key, mixed>): array<array-key, mixed>
     */
    private static function damage(Closure $edit): Closure
    {
        $walk = static function (array $node) use (&$walk, $edit): array {
            foreach ($node as $key => $child) {
                if (is_array($child)) {
                    $node[$key] = $walk($child);
                }
            }

            return $edit($node);
        };

        return $walk;
    }

    private static function verdict(string $spec, SchemaContext $side, mixed $value): bool
    {
        $body = DecodedBody::present(unserialize(serialize($value)));

        return $side === SchemaContext::Request
            ? (new OpenApiRequestValidator())->validate($spec, 'POST', '/n', [], [], $body, 'application/json')->isValid()
            : (new OpenApiResponseValidator())->validate($spec, 'POST', '/n', 200, $body, 'application/json')->isValid();
    }

    /**
     * What the validator does for a body, with the converted schema edited in
     * between.
     *
     * @param array<string, mixed> $spec
     * @param Closure(array<array-key, mixed>): array<array-key, mixed> $damage
     */
    private static function damagedVerdict(array $spec, SchemaContext $side, mixed $value, Closure $damage): bool
    {
        $operation = $spec['paths']['/n']['post'];
        $holder = $side === SchemaContext::Request ? $operation['requestBody'] : $operation['responses']['200'];
        $version = OpenApiVersion::fromSpec($spec);
        $converted = OpenApiSchemaConverter::convert($holder['content']['application/json']['schema'], $version, $side, new DiscriminatorContext($spec, true), OpenApiSchemaDialect::fromSpec($spec, $version));

        return (new SchemaValidatorRunner(1))->validateStructured(ObjectConverter::convert($damage($converted)), ObjectConverter::convert(unserialize(serialize($value)))) === [];
    }

    /** @param array<string, array<string, mixed>> $schemas */
    private static function operations(string $version, array $schemas, string $root, bool $shared): string
    {
        $content = ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $root]]]];
        $components = ['schemas' => $schemas];
        if ($shared) {
            $components['requestBodies'] = ['R' => $content];
            $components['responses'] = ['R' => ['description' => 'ok'] + $content];
        }
        $operation = [
            'requestBody' => $shared ? ['$ref' => '#/components/requestBodies/R'] : $content,
            'responses' => ['200' => $shared ? ['$ref' => '#/components/responses/R'] : ['description' => 'ok'] + $content],
        ];

        return (string) json_encode(['openapi' => $version, 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/n' => ['post' => $operation]], 'components' => $components], JSON_THROW_ON_ERROR);
    }

    /** A schema of level `$level` refers to level `$level + 1`; past `$depth` there is none. */
    private static function unfolded(mixed $node, int $level, int $depth): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (isset($node['$ref']) && is_string($node['$ref'])) {
            if ($level >= $depth) {
                return new stdClass();
            }
            $node['$ref'] .= '__' . ($level + 1);
        }
        if (isset($node['discriminator'])) {
            if ($level >= $depth) {
                unset($node['discriminator']);
            } else {
                $node['discriminator']['mapping'] = array_map(static fn(string $target): string => $target . '__' . ($level + 1), $node['discriminator']['mapping']);
            }
        }
        foreach ($node as $key => $child) {
            if ($key !== 'discriminator' && $key !== 'enum' && $key !== 'required') {
                $node[$key] = self::unfolded($child, $level, $depth);
            }
        }

        return $node;
    }

    /**
     * @param Closure(array<array-key, mixed>): array<array-key, mixed> $damage
     *
     * @return int the checks made, or with `fail: false` the mismatches found
     */
    private function compareWithOpis(Closure $damage, bool $fail): int
    {
        $validator = static fn(): Validator => new Validator(new SchemaLoader(SchemaValidatorRunner::newParser(), new SchemaResolver(), true), 1, true);
        $checks = 0;
        foreach ([101, 102] as $seed) {
            $this->random = new Randomizer(new Mt19937($seed));
            for ($graph = 0; $graph < 400; $graph++) {
                $schemas = [];
                foreach (self::NAMES as $name) {
                    // `$defs/i` of every component: references to a nested
                    // pointer, whose last segments are all equal.
                    $schemas[$name] = $this->graph(2);
                    $schemas[$name]['$defs'] = ['i' => $this->graph(1)];
                }
                $document = ['openapi' => '3.1.0', 'components' => ['schemas' => $schemas]];

                try {
                    $resolved = OpenApiRefResolver::resolve($document);
                } catch (InvalidOpenApiSpecException $e) {
                    $this->assertSame(InvalidOpenApiSpecReason::CircularRef, $e->reason);

                    continue;
                }

                foreach (self::NAMES as $name) {
                    $converted = OpenApiSchemaConverter::convert($resolved['components']['schemas'][$name], OpenApiVersion::V3_1, SchemaContext::Response);
                    if (!isset($converted['$defs'])) {
                        continue;
                    }
                    $mine = ObjectConverter::convert($damage($converted));
                    $theirs = json_decode((string) json_encode(['$schema' => 'https://json-schema.org/draft/2020-12/schema'] + $document + ['$ref' => '#/components/schemas/' . $name]));
                    [$gesso, $opis] = [$validator(), $validator()];
                    for ($i = 0; $i < 6; $i++) {
                        $value = $this->value(4);
                        $expected = $opis->validate($value, $theirs)->isValid();
                        $actual = $gesso->validate($value, $mine)->isValid();
                        $checks++;
                        if (!$fail && $actual !== $expected) {
                            return 1;
                        }
                        if ($actual !== $expected) {
                            $this->fail("seed {$seed}, component {$name}, value " . json_encode($value) . ', opis says ' . json_encode($expected) . "\n" . json_encode($schemas, JSON_UNESCAPED_SLASHES));
                        }
                    }
                }
            }
        }

        return $fail ? $checks : 0;
    }

    /**
     * @param null|Closure(array<array-key, mixed>): array<array-key, mixed> $damage
     *
     * @return int the checks made, or with `$damage` the mismatches found
     */
    private function compareWithUnfolding(?Closure $damage): int
    {
        $names = ['A', 'B'];
        // A value nests once, and before each level at most one reference per
        // component applies to the same value: deeper is never reached.
        $depth = 2 * count($names);
        $checks = 0;
        foreach (['3.0.3' => 7, '3.1.0' => 8] as $version => $seed) {
            $this->random = new Randomizer(new Mt19937($seed));
            // Bounded, so that refusing every document fails instead of hanging.
            for ($graph = 0, $drawn = 0; $graph < 150 && $drawn < 3000; $drawn++) {
                $schemas = [];
                foreach ($names as $name) {
                    $schemas[$name] = $this->operationGraph(2, $version === '3.0.3');
                }
                // Too many references and the unfolding does not fit in memory.
                $encoded = (string) json_encode($schemas);
                if (substr_count($encoded, '$ref') + 2 * substr_count($encoded, 'mapping') > 4) {
                    continue;
                }
                $flat = [];
                for ($level = 0; $level <= $depth; $level++) {
                    foreach ($schemas as $name => $schema) {
                        $flat[$name . '__' . $level] = self::unfolded($schema, $level, $depth);
                    }
                }
                // Every second document reaches them through components.
                $shared = $graph % 2 === 1;
                file_put_contents($this->dir . '/recursive.json', self::operations($version, $schemas, 'A', $shared));
                file_put_contents($this->dir . '/unfolded.json', self::operations($version, $flat, 'A__0', $shared));
                OpenApiSpecLoader::reset();
                OpenApiSpecLoader::configure($this->dir);

                try {
                    $spec = OpenApiSpecLoader::load('recursive');
                } catch (InvalidOpenApiSpecException $e) {
                    $this->assertSame(InvalidOpenApiSpecReason::CircularRef, $e->reason);

                    continue;
                }
                if (!str_contains(serialize($spec['components']), 'RecursiveSchema')) {
                    continue;
                }
                $graph++;

                for ($i = 0; $i < 10; $i++) {
                    $value = $this->value(1);
                    foreach ([SchemaContext::Request, SchemaContext::Response] as $side) {
                        $expected = self::verdict('unfolded', $side, $value);
                        $actual = $damage === null
                            ? self::verdict('recursive', $side, $value)
                            : self::damagedVerdict($spec, $side, $value, $damage);
                        $checks++;
                        if ($actual === $expected) {
                            continue;
                        }
                        if ($damage !== null) {
                            return 1;
                        }
                        $this->fail("seed {$seed}, OpenAPI {$version}, {$side->name}, value " . json_encode($value) . ', unfolded says ' . json_encode($expected) . "\n" . json_encode($schemas, JSON_UNESCAPED_SLASHES));
                    }
                }
            }
        }

        return $damage === null ? $checks : 0;
    }

    /** @phpstan-impure */
    private function chance(int $of10): bool
    {
        return $this->random->getInt(0, 9) < $of10;
    }

    /**
     * @template T
     *
     * @param list<T> $options
     *
     * @return T
     */
    private function pick(array $options): mixed
    {
        return $options[$this->random->getInt(0, count($options) - 1)];
    }

    /** @return array<string, mixed> a JSON Schema 2020-12 schema over {@see self::NAMES} */
    private function graph(int $depth): array
    {
        $ref = fn(): array => ['$ref' => '#/components/schemas/' . $this->pick(self::NAMES) . ($this->chance(2) ? '/$defs/i' : '')];
        if ($depth <= 0 || $this->chance(2)) {
            return $this->chance(7) ? $ref() : $this->pick([['type' => 'integer'], ['type' => 'string'], ['type' => 'null'], ['enum' => [1, 'a', null]]]);
        }

        return match ($this->random->getInt(0, 9)) {
            0, 1, 2 => $this->objectGraph(fn(): array => $this->graph($depth - 1), $ref)
                + ($this->chance(2) ? ['unevaluatedProperties' => false] : []),
            3 => ['type' => 'array', 'items' => $this->graph($depth - 1)] + ($this->chance(3) ? ['maxItems' => 2] : []),
            4 => ['allOf' => [$this->graph($depth - 1), $this->graph($depth - 1)]] + ($this->chance(3) ? ['unevaluatedProperties' => false] : []),
            5 => ['anyOf' => [$this->graph($depth - 1), $this->graph($depth - 1)]],
            6 => ['oneOf' => [$this->graph($depth - 1), ['type' => 'string']]],
            default => $ref() + ['required' => ['p']] + ($this->chance(5) ? ['properties' => ['q' => $this->graph($depth - 1)]] : []),
        };
    }

    /**
     * @param Closure(): array<string, mixed> $child
     * @param Closure(): array<string, mixed> $ref
     *
     * @return array<string, mixed>
     */
    private function objectGraph(Closure $child, Closure $ref): array
    {
        $schema = ['type' => 'object', 'properties' => []];
        foreach (['p', 'q', 'r'] as $property) {
            if ($this->chance(5)) {
                $schema['properties'][$property] = $child();
            }
        }
        if ($schema['properties'] === []) {
            $schema['properties']['p'] = $ref();
        }
        if ($this->chance(3)) {
            $schema['required'] = [$this->pick(['p', 'q', 'r'])];
        }
        if ($this->chance(2)) {
            $schema['additionalProperties'] = false;
        } elseif ($this->chance(2)) {
            $schema['additionalProperties'] = $ref();
        }

        return $schema;
    }

    /** @return array<string, mixed> an OpenAPI schema over `A` and `B`, with markers, `nullable` and discriminators */
    private function operationGraph(int $depth, bool $oas30): array
    {
        $names = ['A', 'B'];
        $ref = fn(): array => ['$ref' => '#/components/schemas/' . $this->pick($names)];
        if ($depth <= 0 || $this->chance(2)) {
            return $this->chance(7) ? $ref() : $this->pick([['type' => 'integer'], ['type' => 'string'], ['type' => 'string', 'enum' => ['a', 'zz']]]);
        }
        $child = function () use ($depth, $oas30): array {
            $schema = $this->operationGraph($depth - 1, $oas30);
            if (!isset($schema['$ref']) && $this->chance(2)) {
                $schema[$this->pick(['readOnly', 'writeOnly'])] = true;
            }

            return $schema;
        };

        switch ($this->random->getInt(0, 8)) {
            case 0:
            case 1:
            case 2:
            case 3:
                $schema = $this->objectGraph($child, $ref);
                if ($this->chance(3)) {
                    $schema = $oas30 ? $schema + ['nullable' => true] : ['type' => ['object', 'null']] + $schema;
                }

                // A marker on the component itself.
                return $this->chance(1) ? $schema + [$this->pick(['readOnly', 'writeOnly']) => true] : $schema;
            case 4:
                return ['type' => 'array', 'items' => $this->operationGraph($depth - 1, $oas30)];
            case 5:
                return ['allOf' => [$this->operationGraph($depth - 1, $oas30), $this->operationGraph($depth - 1, $oas30)]];
            case 6:
                return ['anyOf' => [$this->operationGraph($depth - 1, $oas30), $this->operationGraph($depth - 1, $oas30)]];
            case 7:
                $first = '#/components/schemas/' . $this->pick($names);
                $second = '#/components/schemas/' . $this->pick($names);

                return ['oneOf' => [['$ref' => $first], ['$ref' => $second]], 'discriminator' => ['propertyName' => 'p', 'mapping' => ['a' => $first, 'zz' => $second]]];
            default:
                return $oas30 ? ['nullable' => true, 'allOf' => [$ref()]] : ['anyOf' => [$ref(), ['type' => 'null']]];
        }
    }

    private function value(int $depth): mixed
    {
        $kind = $this->random->getInt(0, 9);
        if ($depth <= 0 || $kind < 3) {
            return $this->pick([1, 'a', null, 'zz']);
        }
        if ($kind < 8) {
            $object = new stdClass();
            foreach (['p', 'q', 'r', 'x'] as $property) {
                if ($this->chance($property === 'x' ? 1 : 5)) {
                    $object->{$property} = $this->value($depth - 1);
                }
            }

            return $object;
        }
        $list = [];
        for ($i = $this->random->getInt(0, 3); $i > 0; $i--) {
            $list[] = $this->value($depth - 1);
        }

        return $list;
    }
}
