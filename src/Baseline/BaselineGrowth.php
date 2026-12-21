<?php

declare(strict_types=1);

namespace Studio\Gesso\Baseline;

use const ARRAY_FILTER_USE_BOTH;
use const SORT_STRING;

use InvalidArgumentException;
use Studio\Gesso\Internal\AgentEnvironment;
use Studio\Gesso\Internal\TerminalText;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function file_exists;
use function implode;
use function is_file;
use function ksort;
use function sprintf;
use function str_replace;

/**
 * What a baseline regeneration changed, compared as sets against the file it
 * replaces (issues #739, #791).
 *
 * An agent asked to make a suite green can run `GESSO_BASELINE_GENERATE=1`
 * and turn every failure into a known violation. Under a detected agent each
 * successful regeneration prints a warning naming what the new file accepts
 * that the old one did not. The warning is advisory; `gesso baseline:diff`
 * is the gate.
 *
 * Call the `agent*Warning()` methods before the write (they read the file
 * being replaced) and print the result only after the write succeeded.
 *
 * @internal Implementation of the regeneration warning and `baseline:diff`.
 *
 * @phpstan-import-type RuleBaselineEntry from RuleBaselineFile
 */
final class BaselineGrowth
{
    private const LIST_CAP = 20;
    private const CLOSING = "  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.\n";

    private function __construct() {}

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
    public static function added(array $from, array $other): array
    {
        $keys = array_flip(array_map(static fn(CoverageBaselineEntry|ViolationFingerprint $entry): string => $entry->key(), $other));

        return array_values(array_filter(
            $from,
            static fn(CoverageBaselineEntry|ViolationFingerprint $entry): bool => !isset($keys[$entry->key()]),
        ));
    }

    /**
     * The warning for regenerating the violation or coverage baseline at
     * `$path` as `$after`, or `null` when no coding agent is detected (no file
     * is read then).
     */
    public static function agentWarning(string $path, CoverageBaseline|ViolationBaseline $after): ?string
    {
        if (!AgentEnvironment::detected()) {
            return null;
        }

        $violations = $after instanceof ViolationBaseline;
        $head = sprintf(
            '[Gesso] WARNING: a coding agent regenerated the %s baseline %s: ',
            $violations ? 'violation' : 'coverage',
            $path,
        );

        $missing = !file_exists($path);
        if ($missing) {
            $before = $violations ? new ViolationBaseline() : new CoverageBaseline();
        } else {
            try {
                // A FIFO or device would block or mislead the read.
                if (!is_file($path)) {
                    throw new InvalidArgumentException('not a regular file');
                }
                $before = $violations ? ViolationBaselineFile::read($path) : CoverageBaselineFile::read($path);
            } catch (InvalidArgumentException) {
                return $head . self::unreadable(self::count($after->count(), 'entry', 'entries'));
            }
        }

        $added = self::added($after->sorted(), $before->sorted());
        $text = $head . sprintf(
            "%s added (%s%d -> %d entries%s).\n",
            $added === [] ? 'no entries' : self::count(count($added), 'entry', 'entries'),
            $missing ? 'no previous file, ' : '',
            $before->count(),
            $after->count(),
            $missing ? '' : sprintf(', %d removed', count(self::added($before->sorted(), $after->sorted()))),
        );
        if ($added !== []) {
            $text .= $violations
                ? "  Each added entry turns a failing contract check into a known violation:\n"
                : "  Each added entry lets a declared response stay untested:\n";
            $text .= self::listing(array_map(static fn(CoverageBaselineEntry|ViolationFingerprint $entry): string => '+ ' . $entry->describe(), $added), $path);
        }

        return $text . self::CLOSING;
    }

