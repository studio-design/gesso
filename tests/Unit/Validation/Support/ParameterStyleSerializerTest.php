<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Internal\WireQueryParser;
use Studio\Gesso\Tests\Integration\ParameterStylesTest;
use Studio\Gesso\Validation\Support\ParameterStyleDeserializer;
use Studio\Gesso\Validation\Support\ParameterStyleSerializer;

use function array_is_list;
use function array_map;
use function basename;
use function file_get_contents;
use function html_entity_decode;
use function implode;
use function ini_set;
use function is_array;
use function json_decode;
use function ksort;
use function parse_str;

/**
 * The writer side of the OAS 3.2 Style Examples (§4.12.6): every valid row of
 * {@see ParameterStylesTest} is written from the table's value and read back
 * with the reader the syntax pairs with.
 */
final class ParameterStyleSerializerTest extends TestCase
{
    private const VALUES = [
        'string' => 'blue',
        'array' => ['blue', 'black', 'brown'],
        'object' => ['R' => 100, 'G' => 200, 'B' => 150],
    ];

    /**
     * @return iterable<string, array{string, array<string, mixed>, mixed, string}> location, parameter, value, Style Examples spelling
     */
    public static function provideStyleExampleCases(): iterable
    {
        $spec = json_decode((string) file_get_contents(__DIR__ . '/../../../fixtures/specs/parameter-styles.json'), true, flags: JSON_THROW_ON_ERROR);
        $rows = [
            'path' => ParameterStylesTest::providePath_parameter_stylesCases(),
            'header' => ParameterStylesTest::provideHeader_parameter_stylesCases(),
            'query' => ParameterStylesTest::provideQuery_parameter_stylesCases(),
        ];
        foreach ($rows as $in => $cases) {
            foreach ($cases as [$operation, $wire, $valid]) {
                if (!$valid) {
                    continue;
                }
                $path = "/{$in}/{$operation}" . ($in === 'path' ? '/{color}' : '');

                yield "{$in} {$operation}" => [$in, $spec['paths'][$path]['get']['parameters'][0], self::VALUES[basename($operation)], $wire];
            }
        }
    }

    /**
     * @param array<string, mixed> $parameter
     */
    #[DataProvider('provideStyleExampleCases')]
    #[Test]
    public function s1_writes_every_style_example_row(string $in, array $parameter, mixed $value, string $wire): void
    {
        $this->assertSame($wire, self::write($in, $parameter, $value, false));
    }

    /**
     * @param array<string, mixed> $parameter
     */
    #[DataProvider('provideStyleExampleCases')]
    #[Test]
    public function s2_php_syntax_brackets_only_exploded_query_arrays(string $in, array $parameter, mixed $value, string $wire): void
    {
        $exploded = $in === 'query' && ($parameter['style'] ?? 'form') === 'form' && ($parameter['explode'] ?? true) && is_array($value) && array_is_list($value);

        $this->assertSame(
            $exploded ? 'color%5B0%5D=blue&color%5B1%5D=black&color%5B2%5D=brown' : $wire,
            self::write($in, $parameter, $value, true),
        );
    }

    #[Test]
    public function s2_php_syntax_repeats_a_name_ending_in_brackets(): void
    {
        $parameter = ['name' => 'ids[]', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]];

