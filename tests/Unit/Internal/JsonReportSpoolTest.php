<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\JsonReportSpool;

use function json_encode;
use function str_repeat;
use function stream_get_contents;
use function strlen;

final class JsonReportSpoolTest extends TestCase
{
    private const FLAGS = JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR;

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function provideA_list_has_the_bytes_of_one_encodeCases(): iterable
    {
        yield 'empty' => [[]];
        yield 'one' => [[['a' => 1.5]]];
        yield 'nested, with line breaks in a string' => [[['a' => ["x\ny", []]], ['b' => ['c' => null]]]];
        yield 'past the flush size and the 2 MiB held in memory' => [[['a' => str_repeat('x', 3_000_000)], ['a' => 1]]];
    }

    /** @param list<array<string, mixed>> $items */
    #[Test]
    #[DataProvider('provideA_list_has_the_bytes_of_one_encodeCases')]
    public function a_list_has_the_bytes_of_one_encode(array $items): void
    {
        $spool = new JsonReportSpool(self::FLAGS);
        $spool->write("{\n    \"items\": ");
        foreach ($items as $item) {
            $spool->listItem($item);
        }
        $this->assertCount($spool->endList(), $items);
        $spool->write("\n}");

        $expected = json_encode(['items' => $items], self::FLAGS);
        $this->assertTrue($expected === stream_get_contents($spool->stream()));
        $this->assertSame(strlen($expected), $spool->bytes());
    }

    #[Test]
    public function an_item_may_nest_as_deep_as_in_one_encode(): void
    {
        $nest = static function (int $depth): array {
            $value = [];
            for ($i = 1; $i < $depth; $i++) {
                $value = ['a' => $value];
            }

            return $value;
        };
        json_encode(['items' => [$nest(510)]], self::FLAGS);
        (new JsonReportSpool(self::FLAGS))->listItem($nest(510));

        $this->expectException(JsonException::class);
        (new JsonReportSpool(self::FLAGS))->listItem($nest(511));
    }

    #[Test]
    public function an_item_that_cannot_be_encoded_throws(): void
    {
        $this->expectException(JsonException::class);

        (new JsonReportSpool(self::FLAGS))->listItem(['a' => "\xff"]);
    }
}