    /**
     * The warning for regenerating the enum binding baseline at `$path` as
     * `$after`, or `null` when no coding agent is detected. A removed or
     * re-pointed binding is what GSO408 would have failed on, an added one
     * what GSO409 reports.
     *
     * @param array<string, string> $after enum FQCN => spec pointer
     */
    public static function agentEnumWarning(string $path, array $after): ?string
    {
        if (!AgentEnvironment::detected()) {
            return null;
        }

        $head = sprintf('[Gesso] WARNING: a coding agent regenerated the enum binding baseline %s: ', $path);

        $missing = !file_exists($path);
        $before = [];
        if (!$missing) {
            try {
                if (!is_file($path)) {
                    throw new InvalidArgumentException('not a regular file');
                }
                $before = EnumBindingBaselineFile::read($path);
            } catch (InvalidArgumentException) {
                return $head . self::unreadable(self::count(count($after), 'binding', 'bindings'));
            }
        }

        ksort($after, SORT_STRING);
        ksort($before, SORT_STRING);
        $removed = array_diff_key($before, $after);
        $repointed = array_filter(
            array_intersect_key($after, $before),
            static fn(string $pointer, string $enum): bool => $pointer !== $before[$enum],
            ARRAY_FILTER_USE_BOTH,
        );
        $added = array_diff_key($after, $before);

        $counts = array_filter([
            $removed === [] ? '' : count($removed) . ' removed',
            $repointed === [] ? '' : count($repointed) . ' re-pointed',
            $added === [] ? '' : count($added) . ' added',
        ]);
        $text = $head . sprintf(
            "%s (%s%d -> %d bindings).\n",
            $counts === [] ? 'no bindings changed' : implode(', ', $counts),
            $missing ? 'no previous file, ' : '',
            count($before),
            count($after),
        );
        if ($counts === []) {
            return $text . self::CLOSING;
        }

        $lines = [];
        foreach ($removed as $enum => $pointer) {
            $lines[] = "- {$enum} (was {$pointer})";
        }
        foreach ($repointed as $enum => $pointer) {
            $lines[] = "~ {$enum}: {$before[$enum]} -> {$pointer}";
        }
        foreach ($added as $enum => $pointer) {
            $lines[] = "+ {$enum} -> {$pointer}";
        }

        return $text
            . "  GSO408 no longer reports a removed or re-pointed binding, nor GSO409 an added one:\n"
            . self::listing($lines, $path)
            . self::CLOSING;
    }

    /**
     * The warning for regenerating the rule baseline at `$path`, or `null`
     * when no coding agent is detected.
     *
     * @param array<string, RuleBaselineEntry> $after by {@see RuleBaselineFile::key()}
     */
    public static function agentRuleWarning(string $path, array $after): ?string
    {
        if (!AgentEnvironment::detected()) {
            return null;
        }

        $head = sprintf('[Gesso] WARNING: a coding agent regenerated the rule baseline %s: ', $path);
        $missing = !file_exists($path);
        $before = [];
        if (!$missing) {
            try {
                if (!is_file($path)) {
                    throw new InvalidArgumentException('not a regular file');
                }
                $before = RuleBaselineFile::read($path);
            } catch (InvalidArgumentException) {
                return $head . self::unreadable(self::count(count($after), 'entry', 'entries'));
            }
        }

        $added = array_diff_key($after, $before);
        $text = $head . sprintf(
            "%s added (%s%d -> %d entries%s).\n",
            $added === [] ? 'no entries' : self::count(count($added), 'entry', 'entries'),
            $missing ? 'no previous file, ' : '',
            count($before),
            count($after),
            $missing ? '' : sprintf(', %d removed', count(array_diff_key($before, $after))),
        );
        if ($added !== []) {
            $text .= "  Each added entry accepts a rule and a schema that disagree:\n" . self::listing(array_map(
                static fn(array $entry): string => sprintf('+ [%s] %s %s %s %s keyword=%s', $entry['spec'], $entry['method'], $entry['openapi_path'], $entry['location'], $entry['field'], $entry['keyword']),
                array_values($added),
            ), $path);
        }

        return $text . self::CLOSING;
    }

    private static function unreadable(string $written): string
    {
        return "the previous file could not be read, so the comparison is unavailable; {$written} written.\n" . self::CLOSING;
    }

    private static function count(int $n, string $one, string $many): string
    {
        return $n === 1 ? "1 {$one}" : "{$n} {$many}";
    }

    /** @param list<string> $lines */
    private static function listing(array $lines, string $path): string
    {
        $text = '';
        foreach (array_slice($lines, 0, self::LIST_CAP) as $line) {
            // Entry fields are raw file and spec strings: a newline or control
            // byte could start a fake log line such as a `::error::` command.
            $text .= '  ' . TerminalText::safe(str_replace("\n", '?', $line)) . "\n";
        }
        $more = count($lines) - self::LIST_CAP;
        if ($more > 0) {
            $text .= "  … and {$more} more; see {$path} for the full list.\n";
        }

        return $text;
    }
}
