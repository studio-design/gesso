<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use function preg_replace_callback;

/**
 * @internal Output sanitising shared by the CLI and the PHPUnit extension.
 */
final class TerminalText
{
    private function __construct() {}

    /**
     * Untrusted input (sidecars, baseline files) must not drive the reader's
     * terminal or a CI log: C0 controls other than TAB and LF, DEL, and C1
     * controls become `?` — both UTF-8 encoded (U+0080-U+009F) and as the lone
     * 0x80-0x9F bytes an 8-bit terminal reads as CSI/OSC. Byte-level (no `/u`),
     * so invalid UTF-8 cannot void the filter; well-formed multibyte sequences
     * are matched whole and kept, so their continuation bytes are not C1.
     */
    public static function safe(string $text): string
    {
        return preg_replace_callback(
            '/\xC2[\x80-\x9F]'
            . '|([\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
            . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}'
            . '|\xF4[\x80-\x8F][\x80-\xBF]{2})'
            . '|[\x00-\x08\x0B-\x1F\x7F-\x9F]/',
            static fn(array $m): string => ($m[1] ?? '') !== '' ? $m[1] : '?',
            $text,
        ) ?? $text;
    }
}
