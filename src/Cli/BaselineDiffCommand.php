<?php

declare(strict_types=1);

namespace Studio\Gesso\Cli;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use InvalidArgumentException;
use RuntimeException;
use Studio\Gesso\Baseline\BaselineFileFormat;
use Studio\Gesso\Baseline\CoverageBaseline;
use Studio\Gesso\Baseline\CoverageBaselineEntry;
use Studio\Gesso\Baseline\CoverageBaselineFile;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\CliIo;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\ToolVersion;

use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function json_encode;
use function realpath;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function substr;

/**
 * Growth guard for a committed baseline file (issue #739): compares the
 * baseline on this branch with the one on the base branch as sets, and fails
 * when this branch lists an entry the base does not.
 *
 * Both baselines are meant to shrink. Stale evaluation enforces that from a
 * test run; nothing else stops a pull request from regenerating the file to
 * accept a new violation or uncovered response. Entry identity and
 * normalisation are the baseline parsers' own, so the comparison matches what
 * a test run would treat as "known".
 *
 * @phpstan-type DiffOptions array{base?: string, head?: string, allow_growth?: bool, format?: string, output_file?: string, help?: bool, invalid_options?: list<string>}
 *
 * @internal The `gesso baseline:diff` CLI surface is the supported API.
 */
final class BaselineDiffCommand
{
    use CliIo;

    public const JSON_SCHEMA_VERSION = 1;
    private const CODE = 'GSO407';

    /** @param null|callable(string): void $stdoutWriter */
    public function __construct(
        private mixed $stdoutWriter = null,
        private mixed $stderrWriter = null,
        private readonly string $invocation = 'gesso baseline:diff',
    ) {}

    /**
     * @param list<string> $argv excluding the script name
     *
     * @return DiffOptions
     */
    public static function parseArgv(array $argv): array
    {
        // ArgvParser reads `--allow-growth=` or `=off` as true and a bare
        // `--base` as the string "true". Either would let an empty CI
        // variable grant growth or compare the wrong file, so reject both.
        $strict = [];
        foreach ($argv as $arg) {
            if (!str_starts_with($arg, '--')) {
                continue;
            }
            $option = substr($arg, 2);
            $hasValue = str_contains($option, '=');
            $name = str_replace('-', '_', $hasValue ? explode('=', $option, 2)[0] : $option);
            if ($name === 'allow_growth' && $hasValue) {
                $strict[] = $arg . ' (takes no value)';
            } elseif (!$hasValue && in_array($name, ['base', 'head', 'output_file'], true)) {
                $strict[] = '--' . str_replace('_', '-', $name) . ' (requires a value)';
            }
        }

        $options = ArgvParser::parse($argv, flags: ['allow_growth'], values: ['base', 'head', 'format', 'output_file']);
        $options['invalid_options'] = [...$options['invalid_options'], ...$strict];

        /** @var DiffOptions */
        return $options;
    }

    public static function usage(string $invocation = 'gesso baseline:diff'): string
    {
        return <<<USAGE
            {$invocation} — fail when a baseline file gained entries against a base.

            Usage:
              {$invocation} --base=<path> --head=<path> [options]

            Options:
              --base=<path>        Baseline file as it looks on the base branch.
              --head=<path>        Baseline file as it looks on this branch.
              --allow-growth       List added entries but exit 0. Takes no value. Pass it
                                   only for a change a maintainer approved.
              --format=text|json   Output format (default: text).
              --output-file=<path> Write the report there instead of stdout.
              --help               Show this message.

            Exit codes:
              0  The head baseline has no entry the base lacks, or --allow-growth was given.
              1  The head baseline gained entries; each is listed.
              2  Command-line usage is invalid, a baseline file cannot be read or is not
                 a valid baseline, the two files are different kinds, or the report
                 cannot be written.

            USAGE;
    }

    /** @param DiffOptions $options */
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
        $format = $options['format'] ?? 'text';
        if (!in_array($format, ['text', 'json'], true)) {
            return $this->usageError("Unsupported --format={$format}.");
        }
        foreach (['base', 'head'] as $required) {
            if (($options[$required] ?? '') === '') {
                return $this->usageError("--{$required} is required.");
            }
        }

        /** @var string $basePath */
        $basePath = $options['base'];
        /** @var string $headPath */
        $headPath = $options['head'];
        $outputFile = $options['output_file'] ?? '';
        // Compare the files, not the spellings: `/./`, `..` or a symlink must
        // not let the report overwrite a baseline. An output that does not
        // exist yet cannot be an input that does.
        $outputReal = $outputFile !== '' ? realpath($this->absolutise($outputFile)) : false;
        if ($outputReal !== false && in_array($outputReal, [realpath($this->absolutise($basePath)), realpath($this->absolutise($headPath))], true)) {
            return $this->usageError('--output-file must not be the --base or --head file.');
        }

        try {
            $base = $this->load('base', $basePath);
            $head = $this->load('head', $headPath);
        } catch (InvalidArgumentException $e) {
            return $this->usageError($e->getMessage());
        }

        if ($base::class !== $head::class) {
            return $this->usageError(sprintf(
                '--base is a %s but --head is a %s.',
                self::label($base),
                self::label($head),
            ));
        }

