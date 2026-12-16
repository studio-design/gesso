<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use const JSON_THROW_ON_ERROR;

use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Validation\Support\ObjectConverter;

use function json_decode;
use function json_encode;
use function serialize;

class ObjectConverterTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideConvert_matches_json_roundtripCases(): iterable
    {
        yield 'null' => [null];
        yield 'string' => ['hello'];
        yield 'integer' => [42];
        yield 'float' => [3.14];
        yield 'boolean true' => [true];
        yield 'boolean false' => [false];
        yield 'empty array' => [[]];
        yield 'sequential array' => [[1, 2, 3]];
        yield 'associative array' => [['key' => 'value', 'num' => 1]];
        yield 'nested associative' => [['a' => ['b' => ['c' => 'deep']]]];
        yield 'list of objects' => [[['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]];
        yield 'non-sequential int keys' => [[1 => 'a', 3 => 'b']];
        yield 'mixed nested' => [
            [
                'users' => [
                    ['id' => 1, 'tags' => ['admin', 'user'], 'meta' => ['active' => true]],
                ],
                'total' => 1,
                'filters' => [],
            ],
        ];
        yield 'numeric string keys' => [['200' => ['description' => 'OK']]];
        yield 'deeply nested list' => [[[['a']]]];
        yield 'null in array' => [[null, 'a', null]];
        yield 'empty nested object' => [['data' => []]];
        yield 'empty stdClass' => [new stdClass()];
        yield 'stdClass with list-like keys' => [(object) ['0' => 'a', '1' => 'b']];
        yield 'stdClass inside a list' => [[(object) ['a' => (object) []]]];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideFor_reading_returns_the_same_value_when_convert_would_only_copyCases(): iterable
    {
        foreach (['null', '7', '1.0', '"x"', '[]', '{}', '[[],[[1]]]', '{"0":"v"}', '{"items":[{},{"role":"member"}],"meta":{"tags":[]}}'] as $json) {
            yield $json => [json_decode($json, false, flags: JSON_THROW_ON_ERROR)];
        }

        yield 'other objects are opaque to convert()' => [[self::jsonSerializable()]];

        $item = new stdClass();
        yield 'list slot held by reference' => [[&$item]];

        $holder = new stdClass();
        $holder->item = &$item;
        yield 'property held by reference' => [$holder];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideFor_reading_converts_when_convert_would_change_a_shapeCases(): iterable
    {
        $assoc = ['role' => 'member'];
        yield 'associative root' => [$assoc];
        yield 'associative array inside a stdClass' => [(object) ['item' => $assoc]];
        yield 'associative array last in a list' => [[new stdClass(), [], $assoc]];
        yield 'associative array held by reference' => [[&$assoc]];
        yield 'integer keys that are not a list' => [[1 => 'x', 3 => 'y']];

        $subclass = new class extends stdClass {
            public string $name = 'Rex';
            protected string $secret = 'hidden';
        };
        yield 'stdClass subclass' => [$subclass];
        yield 'nested stdClass subclass' => [(object) ['items' => [$subclass]]];
    }

    #[Test]
    #[DataProvider('provideConvert_matches_json_roundtripCases')]
    public function convert_matches_json_roundtrip(mixed $input): void
    {
        $actual = ObjectConverter::convert($input);

        // Re-encode both to JSON to compare structural equivalence
        // without relying on object identity (assertSame fails on stdClass).
        $expectedJson = json_encode($input, JSON_THROW_ON_ERROR);
        $actualJson = (string) json_encode($actual, JSON_THROW_ON_ERROR);

        $this->assertSame($expectedJson, $actualJson);
    }

    #[Test]
    public function convert_returns_scalars_untouched(): void
    {
        $this->assertSame('x', ObjectConverter::convert('x'));
        $this->assertSame(7, ObjectConverter::convert(7));
        $this->assertNull(ObjectConverter::convert(null));
    }

    #[Test]
    public function convert_turns_associative_array_into_stdclass(): void
    {
        $result = ObjectConverter::convert(['a' => 1, 'b' => 2]);

        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertSame(1, $result->a);
        $this->assertSame(2, $result->b);
    }

    #[Test]
    public function convert_copies_every_stdclass_so_changes_to_the_result_never_reach_the_input(): void
    {
        $inner = new stdClass();
        $input = (object) ['items' => [$inner], 'child' => (object) []];

        $result = ObjectConverter::convert($input);
        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertIsArray($result->items);
        $this->assertInstanceOf(stdClass::class, $result->items[0]);
        $this->assertInstanceOf(stdClass::class, $result->child);
        $result->items[0]->role = 'member';
        $result->child->name = 'x';
        $result->added = true;

        $this->assertSame('{"items":[{}],"child":{}}', json_encode($input, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function convert_never_writes_through_a_list_element_held_by_reference(): void
    {
        $item = new stdClass();
        $input = ['items' => [&$item]];

        $result = ObjectConverter::convert($input);
        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertIsArray($result->items);
        $this->assertInstanceOf(stdClass::class, $result->items[0]);
        $result->items[0]->role = 'member';

        $this->assertSame('{}', json_encode($item, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function convert_copies_only_the_public_properties_of_a_stdclass_subclass(): void
    {
        $input = new class extends stdClass {
            public string $name = 'Rex';
            private string $secret = 'hidden';

            public function secret(): string
            {
                return $this->secret;
            }
        };

        $this->assertSame('{"name":"Rex"}', json_encode(ObjectConverter::convert($input), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function convert_keeps_sequential_list_as_array(): void
    {
        $result = ObjectConverter::convert(['x', 'y']);

        $this->assertSame(['x', 'y'], $result);
    }

    #[Test]
    #[DataProvider('provideFor_reading_returns_the_same_value_when_convert_would_only_copyCases')]
    public function for_reading_returns_the_same_value_when_convert_would_only_copy(mixed $input): void
    {
        $this->assertSame($input, ObjectConverter::forReading($input));
    }

    #[Test]
    #[DataProvider('provideFor_reading_converts_when_convert_would_change_a_shapeCases')]
    public function for_reading_converts_when_convert_would_change_a_shape(mixed $input): void
    {
        $result = ObjectConverter::forReading($input);

        $this->assertNotSame($input, $result);
        $this->assertSame(serialize(ObjectConverter::convert($input)), serialize($result));
        $this->assertSame(json_encode($input, JSON_THROW_ON_ERROR), json_encode($result, JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[DataProvider('provideConvert_matches_json_roundtripCases')]
    public function for_reading_agrees_with_convert(mixed $input): void
    {
        $this->assertSame(serialize(ObjectConverter::convert($input)), serialize(ObjectConverter::forReading($input)));
    }

    private static function jsonSerializable(): JsonSerializable
    {
        return new class implements JsonSerializable {
            /** @return array<string, string> */
            public function jsonSerialize(): array
            {
                return ['role' => 'member'];
            }
        };
    }
}
