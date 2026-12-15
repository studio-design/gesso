<?php

declare(strict_types=1);

namespace Studio\Gesso\Symfony;

use JsonException;
use ReflectionProperty;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Studio\Gesso\Validation\Support\SequentialBodyDecoder;
use Symfony\Component\HttpFoundation\Request;

use function feof;
use function fseek;
use function ftell;
use function is_resource;
use function is_string;
use function rewind;
use function sprintf;
use function stream_get_contents;
use function stream_get_meta_data;
use function strlen;
use function strtolower;

/**
 * Shared body extraction for Laravel and Symfony. JSON failures deliberately
 * escape to the adapter so its assertion and baseline policy remain in charge.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class HttpFoundationBody
{
    /**
     * Read only what can fit in a reproduction. Both getContent() modes
     * rewind an existing resource before returning, and getContent(true)
     * copies an in-memory string into a new stream. Inspect the backing
     * value first to keep the cursor and avoid either full copy.
     *
     * @return false|string false when a complete body is unavailable
     */
    public static function reproduction(Request $request, int $limit): false|string
    {
        $content = (new ReflectionProperty(Request::class, 'content'))->getValue($request);
        if (is_string($content)) {
            return strlen($content) > $limit ? false : $content;
        }

        $stream = is_resource($content) ? $content : $request->getContent(true);
        if (!stream_get_meta_data($stream)['seekable']) {
            return false;
        }
        $position = ftell($stream);
        if ($position === false || !rewind($stream)) {
            return false;
        }

        try {
            $body = stream_get_contents($stream, $limit + 1);

            return $body !== false && strlen($body) <= $limit && feof($stream) ? $body : false;
        } finally {
            fseek($stream, $position);
        }
    }

    /** @throws JsonException */
    public static function request(Request $request, string $contentType): DecodedBody
    {
        $content = $request->getContent();
        if (ContentTypeMatcher::isJsonOrUnspecified($contentType)) {
            return DecodedBody::decodeJson($content);
        }

        $normalizedType = ContentTypeMatcher::normalizeMediaType($contentType);
        if (SequentialBodyDecoder::kind($normalizedType) !== null) {
            return $content === '' ? DecodedBody::absent() : DecodedBody::present($content);
        }

        $fields = HttpFoundationFormBody::fields($request);
        if (FormBodyDecoder::isFormMediaType($normalizedType)) {
            if ($fields !== null) {
                return DecodedBody::present($fields);
            }

            return $content === '' ? DecodedBody::absent() : DecodedBody::present($content);
        }

        // HttpFoundation may only retain parsed parameters / files, not raw
        // bytes. Opaque bodies need a presence bit, not a guessed JSON value.
        return $content !== '' || $fields !== null
            ? DecodedBody::present(null)
            : DecodedBody::absent();
    }

    /**
     * Decode JSON and pass a raw urlencoded body or sequential stream through for the response
     * validator to parse (issue #488); content negotiation handles every
     * other non-JSON type.
     *
     * @throws JsonException
     */
    public static function json(string $content, string $contentType): DecodedBody
    {
        $normalizedType = ContentTypeMatcher::normalizeMediaType($contentType);
        if ($normalizedType === FormBodyDecoder::URLENCODED || SequentialBodyDecoder::kind($normalizedType) !== null) {
            // An empty urlencoded body is a form with no fields, not a
            // missing one, and an empty stream has no items; the schema decides.
            return DecodedBody::present($content);
        }

        if (!ContentTypeMatcher::isJsonOrUnspecified($contentType)) {
            return DecodedBody::absent();
        }

        return DecodedBody::decodeJson($content);
    }

    public static function parseFailure(JsonException $exception, string $contentType, string $subject): string
    {
        return sprintf(
            '%s body could not be parsed as JSON: %s%s',
            $subject,
            $exception->getMessage(),
            $contentType === '' ? sprintf(' (no Content-Type header was present on the %s)', strtolower($subject)) : '',
        );
    }
}