        $added = self::missing($head->sorted(), $base->sorted());
        $removed = self::missing($base->sorted(), $head->sorted());
        $allowGrowth = ($options['allow_growth'] ?? false) === true;
        $fails = $added !== [] && !$allowGrowth;

        $report = $format === 'json'
            ? $this->renderJson($base, $head, $added, $removed, $allowGrowth, $fails)
            : $this->renderText($base, $head, $added, $removed, $allowGrowth);

        try {
            $this->writeReport($report, $outputFile);
        } catch (RuntimeException $e) {
            return $this->usageError($e->getMessage());
        }

        return $fails ? self::EXIT_FAILURE : self::EXIT_OK;
    }

    /**
     * Entries of `$from` that `$other` lacks, in `$from`'s sorted order.
     *
     * @template T of ViolationFingerprint|CoverageBaselineEntry
     *
     * @param list<T> $from
     * @param list<T> $other
     *
     * @return list<T>
     */
    private static function missing(array $from, array $other): array
    {
        $keys = array_flip(array_map(static fn(CoverageBaselineEntry|ViolationFingerprint $entry): string => $entry->key(), $other));

        return array_values(array_filter(
            $from,
            static fn(CoverageBaselineEntry|ViolationFingerprint $entry): bool => !isset($keys[$entry->key()]),
        ));
    }

    private static function label(CoverageBaseline|ViolationBaseline $baseline): string
    {
        return $baseline instanceof ViolationBaseline ? 'violation baseline' : 'coverage baseline';
    }

    /** @throws InvalidArgumentException naming the flag and path of the file that failed */
    private function load(string $flag, string $path): CoverageBaseline|ViolationBaseline
    {
        try {
            $decoded = BaselineFileFormat::decode(BaselineFileFormat::readFile($this->absolutise($path), 'Baseline'), 'Baseline');
            $violations = array_key_exists('baseline_version', $decoded);
            $coverage = array_key_exists('coverage_baseline_version', $decoded);
            // Each parser reads only its own keys, so a document carrying both
            // would be accepted by either; a baseline file is one kind.
            if ($violations && $coverage) {
                throw new InvalidArgumentException('has both "baseline_version" and "coverage_baseline_version"; a baseline file is one kind.');
            }
            if (!$violations && !$coverage) {
                throw new InvalidArgumentException('not a Gesso baseline file: expected "baseline_version" or "coverage_baseline_version".');
            }

            return $violations
                ? ViolationBaselineFile::parseDocument($decoded)
                : CoverageBaselineFile::parseDocument($decoded);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("--{$flag} ({$path}): " . $e->getMessage(), previous: $e);
        }
    }

    /**
     * @param list<CoverageBaselineEntry|ViolationFingerprint> $added
     * @param list<CoverageBaselineEntry|ViolationFingerprint> $removed
     */
    private function renderText(
        CoverageBaseline|ViolationBaseline $base,
        CoverageBaseline|ViolationBaseline $head,
        array $added,
        array $removed,
        bool $allowGrowth,
    ): string {
        $text = sprintf(
            "[Gesso] %s: %s added against the base (%d -> %d entries, %d removed).\n",
            self::label($base),
            match (count($added)) {
                0 => 'no entries',
                1 => '1 entry',
                default => count($added) . ' entries',
            },
            $base->count(),
            $head->count(),
            count($removed),
        );
        if ($added === []) {
            return $text;
        }

        $text .= "\nAdded:\n";
        foreach ($added as $entry) {
            // Entry fields are raw file strings: a newline or control byte
            // could start a fake log line such as a `::error::` command.
            $text .= '  + ' . self::terminalSafe(str_replace("\n", '?', $entry->describe())) . "\n";
        }
        if ($allowGrowth) {
            return $text . "\nGrowth allowed by --allow-growth.\n";
        }

        return $text . "\n" . FailureCatalogue::tag(self::CODE) . sprintf(
            ' A baseline gains entries only by an approved decision. %s and remove the entry; a maintainer can allow intended growth with --allow-growth.' . "\n",
            $base instanceof ViolationBaseline ? 'Fix the listed violation' : 'Cover the listed response with a test',
        );
    }

    /**
     * @param list<CoverageBaselineEntry|ViolationFingerprint> $added
     * @param list<CoverageBaselineEntry|ViolationFingerprint> $removed
     */
    private function renderJson(
        CoverageBaseline|ViolationBaseline $base,
        CoverageBaseline|ViolationBaseline $head,
        array $added,
        array $removed,
        bool $allowGrowth,
        bool $fails,
    ): string {
        $toArray = static fn(CoverageBaselineEntry|ViolationFingerprint $entry): array => $entry->toArray();

        return json_encode([
            'schema_version' => self::JSON_SCHEMA_VERSION,
            'tool' => ['name' => ToolVersion::PACKAGE, 'version' => ToolVersion::resolve()],
            'kind' => $base instanceof ViolationBaseline ? 'violations' : 'coverage',
            'summary' => ['base' => $base->count(), 'head' => $head->count(), 'added' => count($added), 'removed' => count($removed)],
            'allow_growth' => $allowGrowth,
            'code' => $fails ? self::CODE : null,
            'docs_url' => $fails ? FailureCatalogue::docsUrl(self::CODE) : null,
            'added' => array_map($toArray, $added),
            'removed' => array_map($toArray, $removed),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }
}
