<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\SchemaViolation;
use Studio\Gesso\Validation\Support\SequentialBodyDecoder;

use function array_keys;
use function array_map;
use function get_object_vars;
use function is_array;
use function is_object;
use function json_decode;
use function ksort;

final class SequentialBodyDecoderTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function provideKind_names_only_the_registered_sequential_typesCases(): iterable
    {
        yield 'jsonl' => ['application/jsonl', SequentialBodyDecoder::JSONL];
        yield 'ndjson' => ['application/x-ndjson', SequentialBodyDecoder::JSONL];
        yield 'json-seq' => ['application/json-seq', SequentialBodyDecoder::JSON_SEQ];
        yield '+json-seq suffix' => ['application/geo+json-seq', SequentialBodyDecoder::JSON_SEQ];
        yield 'sse' => ['text/event-stream', SequentialBodyDecoder::SSE];
        yield 'json' => ['application/json', null];
        yield 'multipart' => ['multipart/mixed', null];
        yield 'range' => ['application/*', null];
        yield 'with parameters' => ['application/jsonl; charset=utf-8', null];
    }

    /** @return iterable<string, array{string, string, string, ?string, int, list<array{string, string, bool}>}> */
    public static function provideValidate_reports_parse_errors_then_items_then_the_arrayCases(): iterable
    {
        $item = '{"type": "object", "required": ["id"], "properties": {"id": {"type": "integer"}, "n": {"type": "integer"}}}';
        $array = '{"type": "array", "maxItems": 1}';

        $mixed = "{\"id\":\"x\"}\n{bad\n{\"id\":1}\n\n{\"n\":\"y\"}\n{\"id\":2}";
        $expected = [['/1', 'parse', false], ['/3', 'parse', false], ['/0/id', 'type', false], ['/4', 'required', false], ['/4/n', 'type', false]];
        yield 'jsonl, mixed' => [SequentialBodyDecoder::JSONL, $mixed, $item, null, 20, $expected];
        yield 'jsonl, mixed, a parse error suppresses the array schema' => [SequentialBodyDecoder::JSONL, $mixed, $item, $array, 20, $expected];
        yield 'jsonl, an item violation does not suppress the array schema' => [SequentialBodyDecoder::JSONL, "{\"id\":\"x\"}\n{\"id\":1}\n", $item, $array, 20, [['/0/id', 'type', false], ['', 'maxItems', false]]];
        yield 'json-seq, mixed' => [SequentialBodyDecoder::JSON_SEQ, "junk\x1E{\"id\":\"x\"}\n\x1E\x1E{bad\n\x1E \n\x1E{\"id\":1}\n\x1E12", $item, $array, 20, [['/0', 'parse', false], ['/2', 'parse', false], ['/3', 'parse', false], ['/5', 'parse', false], ['/1/id', 'type', false]]];
        yield 'json-seq, scalar items reach the array schema' => [SequentialBodyDecoder::JSON_SEQ, "\x1E1\n\x1E{\"id\":1}\n", '{}', $array, 20, [['', 'maxItems', false]]];
        yield 'sse' => [SequentialBodyDecoder::SSE, "event: a\r\ndata: 1\r\n\r\ndata: 2\rdata: 3\r\r: c\nid: 9\ndata\n\nevent: z\ndata: tail\n", '{"required": ["data", "event"]}', $array, 20, [['/1', 'required', false], ['/2', 'required', false], ['', 'maxItems', false]]];

        $twoPerItem = "{\"id\":\"x\",\"n\":\"y\"}\n{\"id\":1}\n{\"id\":\"x\",\"n\":\"y\"}\n";
        yield 'max_errors applies to each item' => [SequentialBodyDecoder::JSONL, $twoPerItem, $item, null, 1, [['/0/id', 'type', true], ['/2/id', 'type', true]]];
        yield 'below max_errors every item violation is kept' => [SequentialBodyDecoder::JSONL, $twoPerItem, $item, null, 20, [['/0/id', 'type', false], ['/0/n', 'type', false], ['/2/id', 'type', false], ['/2/n', 'type', false]]];
    }

    #[Test]
    #[DataProvider('provideKind_names_only_the_registered_sequential_typesCases')]
    public function kind_names_only_the_registered_sequential_types(string $mediaType, ?string $kind): void
    {
        $this->assertSame($kind, SequentialBodyDecoder::kind($mediaType));
    }

    #[Test]
    public function json_lines_keep_each_line_index_and_report_blank_lines(): void
    {
        $decoded = SequentialBodyDecoder::decode("{\"a\":1}\r\n\n[1]\nnull\n{bad\n", SequentialBodyDecoder::JSONL);

        self::assertDecoded([0 => (object) ['a' => 1], 2 => [1], 3 => null], $decoded['items']);
        $this->assertSame([1, 4], array_keys($decoded['errors']));
        $this->assertSame('blank line', $decoded['errors'][1]);
        $this->assertSame(['items' => [], 'errors' => []], SequentialBodyDecoder::decode('', SequentialBodyDecoder::JSONL));
    }

    #[Test]
    public function json_text_sequences_follow_rfc_7464(): void
    {
        // Doubled RS is not an empty element; a bare scalar at the end may be truncated.
        $decoded = SequentialBodyDecoder::decode("\x1E{\"a\":1}\n\x1E\x1E\"s\"\n\x1E{bad\n\x1E123", SequentialBodyDecoder::JSON_SEQ);

        self::assertDecoded([0 => (object) ['a' => 1], 1 => 's'], $decoded['items']);
        $this->assertSame([2, 3], array_keys($decoded['errors']));

        $this->assertSame([0], array_keys(SequentialBodyDecoder::decode("{}\n\x1E{}\n", SequentialBodyDecoder::JSON_SEQ)['errors']));
        $this->assertSame([0], array_keys(SequentialBodyDecoder::decode("\x1E\n\x1E{}\n", SequentialBodyDecoder::JSON_SEQ)['errors']), 'a whitespace-only record is broken, not skipped');
        $this->assertSame([0], array_keys(SequentialBodyDecoder::decode("\n\x1E{}\n", SequentialBodyDecoder::JSON_SEQ)['errors']), 'nothing precedes the first RS');
        $this->assertSame(['items' => [123], 'errors' => []], SequentialBodyDecoder::decode("\x1E123\n", SequentialBodyDecoder::JSON_SEQ), 'a scalar followed by whitespace is complete');
    }

    /** The OAS 3.2 §4.14.6.3 example and its JSON Lines equivalent. */
    #[Test]
    public function server_sent_events_decode_as_the_openapi_example(): void
    {
        $stream = "event: addString\ndata: This data is formatted\ndata: across two lines\nretry: 5\n\n"
            . "event: addInt64\ndata: 1234.5678\nunknownField: this is ignored\n\n"
            . ": This is a comment\nevent: addJSON\ndata: {\"foo\": 42}\n\n";

        self::assertDecoded([
            json_decode('{"event": "addString", "data": "This data is formatted\nacross two lines", "retry": 5}'),
            json_decode('{"event": "addInt64", "data": "1234.5678"}'),
            json_decode('{"event": "addJSON", "data": "{\"foo\": 42}"}'),
        ], SequentialBodyDecoder::decode($stream, SequentialBodyDecoder::SSE)['items']);
    }

    #[Test]
    public function server_sent_events_follow_the_whatwg_parser(): void
    {
        $decode = static fn(string $raw): array => SequentialBodyDecoder::decode($raw, SequentialBodyDecoder::SSE)['items'];

        self::assertDecoded([(object) ['data' => 'x']], $decode("\u{FEFF}data: x\r\n\r\n"), 'BOM and CRLF');
        self::assertDecoded([(object) ['data' => 'x']], $decode("data:x\r\r"), 'CR, no space');
        self::assertDecoded([(object) ['data' => '']], $decode("data\n\n"), 'colon-less field');
        self::assertDecoded([(object) ['data' => '']], $decode("data:\n\n"));
        $this->assertSame([], $decode("data: x\n"), 'an unterminated event is discarded');
        $this->assertSame([], $decode(": keep-alive\n\nretry: 10\n\n"), 'no data, no event');
        self::assertDecoded([(object) ['data' => 'x']], $decode("retry: soon\nid: a\0b\ndata: x\n\n"), 'invalid retry and id are ignored');
        self::assertDecoded([(object) ['data' => 'y', 'id' => '7']], $decode("event: a\nevent:\nid: 7\ndata: y\n\n"), 'an empty event type is unset');
    }

    #[Test]
    public function validate_prefixes_the_item_index_and_applies_a_sibling_schema(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $item = static fn(): mixed => json_decode('{"type": "object", "required": ["id"], "properties": {"id": {"type": "integer"}}}');
        $array = static fn(): mixed => json_decode('{"type": "array", "maxItems": 1}');
        $paths = static fn(array $violations): array => array_map(static fn(SchemaViolation $v): array => [$v->instancePath, $v->keyword], $violations);

        $this->assertSame(
            [['/1/id', 'type'], ['', 'maxItems']],
            $paths(SequentialBodyDecoder::validate($runner, "{\"id\":1}\n{\"id\":\"x\"}\n", SequentialBodyDecoder::JSONL, 'item', $item, 'all', $array)),
        );
        $this->assertSame(
            [['/0', 'parse'], ['/1/id', 'type']],
            $paths(SequentialBodyDecoder::validate($runner, "{bad\n{\"id\":\"x\"}\n", SequentialBodyDecoder::JSONL, 'item', $item, 'all', $array)),
            'the array schema waits for every item to decode',
        );
        $this->assertSame([], SequentialBodyDecoder::validate($runner, '', SequentialBodyDecoder::JSONL, 'item', $item, null, null));
        $this->assertInstanceOf(stdClass::class, SequentialBodyDecoder::decode('{}', SequentialBodyDecoder::JSONL)['items'][0]);
    }

    #[Test]
    public function json_lines_drop_only_the_text_after_the_last_terminator(): void
    {
        $decode = static fn(string $raw): array => SequentialBodyDecoder::decode($raw, SequentialBodyDecoder::JSONL);

        $this->assertSame(['items' => [], 'errors' => [0 => 'blank line']], $decode("\n"));
        $this->assertSame([1 => 'blank line'], $decode("{}\n\n")['errors']);

        $mixed = $decode("{}\r\r\n \t\r\n[]");
        self::assertDecoded([0 => (object) [], 2 => []], $mixed['items'], 'the last line needs no terminator');
        $this->assertSame([1 => 'blank line'], $mixed['errors']);
    }

    #[Test]
    public function json_text_sequences_keep_the_index_of_broken_and_truncated_records(): void
    {
        $decode = static fn(string $raw): array => SequentialBodyDecoder::decode($raw, SequentialBodyDecoder::JSON_SEQ);

        $this->assertSame(['items' => [], 'errors' => []], $decode(''));
        $this->assertSame(['items' => [], 'errors' => []], $decode("\x1E"));
        $this->assertSame([0], array_keys($decode('x')['errors']));

        $scalars = $decode("\x1E\"s\"\x1Etrue \x1Enull\x1E[1]");
        $this->assertSame([0 => 's', 1 => true, 3 => [1]], $scalars['items']);
        $this->assertSame([2], array_keys($scalars['errors']));

        $mixed = $decode("junk\x1E{\"id\":\"x\"}\n\x1E\x1E{bad\n\x1E \n\x1E{\"id\":1}\n\x1E12");
        $this->assertSame([1, 4], array_keys($mixed['items']));
        $this->assertSame([0, 2, 3, 5], array_keys($mixed['errors']));
    }

    #[Test]
    public function server_sent_events_split_on_mixed_line_terminators(): void
    {
        $decode = static fn(string $raw): array => SequentialBodyDecoder::decode($raw, SequentialBodyDecoder::SSE)['items'];

        self::assertDecoded(
            [(object) ['data' => '1', 'event' => 'a'], (object) ['data' => "2\n3"], (object) ['data' => '', 'id' => '9']],
            $decode("\u{FEFF}event: a\r\ndata: 1\r\n\r\ndata: 2\rdata: 3\r\r: c\nid: 9\ndata\n\nevent: z\ndata: tail\n"),
        );
        self::assertDecoded(
            [(object) ['data' => 'a'], (object) ['data' => 'b'], (object) ['data' => 'c']],
            $decode("data: a\n\r\ndata: b\r\n\rdata: c\n\ndata: d"),
        );
        self::assertDecoded([(object) ['data' => 'a'], (object) ['data' => 'b']], $decode("data: a\n\n\n\ndata: b\n\n"), 'extra blank lines dispatch nothing');
        $this->assertSame([], $decode(''));
        $this->assertSame([], $decode("\u{FEFF}"));
    }

    /** @param list<array{string, string, bool}> $expected */
    #[Test]
    #[DataProvider('provideValidate_reports_parse_errors_then_items_then_the_arrayCases')]
    public function validate_reports_parse_errors_then_items_then_the_array(string $kind, string $raw, string $item, ?string $array, int $maxErrors, array $expected): void
    {
        $violations = SequentialBodyDecoder::validate(
            new SchemaValidatorRunner($maxErrors),
            $raw,
            $kind,
            // No location: it would be remembered across the data sets, whose schemas differ.
            null,
            static fn(): mixed => json_decode($item),
            null,
            $array === null ? null : static fn(): mixed => json_decode($array),
        );

        $this->assertSame($expected, array_map(static fn(SchemaViolation $v): array => [$v->instancePath, $v->keyword, $v->truncated], $violations));
    }

    /**
     * Decoded items compared by value: objects become maps, and key order is
     * ignored, since a JSON object has none.
     */
    private static function assertDecoded(mixed $expected, mixed $actual, string $message = ''): void
    {
        self::assertSame(self::canonical($expected), self::canonical($actual), $message);
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
            ksort($value);
        }

        return is_array($value) ? array_map(self::canonical(...), $value) : $value;
    }
}
