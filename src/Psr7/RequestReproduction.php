<?php

declare(strict_types=1);

namespace Studio\Gesso\Psr7;

use Psr\Http\Message\RequestInterface;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Throwable;

use function strlen;

/** @internal Lazy, bounded reproduction shared by PSR-7 assertions and HTTP fakes. */
final class RequestReproduction
{
    public static function format(RequestInterface $request): string
    {
        $contentType = $request->getHeaderLine('Content-Type') ?: null;
        $body = null;
        $stream = $request->getBody();
        $limit = CurlCommandFormatter::MAX_COMMAND_BYTES;
        if (strlen($contentType ?? '') > $limit) {
            return CurlCommandFormatter::OMITTED;
        }
        if ($stream->isSeekable() && CurlCommandFormatter::rendersBody($contentType)) {
            $position = null;

            try {
                if (($stream->getSize() ?? 0) > $limit) {
                    return CurlCommandFormatter::OMITTED;
                }
                $position = $stream->tell();
                $stream->rewind();
                // PSR-7 permits unknown sizes and short reads. One extra
                // byte distinguishes a complete body from a prefix.
                $body = '';
                do {
                    $chunk = $stream->read($limit + 1 - strlen($body));
                    $body .= $chunk;
                    $done = $stream->eof();
                    if (strlen($body) > $limit || ($chunk === '' && !$done)) {
                        return CurlCommandFormatter::OMITTED;
                    }
                } while (!$done);
            } catch (Throwable) {
                // Preserve the existing body-less fallback for unreadable streams.
                $body = null;
            } finally {
                if ($position !== null) {
                    try {
                        $stream->seek($position);
                    } catch (Throwable) {
                        // Cursor restoration is best effort.
                    }
                }
            }
        }

        return CurlCommandFormatter::format(
            $request->getMethod(),
            (string) $request->getUri(),
            $request->getHeaders(),
            $body,
            $contentType,
        );
    }
}
