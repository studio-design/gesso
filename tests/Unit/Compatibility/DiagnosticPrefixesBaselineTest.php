<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Compatibility;

use const ARRAY_FILTER_USE_KEY;
use const JSON_THROW_ON_ERROR;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_ENCAPSED_AND_WHITESPACE;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Studio\Gesso\Internal\FailureCatalogue;

use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_unique;
use function array_values;
use function dirname;
use function file_get_contents;
use function implode;
use function in_array;
use function is_array;
use function json_decode;
use function ksort;
use function ltrim;
use function preg_match;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function substr_count;
use function token_get_all;

final class DiagnosticPrefixesBaselineTest extends TestCase
{
    #[Test]
    public function diagnostic_prefixes_match_the_v3_inventory(): void
    {
        $fixture = $this->fixture('v3-diagnostic-prefixes.json');
        $sources = $this->sourceFiles();

        // Discovery puts every prefix src/ emits into the accumulator, so one
        // missing from the fixture fails the comparison below.
        $prefixes = array_keys($fixture);
        foreach ($sources as $contents) {
            $prefixes = [...$prefixes, ...self::discoverPrefixes($contents)];
        }
        $prefixes = array_values(array_unique($prefixes));

        /** @var array<string, array<string, positive-int>|array{}> $actual */
        $actual = array_fill_keys($prefixes, []);
        foreach ($sources as $file => $contents) {
            foreach (self::stringLiterals($contents) as $literal) {
                foreach ($prefixes as $prefix) {
                    $count = substr_count($literal, $prefix);
                    if ($count === 0) {
                        continue;
                    }

                    $actual[$prefix][$file] = ($actual[$prefix][$file] ?? 0) + $count;
                }
            }
        }

        ksort($fixture);
        ksort($actual);
        foreach ($fixture as &$files) {
            ksort($files);
        }
        unset($files);
        foreach ($actual as &$files) {
            ksort($files);
        }
        unset($files);

        $this->assertSame($fixture, $actual);
    }

    /**
     * v3 may move an emission between channels (issue #524 moved
     * `ConsoleOutput`'s warnings from `[OpenAPI Coverage]` to `[Gesso]`) but
     * must not retire a channel: every identity-neutral prefix the frozen v2.9
     * inventory records is still emitted somewhere under src/. The v1.9 → v2
     * parity this replaced is a fact about the two frozen files now.
     */
    #[Test]
    public function identity_neutral_prefixes_retain_v2_parity(): void
    {
        $brandedPrefixes = ['[openapi-contract-testing]', '[Gesso]', '[Gesso deprecation]'];
        $v2 = array_filter(
            $this->fixture('v2-diagnostic-prefixes.json'),
            static fn(string $prefix): bool => !in_array($prefix, $brandedPrefixes, true),
            ARRAY_FILTER_USE_KEY,
        );
        $v3 = array_filter(
            $this->fixture('v3-diagnostic-prefixes.json'),
            static fn(string $prefix): bool => !in_array($prefix, $brandedPrefixes, true),
            ARRAY_FILTER_USE_KEY,
        );

        $this->assertSame(
            [],
            array_values(array_diff(array_keys($v2), array_keys($v3))),
            'a v2 identity-neutral prefix disappeared from the v3 inventory',
        );
        foreach ($v3 as $prefix => $files) {
            $this->assertNotSame([], $files, $prefix . ' is no longer emitted anywhere under src/.');
        }
    }

    #[Test]
    public function discovery_reports_a_prefix_absent_from_the_fixture(): void
    {
        $this->assertSame(
            ['[OpenAPI Something New]'],
            self::discoverPrefixes(
                '<?php trigger_error("[OpenAPI Something New] WARNING: x"); $r = "/^[A-Z]+$/"; $a = "#[OpenApiSpec] y"; $l = "[request] z";',
            ),
        );
    }

