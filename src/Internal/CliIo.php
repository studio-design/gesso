<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const STDERR;

use RuntimeException;

use function file_put_contents;
use function fwrite;
use function getcwd;
use function is_callable;
use function preg_replace_callback;
use function realpath;
use function rtrim;
use function str_starts_with;
use function strlen;

/**
 * Writer seams and path resolution shared by the `gesso` subcommands.
 *
 * The using class declares the `$stdoutWriter` / `$stderrWriter` callables
 * (or `null` for the real streams), an `$invocation` string, and a static
 * `usage(string $invocation)` for {@see self::usageError()}.
 *
 * @internal CLI implementation detail.
 */
trait CliIo
{
    // Shared by every subcommand: 0 success, 1 "the answer is no", 2 usage error.
    public const EXIT_OK = 0;
    public const EXIT_FAILURE = 1;
    public const EXIT_USAGE = 2;

    /**
     * Untrusted input (sidecars, baseline files) must not drive the reader's
     * terminal or a CI log: C0 controls other than TAB and LF, DEL, and C1
     * controls become `?` — both UTF-8 encoded (U+0080-U+009F) and as the lone
     * 0x80-0x9F bytes an 8-bit terminal reads as CSI/OSC. Byte-level (no `/u`),
     * so invalid UTF-8 cannot void the filter; well-formed multibyte sequences
     * are matched whole and kept, so their continuation bytes are not C1.
     */
    private static function terminalSafe(string $text): string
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

    private function absolutise(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }
        $cwd = getcwd();
        $absolute = rtrim($cwd !== false ? $cwd : '.', '/') . '/' . $path;

        return realpath($absolute) ?: $absolute;
    }

    /**
     * Report a usage error on stderr, followed by the usage text, and return `EXIT_USAGE`.
     * `$prefix` exists for doctor's pinned diagnostic prefix; everything else uses the default.
     */
    private function usageError(string $message, string $prefix = '[Gesso]'): int
    {
        $this->writeStderr("{$prefix} {$message}\n\n" . self::usage($this->invocation));

        return self::EXIT_USAGE;
    }

    /**
     * The primary report goes to `--output-file`, or to stdout when it is absent.
     * The parent directory must exist, like every other report sink.
     *
     * @throws RuntimeException when the file cannot be written in full
     */
    private function writeReport(string $report, ?string $outputFile): void
    {
        if ($outputFile === null || $outputFile === '') {
            $this->writeStdout($report);

            return;
        }
        if (@file_put_contents($this->absolutise($outputFile), $report) !== strlen($report)) {
            throw new RuntimeException("Cannot write --output-file: {$outputFile}");
        }
    }

    private function writeStdout(string $message): void
    {
        if (is_callable($this->stdoutWriter)) {
            ($this->stdoutWriter)($message);

            return;
        }
        echo $message;
    }

    private function writeStderr(string $message): void
    {
        if (is_callable($this->stderrWriter)) {
            ($this->stderrWriter)($message);

            return;
        }
        fwrite(STDERR, $message);
    }
}
