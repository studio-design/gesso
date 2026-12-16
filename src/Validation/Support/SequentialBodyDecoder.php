<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use const JSON_THROW_ON_ERROR;

use Closure;
use Generator;
use JsonException;
use Studio\Gesso\Baseline\ViolationFingerprint;

use function ctype_digit;
use function is_array;
use function is_object;
use function is_string;
use function json_decode;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function substr;
use function trim;

/**
 * Splits an OpenAPI 3.2 sequential media type body into the items its
 * `itemSchema` applies to "independently" (OAS 3.2 §4.14.3.1.1), and runs
 * that schema on each. JSON Lines / NDJSON, JSON Text Sequences (RFC 7464)
 * and `text/event-stream` (WHATWG HTML §9.2.6, as OAS 3.2 §4.14.4 requires)
 * are decoded; `multipart/*` item streams are not.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class SequentialBodyDecoder
{
    public const JSONL = 'jsonl';
    public const JSON_SEQ = 'json-seq';
    public const SSE = 'sse';
    private const JSON_WHITESPACE = " \t\n\r";

    /** Static-only — no instances. */
    private function __construct() {}

    /**
     * The decoder for a lower-cased media type without parameters, or null
     * when its items cannot be decoded. Only the types OAS 3.2 §4.14.3.1 and
     * the OpenAPI media type registry name: no `+jsonl` suffix exists.
     */
    public static function kind(string $mediaType): ?string
    {
        return match (true) {
            $mediaType === 'application/jsonl', $mediaType === 'application/x-ndjson' => self::JSONL,
            $mediaType === 'application/json-seq', str_ends_with($mediaType, '+json-seq') => self::JSON_SEQ,
            $mediaType === 'text/event-stream' => self::SSE,
            default => null,
        };
    }

    /**
     * @return array{items: array<int, mixed>, errors: array<int, string>} both keyed by zero-based item index
     */
    public static function decode(string $raw, string $kind): array
    {
        $items = [];
        $errors = [];
        foreach (self::records($raw, $kind) as $index => [$item, $error]) {
            if ($error === null) {
                $items[$index] = $item;
            } else {
                $errors[$index] = $error;
            }
        }

        return ['items' => $items, 'errors' => $errors];
    }

    /**
     * Item violations carry the item index first (`/2/level`); an item that
     * does not decode is a `parse` violation at `/<index>`. A sibling `schema`
     * judges the whole sequence as an array (OAS 3.2 §4.14.3.1), only when
     * every item decoded. Records are decoded and judged one at a time, and
     * the items are kept only for that sibling.
     *
     * @param Closure(): mixed $itemSchema
     * @param null|Closure(): mixed $schema
     *
     * @return list<SchemaViolation>
     */
    public static function validate(
        SchemaValidatorRunner $runner,
        string $raw,
        string $kind,
        ?string $itemLocation,
        Closure $itemSchema,
        ?string $schemaLocation,
        ?Closure $schema,
    ): array {
        $parseViolations = [];
        $violations = [];
        $all = $schema === null ? null : [];
        foreach (self::records($raw, $kind) as $index => [$item, $error]) {
            if ($error !== null) {
                $parseViolations[] = new SchemaViolation('/' . $index, ViolationFingerprint::KEYWORD_PARSE, 'item could not be parsed: ' . $error);
                $all = null;

                continue;
            }
            if ($all !== null) {
                $all[] = $item;
            }
            // Not copied: the item was decoded here, and the runner's parser options keep opis from changing it.
            // ponytail: no stream-wide error cap; validation.max_errors applies per keyword, as for any body.
            foreach ($runner->validateAt($itemLocation, $itemSchema, $item) as $violation) {
                $violations[] = $violation->withInstancePath('/' . $index . $violation->instancePath);
            }
        }
        if ($schema !== null && $all !== null) {
            foreach ($runner->validateAt($schemaLocation, $schema, $all) as $violation) {
                $violations[] = $violation;
            }
        }

        return [...$parseViolations, ...$violations];
    }

    /**
     * Each record as its item and its decode error, keyed by zero-based item
     * index. The error alone tells a broken record: JSON `null` is an item.
     *
     * @return Generator<int, array{mixed, ?string}>
     */
    private static function records(string $raw, string $kind): Generator
    {
        return match ($kind) {
            self::JSONL => self::jsonLines($raw),
            self::JSON_SEQ => self::jsonSequence($raw),
            default => self::events($raw),
        };
    }

    /**
     * One JSON text per line. A blank line is not a JSON value
     * (jsonlines.org), so it is an error that keeps its index; the line
     * terminator after the last value creates no item.
     *
     * @return Generator<int, array{mixed, ?string}>
     */
    private static function jsonLines(string $raw): Generator
    {
        $length = strlen($raw);
        for ($index = 0, $start = 0; $start < $length; $index++) {
            $end = strpos($raw, "\n", $start);
            $end = $end === false ? $length : $end;
            $line = rtrim(substr($raw, $start, $end - $start), "\r");
            $start = $end + 1;
            if (trim($line, self::JSON_WHITESPACE) === '') {
                yield $index => [null, 'blank line'];

                continue;
            }

            try {
                $record = [json_decode($line, false, flags: JSON_THROW_ON_ERROR), null];
            } catch (JsonException $e) {
                $record = [null, $e->getMessage()];
            }
            yield $index => $record;
        }
    }

    /**
     * RFC 7464: each JSON text follows an RS (0x1E); consecutive RS octets
     * are not empty elements (§2.1). A top-level number, `true`, `false` or
     * `null` not followed by whitespace may be truncated (§2.4): the RFC
     * drops it, a test-time validator reports it.
     *
     * @return Generator<int, array{mixed, ?string}>
     */
    private static function jsonSequence(string $raw): Generator
    {
        $length = strlen($raw);
        $index = 0;
        $start = strpos($raw, "\x1E");
        $start = $start === false ? $length : $start;
        // RFC 7464 §2.1: a record starts with RS; nothing may precede the first one.
        if ($start > 0) {
            yield $index++ => [null, 'a JSON text sequence must start with RS (0x1E)'];
        }
        while ($start < $length) {
            $end = strpos($raw, "\x1E", $start + 1);
            $end = $end === false ? $length : $end;
            $segment = substr($raw, $start + 1, $end - $start - 1);
            $start = $end;
            // Only consecutive RS octets are skipped; whitespace alone is a broken record.
            if ($segment === '') {
                continue;
            }

            try {
                $value = json_decode($segment, false, flags: JSON_THROW_ON_ERROR);
                $record = !is_object($value) && !is_array($value) && !is_string($value) && rtrim($segment, self::JSON_WHITESPACE) === $segment
                    ? [null, 'possibly truncated: a top-level number, true, false or null must be followed by whitespace (RFC 7464 §2.4)']
                    : [$value, null];
            } catch (JsonException $e) {
                $record = [null, $e->getMessage()];
            }
            yield $index++ => $record;
        }
    }

    /**
     * WHATWG HTML §9.2.6, each dispatched event as the object OAS 3.2
     * §4.14.4 models: only the fields the event set, `retry` an integer.
     * The `message` default type and the last-event-ID buffer are browser
     * state, not part of an event, so neither is filled in.
     *
     * @return Generator<int, array{object, null}>
     */
    private static function events(string $raw): Generator
    {
        $length = strlen($raw);
        $start = str_starts_with($raw, "\u{FEFF}") ? strlen("\u{FEFF}") : 0;
        $index = 0;
        $data = '';
        $fields = [];
        // The text after the last line terminator is an incomplete line, and
        // an event without its blank line is discarded at end of file.
        while (($end = $start + strcspn($raw, "\r\n", $start)) < $length) {
            $line = substr($raw, $start, $end - $start);
            $start = $end + (substr($raw, $end, 2) === "\r\n" ? 2 : 1);
            if ($line === '') {
                // Dispatch; an empty data buffer dispatches nothing.
                if ($data !== '') {
                    yield $index++ => [(object) (['data' => substr($data, 0, -1)] + $fields), null];
                }
                $data = '';
                $fields = [];

                continue;
            }
            if ($line[0] === ':') {
                continue;
            }
            $colon = strpos($line, ':');
            $name = $colon === false ? $line : substr($line, 0, $colon);
            $value = $colon === false ? '' : substr($line, $colon + 1);
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
            match (true) {
                $name === 'data' => $data .= $value . "\n",
                $name === 'event' && $value !== '' => $fields['event'] = $value,
                $name === 'event' => $fields = self::without($fields, 'event'),
                $name === 'id' && !str_contains($value, "\0") => $fields['id'] = $value,
                $name === 'retry' && $value !== '' && ctype_digit($value) => $fields['retry'] = (int) $value,
                default => null,
            };
        }
    }

    /**
     * @param array<string, int|string> $fields
     *
     * @return array<string, int|string>
     */
    private static function without(array $fields, string $name): array
    {
        unset($fields[$name]);

        return $fields;
    }
}