    /**
     * Every FATAL line carries a failure code (issue #694). The fixture lists
     * what is left: `untagged_lines` only shrinks; `severity_only` counts the
     * statements that pick a severity and leave the code to the message.
     */
    #[Test]
    public function every_fatal_line_carries_a_failure_code(): void
    {
        $actual = ['untagged_lines' => [], 'severity_only' => []];
        foreach ($this->sourceFiles() as $file => $contents) {
            foreach (self::untaggedFatals($contents) as $kind => $count) {
                if ($count > 0) {
                    $actual[$kind][$file] = $count;
                }
            }
        }
        ksort($actual['untagged_lines']);
        ksort($actual['severity_only']);

        $fixture = $this->fixture('v3-untagged-fatal.json');
        unset($fixture['_comment']);

        $this->assertSame($fixture, $actual, 'Put FailureCatalogue::tag() in the statement that writes the FATAL line.');
    }

    #[Test]
    public function the_fatal_guard_sees_a_line_without_a_code(): void
    {
        $this->assertSame(
            ['untagged_lines' => 2, 'severity_only' => 1],
            self::untaggedFatals(
                '<?php w("[Gesso] FATAL: {$e->getMessage()}\n"); w("{$prefix} FATAL: x"); $s = $strict ? \'FATAL\' : \'WARNING\';'
                . 'w(\'[Gesso] FATAL: \' . FailureCatalogue::tag(\'GSO901\') . " x"); w($s ? \'FATAL\' : \'NOTE\', FailureCatalogue::tag(\'GSO404\'));',
            ),
        );
    }

    /** A code nothing emits would be a promise the tool does not keep. */
    #[Test]
    public function every_catalogue_code_is_emitted(): void
    {
        $sources = $this->sourceFiles();
        unset($sources['src/Internal/FailureCatalogue.php']);
        $emitted = implode("\n", $sources);
        foreach (FailureCatalogue::codes() as $code) {
            if (str_starts_with(FailureCatalogue::source($code), 'Emitted by ')) {
                $this->assertStringContainsString("'{$code}'", $emitted);
            }
        }
    }

    /** @return array{untagged_lines: int, severity_only: int} */
    private static function untaggedFatals(string $phpSource): array
    {
        $found = ['untagged_lines' => 0, 'severity_only' => 0];
        $literals = '';
        $code = '';
        foreach ([...token_get_all($phpSource), ';'] as $token) {
            if ($token !== ';') {
                $isLiteral = is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true);
                $literals .= $isLiteral ? $token[1] . "\n" : '';
                $code .= is_array($token) ? $token[1] : $token;

                continue;
            }
            if (!str_contains($code, 'FailureCatalogue::tag(')) {
                $found['untagged_lines'] += substr_count($literals, 'FATAL: ');
                $found['severity_only'] += substr_count($literals, "'FATAL'");
            }
            $literals = $code = '';
        }

        return $found;
    }

    /**
     * A diagnostic channel prefix is a bracketed tag at the very start of a
     * string literal whose first character is an uppercase letter. That
     * excludes regex classes, `#[Attribute]` mentions, `[%s]` placeholders
     * and lowercase location labels such as `[request]`.
     *
     * @return list<string>
     */
    private static function discoverPrefixes(string $phpSource): array
    {
        $prefixes = [];
        foreach (self::stringLiterals($phpSource) as $literal) {
            if (preg_match('/^\[[A-Z][A-Za-z0-9 .$-]*\]/', ltrim($literal, '\'"'), $m) === 1) {
                $prefixes[] = $m[0];
            }
        }

        return $prefixes;
    }

    /** @return list<string> */
    private static function stringLiterals(string $phpSource): array
    {
        $literals = [];
        foreach (token_get_all($phpSource) as $token) {
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                // PHP token text retains the escape in a double-quoted
                // `\$self`; normalize it to the emitted diagnostic prefix.
                $literals[] = str_replace('\\$', '$', $token[1]);
            }
        }

        return $literals;
    }

    /** @return array<string, string> */
    private function sourceFiles(): array
    {
        $projectRoot = dirname(__DIR__, 3);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($projectRoot . '/src'),
        );
        $sources = [];

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            $this->assertIsString($contents);
            $relativePath = 'src/' . $iterator->getSubPathname();
            $sources[$relativePath] = $contents;
        }

        return $sources;
    }

    /** @return array<string, array<string, positive-int>|array{}> */
    private function fixture(string $filename): array
    {
        $contents = file_get_contents(
            dirname(__DIR__, 2) . '/fixtures/compatibility/' . $filename,
        );
        $this->assertIsString($contents);

        /** @var array<string, array<string, positive-int>|array{}> */
        return json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    }
}
