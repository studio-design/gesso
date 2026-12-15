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
        $limit = CurlCommandFormatter::MAX_COMMAND_BYTES;
        $uri = $request->getUri();
        // PSR-7 implementations may concatenate all components on every cast.
        if (strlen($uri->getQuery()) + strlen($uri->getPath()) + strlen($uri->getFragment()) +
            strlen($uri->getHost()) + strlen($uri->getUserInfo()) + strlen($uri->getScheme()) > $limit) {
            return CurlCommandFormatter::OMITTED;
        }
        $contentType = $request->getHeaderLine('Content-Type') ?: null;
        $body = null;
        if (strlen($contentType ?? '') > $limit) {
            return CurlCommandFormatter::OMITTED;
        }
        if (CurlCommandFormatter::rendersBody($contentType)) {
            $stream = $request->getBody();
            $position = null;

            try {
                if (!$stream->isSeekable() || ($stream->getSize() ?? 0) > $limit) {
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
                return CurlCommandFormatter::OMITTED;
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
            (string) $uri,
            $request->getHeaders(),
            $body,
            $contentType,
        );
    }
}
