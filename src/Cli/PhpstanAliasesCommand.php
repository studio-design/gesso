<?php

declare(strict_types=1);

namespace Studio\Gesso\Cli;

use const E_USER_WARNING;

use RuntimeException;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\CliDocuments;
use Studio\Gesso\Internal\CliIo;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\PhpstanTypeAliases;
use Throwable;

use function addcslashes;
use function array_keys;
use function count;
use function file_exists;
use function file_get_contents;
use function implode;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_replace;

/**
 * Write PHPStan `typeAliases` derived from a spec's schemas (issue #738), so
 * PHPStan can check every branch of the code that builds a response, not
 * only the branches a test reaches.
 *
 * @phpstan-import-type Alias from PhpstanTypeAliases
 * @phpstan-import-type NotGenerated from PhpstanTypeAliases
 *
 * @phpstan-type PhpstanAliasesOptions array{spec?: string, output_file?: string, prefix?: string, format?: string, check?: bool, help?: bool, invalid_options?: list<string>}
 *
 * @internal The `gesso phpstan:aliases` CLI surface is the supported API.
 */
final class PhpstanAliasesCommand
{
    use CliIo;

    /**
     * @param null|callable(string): void $stdoutWriter
     * @param null|callable(string): void $stderrWriter
     */
    public function __construct(
        private mixed $stdoutWriter = null,
        private mixed $stderrWriter = null,
        private readonly string $invocation = 'gesso phpstan:aliases',
    ) {}

    /**
     * @param list<string> $argv excluding the script name
     *
     * @return PhpstanAliasesOptions
     */
    public static function parseArgv(array $argv): array
    {
        /** @var PhpstanAliasesOptions */
        return ArgvParser::parse($argv, flags: ['check'], values: ['spec', 'output_file', 'prefix', 'format']);
    }

    public static function usage(string $invocation = 'gesso phpstan:aliases'): string
    {
        return <<<USAGE
            {$invocation} — write PHPStan type aliases for a spec's schemas.

            Usage:
              {$invocation} --spec=<path> [options]

            Options:
              --spec=<path>        OpenAPI document to read (.json/.yaml/.yml).
              --prefix=<name>      Prefix of every alias name (default: OpenApi).
              --format=neon        Output format (default: neon).
              --output-file=<path> Write the aliases there instead of stdout.
              --check              Write nothing; exit 1 when --output-file differs
                                   from what the command would write.
              --help               Show this message.

            Schemas with no exact PHPStan type are listed as not generated in
            the file's header instead of being widened.

            Exit codes:
              0  The aliases were written, or --check found the file up to date.
              1  With --check: the file is missing or out of date.
              2  Command-line usage is invalid, the spec cannot be read or
                 loaded, or the output file cannot be written or read.

            USAGE;
    }

    /** @param PhpstanAliasesOptions $options */
    public function run(array $options): int
    {
        if (($options['help'] ?? false) === true) {
            $this->writeStdout(self::usage($this->invocation));

            return self::EXIT_OK;
        }

        $invalid = $options['invalid_options'] ?? [];
        if ($invalid !== []) {
            return $this->usageError('Unknown argument(s): ' . implode(', ', $invalid));
        }
        if (($options['spec'] ?? '') === '') {
            return $this->usageError('--spec is required.');
        }
        $format = $options['format'] ?? 'neon';
        if ($format !== 'neon') {
            return $this->usageError("Unsupported --format={$format}.");
        }
        $prefix = $options['prefix'] ?? 'OpenApi';
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $prefix) !== 1) {
            return $this->usageError(sprintf('--prefix must be a PHP identifier, got "%s".', $prefix));
        }
        $check = ($options['check'] ?? false) === true;
        $outputFile = $options['output_file'] ?? '';
        if ($check && $outputFile === '') {
            return $this->usageError('--check needs --output-file.');
        }

        /** @var string $specPath */
        $specPath = $options['spec'];
        // Converter warnings go to stderr: stdout carries only the neon.
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[$message] = true;

            return true;
        }, E_USER_WARNING);

        try {
            $result = PhpstanTypeAliases::generate(CliDocuments::loadSpec($this->absolutise($specPath), $specPath), $prefix);
        } catch (InvalidOpenApiSpecException $e) {
            return $this->usageError(FailureCatalogue::tag('GSO011') . ' ' . $e->getMessage());
        } catch (Throwable $e) {
            return $this->usageError($e->getMessage());
        } finally {
            restore_error_handler();
            foreach (array_keys($warnings) as $warning) {
                $this->writeStderr($warning . "\n");
            }
        }

        $neon = self::render($result['aliases'], $result['not_generated']);
        $summary = sprintf("[Gesso] %d aliases, %d not generated.\n", count($result['aliases']), count($result['not_generated']));

        if ($check) {
            $absolute = $this->absolutise($outputFile);
            $current = file_exists($absolute) ? @file_get_contents($absolute) : null;
            if ($current === false) {
                return $this->usageError(FailureCatalogue::tag('GSO010') . " Cannot read --output-file: {$outputFile}");
            }
            $this->writeStderr($summary);
            if ($current !== $neon) {
                $this->writeStderr('[Gesso] ' . FailureCatalogue::tag('GSO631') . " {$outputFile} is out of date; re-run without --check.\n");

                return self::EXIT_FAILURE;
            }

            return self::EXIT_OK;
        }

        try {
            $this->writeReport($neon, $outputFile);
        } catch (RuntimeException $e) {
            return $this->usageError($e->getMessage());
        }
        $this->writeStderr($summary);

        return self::EXIT_OK;
    }

    /**
     * No version, path or time: the file is committed and compared byte for byte.
     *
     * @param list<Alias> $aliases
     * @param list<NotGenerated> $notGenerated
     */
    private static function render(array $aliases, array $notGenerated): string
    {
        $lines = ['# Generated by `gesso phpstan:aliases`. Do not edit; re-run the command.'];
        if ($notGenerated !== []) {
            $lines[] = '#';
            $lines[] = sprintf('# Not generated (%d):', count($notGenerated));
            foreach ($notGenerated as $entry) {
                $lines[] = '#   ' . self::comment($entry['source'] . ': ' . $entry['reason']);
            }
        }
        $lines[] = 'parameters:';
        if ($aliases === []) {
            $lines[] = "\ttypeAliases: []";
        } else {
            $lines[] = "\ttypeAliases:";
            foreach ($aliases as $alias) {
                if ($alias['comment'] !== null) {
                    $lines[] = "\t\t# " . self::comment($alias['comment']);
                }
                $lines[] = sprintf("\t\t%s: '%s'", $alias['name'], str_replace(["'", '%'], ["''", '%%'], $alias['type']));
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** `%` is doubled everywhere so no line of the file reads as a `%parameter%` reference. */
    private static function comment(string $text): string
    {
        return str_replace('%', '%%', addcslashes($text, "\0..\37"));
    }
}
