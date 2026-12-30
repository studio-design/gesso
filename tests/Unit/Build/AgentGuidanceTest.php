<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Build;

use const PHP_BINARY;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\PHPUnit\ConsoleOutput;

use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function file_get_contents;
use function implode;
use function preg_match_all;

/**
 * Issue #786: agents act on these texts without checking them, so a command or
 * setting that no longer exists sends them the wrong way.
 */
final class AgentGuidanceTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function provideGuidance_names_only_what_existsCases(): iterable
    {
        yield 'agents page' => ['docs/agents.md'];
        yield 'context7' => ['context7.json'];
    }

    #[Test]
    #[DataProvider('provideGuidance_names_only_what_existsCases')]
    public function guidance_names_only_what_exists(string $file): void
    {
        $root = dirname(__DIR__, 3);
        $text = (string) file_get_contents($root . '/' . $file);

        foreach (self::found('~vendor/bin/gesso [^`]+~', $text) as $command) {
            [, $name, $arguments] = explode(' ', $command . ' ', 3);
            $help = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/gesso') . ' ' . escapeshellarg($name) . ' --help', $help, $exit);
            $this->assertSame(0, $exit, $command);
            preg_match_all('~--[a-z-]+~', $arguments, $options);
            foreach ($options[0] as $option) {
                $this->assertStringContainsString($option, implode("\n", $help), $command);
            }
        }

        foreach (self::found('~(?<=`)[a-z_]+(?:\.[a-z_]+)+(?=`)~', $text) as $setting) {
            if ($setting !== 'gesso.php' && $setting !== 'phpunit.xml') {
                $this->assertFalse(GessoConfig::defaults()->has($setting)); // throws for a name it does not know
            }
        }

        foreach (self::found('~GSO\d{3}~', $text) as $code) {
            $this->assertNotNull(FailureCatalogue::find($code), $code);
        }

        preg_match_all('~GESSO_CONSOLE_OUTPUT=(\w+)~', $text, $modes);
        foreach ($modes[1] as $mode) {
            $this->assertNotNull(ConsoleOutput::tryFrom($mode), $mode);
        }
    }

    /** @return list<string> */
    private static function found(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $matches);
        self::assertNotSame([], $matches[0], $pattern);

        return $matches[0];
    }
}