        $this->assertSame('ids%5B%5D=a&ids%5B%5D=b', self::write('query', $parameter, ['a', 'b'], true));
    }

    /**
     * @param array<string, mixed> $parameter
     */
    #[DataProvider('provideStyleExampleCases')]
    #[Test]
    public function s3_each_row_reads_back_as_the_generated_value(string $in, array $parameter, mixed $value, string $wire): void
    {
        $this->assertSame($wire, self::write($in, $parameter, $value, false));
        foreach ($in === 'query' ? [false, true] : [false] as $php) {
            $this->assertSame(
                self::sorted(ParameterStyleSerializer::text($value)),
                self::sorted(self::read($in, $parameter, self::write($in, $parameter, $value, $php), $php)),
                $php ? 'php' : 'openapi',
            );
        }
    }

    #[Test]
    public function s4_undeclared_names_keep_the_previous_request_uri_builder_output(): void
    {
        foreach ([false, true] as $php) {
            $this->assertSame([['active', 'true']], ParameterStyleSerializer::queryPairs('active', true, null, $php));
            $this->assertSame([['filter%5Bx%5D', '1']], ParameterStyleSerializer::queryPairs('filter', ['x' => 1], null, $php));
            $this->assertSame([['tags%5B0%5D', 'a'], ['tags%5B1%5D', 'b']], ParameterStyleSerializer::queryPairs('tags', ['a', 'b'], null, $php));
            $this->assertSame([['q', 'a+b']], ParameterStyleSerializer::queryPairs('q', 'a b', null, $php));
            $this->assertSame([], ParameterStyleSerializer::queryPairs('gone', null, null, $php));
        }
        $this->assertSame('a%20b%2Fc', ParameterStyleSerializer::pathSegment('id', 'a b/c', null));
        $this->assertSame('false', ParameterStyleSerializer::pathSegment('flag', false, null));
    }

    #[Test]
    public function s5_a_delimiter_inside_an_element_is_percent_encoded_and_reads_back(): void
    {
        $form = ['name' => 't', 'in' => 'query', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]];
        $this->assertSame('t=a%2Cb,c', self::write('query', $form, ['a,b', 'c'], false));
        $this->assertSame(['a,b', 'c'], self::read('query', $form, 't=a%2Cb,c', false));

        $label = ['name' => 't', 'in' => 'path', 'style' => 'label', 'explode' => true, 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]];
        $this->assertSame('.a%2Eb.c', self::write('path', $label, ['a.b', 'c'], false));
        $this->assertSame(['a.b', 'c'], self::read('path', $label, '.a%2Eb.c', false));
    }

    #[Test]
    public function text_keeps_keys_element_counts_and_empty_children(): void
    {
        $object = new stdClass();
        $object->a = null;
        $object->b = new stdClass();

        $this->assertSame('true', ParameterStyleSerializer::text(true));
        $this->assertSame('false', ParameterStyleSerializer::text(false));
        $this->assertSame('7', ParameterStyleSerializer::text(7));
        $this->assertSame('1.5', ParameterStyleSerializer::text(1.5));
        $this->assertSame('x', ParameterStyleSerializer::text('x'));
        $this->assertNull(ParameterStyleSerializer::text(null));
        $this->assertSame(['1', null, []], ParameterStyleSerializer::text([1, null, []]));
        $this->assertSame(['a' => null, 'b' => []], ParameterStyleSerializer::text($object));
    }

    #[Test]
    public function the_writer_omits_null_and_empty_values(): void
    {
        $form = ['name' => 'c', 'in' => 'query', 'explode' => false];
        $this->assertSame('c=a,b', self::write('query', $form, ['a', null, [], 'b'], false));
        $this->assertSame('c=G,1', self::write('query', $form, ['R' => null, 'G' => 1], false));
        $this->assertSame([], ParameterStyleSerializer::queryPairs('c', [], $form, false));
        $this->assertSame([], ParameterStyleSerializer::queryPairs('c', new stdClass(), $form, false));
        $this->assertNull(ParameterStyleSerializer::pathSegment('c', null, ['name' => 'c', 'in' => 'path']));
        $this->assertNull(ParameterStyleSerializer::headerValue([], ['name' => 'c', 'in' => 'header']));
    }

    #[Test]
    public function a_matrix_empty_string_drops_the_equals_sign(): void
    {
        $this->assertSame(';color', ParameterStyleSerializer::pathSegment('color', '', ['name' => 'color', 'in' => 'path', 'style' => 'matrix']));
    }

    #[Test]
    public function a_float_keeps_the_digits_that_read_back_as_itself(): void
    {
        $this->assertSame('1.000000000000001', ParameterStyleSerializer::text(1.000000000000001));
        $this->assertSame([['x', '1.000000000000001']], ParameterStyleSerializer::queryPairs('x', 1.000000000000001, ['name' => 'x', 'in' => 'query'], false));
        $this->assertSame('1', ParameterStyleSerializer::text(1.0));
    }

    #[Test]
    public function php_brackets_spell_object_booleans_like_array_booleans(): void
    {
        $deep = ['name' => 'f', 'in' => 'query', 'style' => 'deepObject', 'explode' => true];
        $object = new stdClass();
        $object->on = false;

        $this->assertSame('f%5Bon%5D=false', self::write('query', $deep, $object, true));
    }

    #[Test]
    public function pairs_do_not_depend_on_arg_separator_output(): void
    {
        $previous = (string) ini_set('arg_separator.output', ';');

        try {
            $this->assertSame([['tags%5B0%5D', 'a'], ['tags%5B1%5D', 'b']], ParameterStyleSerializer::queryPairs('tags', ['a', 'b'], null, true));
        } finally {
            ini_set('arg_separator.output', $previous);
        }
    }

    #[Test]
    public function nested_values_travel_as_json_unless_php_spreads_them(): void
    {
        $exploded = ['name' => 'f', 'in' => 'query'];
        $this->assertSame('f=%7B%22x%22%3A1%7D', self::write('query', $exploded, [['x' => 1]], false));
        $this->assertSame('x=%5B1%2C2%5D', self::write('query', $exploded, ['x' => [1, 2]], false));
        $this->assertSame('x%5B0%5D=1&x%5B1%5D=2', self::write('query', $exploded, ['x' => [1, 2]], true));

        $deep = ['name' => 'f', 'in' => 'query', 'style' => 'deepObject', 'explode' => true];
        $this->assertSame('f%5Ba%5D=%7B%22b%22%3A1%7D', self::write('query', $deep, ['a' => ['b' => 1]], false));
        $this->assertSame('f%5Ba%5D%5Bb%5D=1', self::write('query', $deep, ['a' => ['b' => 1]], true));

        $this->assertSame('{"x":true}', ParameterStyleSerializer::headerValue([['x' => true]], ['name' => 'h', 'in' => 'header']));
    }

    /**
     * @param array<string, mixed> $parameter
     */
    private static function write(string $in, array $parameter, mixed $value, bool $php): ?string
    {
        $name = $parameter['name'];

        return match ($in) {
            'path' => ParameterStyleSerializer::pathSegment($name, $value, $parameter),
            'header' => ParameterStyleSerializer::headerValue($value, $parameter),
            default => implode('&', array_map(
                static fn(array $pair): string => "{$pair[0]}={$pair[1]}",
                ParameterStyleSerializer::queryPairs($name, $value, $parameter, $php),
            )),
        };
    }

    /**
     * The value the syntax's reader recovers, before type coercion.
     *
     * @param array<string, mixed> $parameter
     */
    private static function read(string $in, array $parameter, ?string $wire, bool $php): mixed
    {
        $schema = $parameter['schema'] ?? [];
        $wire ??= '';
        if ($in === 'path') {
            self::assertNull(ParameterStyleDeserializer::missingPrefix($wire, $parameter, $schema));

            return ParameterStyleDeserializer::deserialize($wire, $parameter, $schema);
        }
        if ($in === 'header') {
            return ParameterStyleDeserializer::headerValue($parameter, $schema, $wire);
        }
        if ($php) {
            parse_str(html_entity_decode($wire), $map);
        } else {
            $map = WireQueryParser::parse($wire);
        }

        return ParameterStyleDeserializer::queryValue($parameter, $schema, $map, [$parameter], ParameterStyleDeserializer::parseRawValues($wire));
    }

    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::sorted(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
