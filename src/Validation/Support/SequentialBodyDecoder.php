<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use const JSON_THROW_ON_ERROR;

use Closure;
use JsonException;
use Studio\Gesso\Baseline\ViolationFingerprint;

use function array_pop;
use function array_shift;
use function array_values;
use function ctype_digit;
use function end;
use function explode;
use function is_array;
use function is_object;
use function is_string;
use function json_decode;
use function preg_split;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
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
        return match ($kind) {
            self::JSONL => self::jsonLines($raw),
            self::JSON_SEQ => self::jsonSequence($raw),
            default => ['items' => self::events($raw), 'errors' => []],
        };
    }

    /**
     * Item violations carry the item index first (`/2/level`); an item that
     * does not decode is a `parse` violation at `/<index>`. A sibling `schema`
     * judges the whole sequence as an array (OAS 3.2 §4.14.3.1), only when
     * every item decoded.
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
        ['items' => $items, 'errors' => $errors] = self::decode($raw, $kind);
        $violations = [];
        foreach ($errors as $index => $message) {
            $violations[] = new SchemaViolation('/' . $index, ViolationFingerprint::KEYWORD_PARSE, 'item could not be parsed: ' . $message);
        }
        // ponytail: no stream-wide error cap; validation.max_errors applies per keyword, as for any body.
        foreach ($items as $index => $item) {
            foreach ($runner->validateAt($itemLocation, $itemSchema, ObjectConverter::convert($item)) as $violation) {
                $violations[] = $violation->withInstancePath('/' . $index . $violation->instancePath);
            }
        }
        if ($schema !== null && $errors === []) {
            foreach ($runner->validateAt($schemaLocation, $schema, ObjectConverter::convert(array_values($items))) as $violation) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    /**
     * One JSON text per line. A blank line is not a JSON value
     * (jsonlines.org), so it is an error that keeps its index; the line
     * terminator after the last value creates no item.
     *
     * @return array{items: array<int, mixed>, errors: array<int, string>}
     */
    private static function jsonLines(string $raw): array
    {
        $lines = explode("\n", $raw);
        if (end($lines) === '') {
            array_pop($lines);
        }
        $items = [];
        $errors = [];
        foreach ($lines as $index => $line) {
            $line = rtrim($line, "\r");
            if (trim($line, self::JSON_WHITESPACE) === '') {
                $errors[$index] = 'blank line';

                continue;
            }

            try {
                $items[$index] = json_decode($line, false, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $errors[$index] = $e->getMessage();
            }
        }

        return ['items' => $items, 'errors' => $errors];
    }

    /**
     * RFC 7464: each JSON text follows an RS (0x1E); consecutive RS octets
     * are not empty elements (§2.1). A top-level number, `true`, `false` or
     * `null` not followed by whitespace may be truncated (§2.4): the RFC
     * drops it, a test-time validator reports it.
     *
     * @return array{items: array<int, mixed>, errors: array<int, string>}
     */
    private static function jsonSequence(string $raw): array
    {
        $segments = explode("\x1E", $raw);
        $head = array_shift($segments);
        $items = [];
        $errors = [];
        $index = 0;
        // RFC 7464 §2.1: a record starts with RS; nothing may precede the first one.
        if ($head !== '') {
            $errors[$index++] = 'a JSON text sequence must start with RS (0x1E)';
        }
        foreach ($segments as $segment) {
            // Only consecutive RS octets are skipped; whitespace alone is a broken record.
            if ($segment === '') {
                continue;
            }

            try {
                $value = json_decode($segment, false, flags: JSON_THROW_ON_ERROR);
                if (!is_object($value) && !is_array($value) && !is_string($value) && rtrim($segment, self::JSON_WHITESPACE) === $segment) {
                    $errors[$index] = 'possibly truncated: a top-level number, true, false or null must be followed by whitespace (RFC 7464 §2.4)';
                } else {
                    $items[$index] = $value;
                }
            } catch (JsonException $e) {
                $errors[$index] = $e->getMessage();
            }
            $index++;
        }

        return ['items' => $items, 'errors' => $errors];
    }

    /**
     * WHATWG HTML §9.2.6, each dispatched event as the object OAS 3.2
     * §4.14.4 models: only the fields the event set, `retry` an integer.
     * The `message` default type and the last-event-ID buffer are browser
     * state, not part of an event, so neither is filled in.
     *
     * @return array<int, object>
     */
    private static function events(string $raw): array
    {
        if (str_starts_with($raw, "\u{FEFF}")) {
            $raw = substr($raw, strlen("\u{FEFF}"));
        }
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        // The text after the last line terminator is an incomplete line, and
        // an event without its blank line is discarded at end of file.
        array_pop($lines);

        $events = [];
        $data = '';
        $fields = [];
        foreach ($lines as $line) {
            if ($line === '') {
                // Dispatch; an empty data buffer dispatches nothing.
                if ($data !== '') {
                    $events[] = (object) (['data' => substr($data, 0, -1)] + $fields);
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

        return $events;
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
