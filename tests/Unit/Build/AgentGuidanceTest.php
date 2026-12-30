<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Build;

use const PHP_BINARY;
use const PREG_SET_ORDER;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Symfony\Component\Yaml\Yaml;

use function array_map;
use function basename;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function glob;
use function implode;
use function preg_match;
use function preg_match_all;
use function preg_split;
use function strlen;

/**
 * Issues #785 and #786: agents act on these texts without checking them, so a command or
 * setting that no longer exists sends them the wrong way.
 */
final class AgentGuidanceTest extends TestCase
{
    private const string SKILL = 'resources/boost/skills/gesso-openapi-contract-testing/SKILL.md';

    /** @return iterable<string, array{string}> */
    public static function provideGuidance_names_only_what_existsCases(): iterable
    {
        yield 'agents page' => ['docs/agents.md'];
        yield 'context7' => ['context7.json'];
        yield 'skill' => [self::SKILL];
    }

    #[Test]
    #[DataProvider('provideGuidance_names_only_what_existsCases')]
    public function guidance_names_only_what_exists(string $file): void
    {
        $root = dirname(__DIR__, 3);
        $text = (string) file_get_contents($root . '/' . $file);

        // Up to the next command, so an option in a code span of its own counts too.
        foreach (self::found('~vendor/bin/gesso (?:(?!vendor/bin/gesso |php artisan gesso:).)+~', $text) as $command) {
            [, $name] = preg_split('~[ `]~', $command);
            $help = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/gesso') . ' ' . escapeshellarg($name) . ' --help', $help, $exit);
            $this->assertSame(0, $exit, $command);
            preg_match_all('~--[a-z-]+~', $command, $options);
            foreach ($options[0] as $option) {
                $this->assertMatchesRegularExpression("~{$option}(?![a-z-])~", implode("\n", $help), $command);
            }
        }

        $artisan = implode('', array_map(file_get_contents(...), (array) glob($root . '/src/Laravel/Commands/*.php')));
        preg_match_all('~php artisan (gesso:[a-z-]+)((?:(?!vendor/bin/gesso |php artisan gesso:).)*)~', $text, $commands, PREG_SET_ORDER);
        foreach ($commands as [$command, $name, $arguments]) {
            $this->assertSame(1, preg_match("~signature = '" . $name . "\\n([^']+)'~", $artisan, $signature), $command);
            preg_match_all('~--[a-z-]+~', $arguments, $options);
            foreach ($options[0] as $option) {
                $this->assertMatchesRegularExpression("~{{$option}(?![a-z-])~", $signature[1], $command);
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

    /** Agents only load a skill whose name is its folder's: https://agentskills.io/specification */
    #[Test]
    public function the_skill_can_be_loaded_and_names_pages_that_ship(): void
    {
        $root = dirname(__DIR__, 3);
        $text = (string) file_get_contents($root . '/' . self::SKILL);

        $this->assertSame(1, preg_match('~\A---\n(.+?)\n---\n~s', $text, $frontmatter));
        $fields = Yaml::parse($frontmatter[1]);
        $this->assertSame(basename(dirname(self::SKILL)), $fields['name']);
        $this->assertNotEmpty($fields['description']);
        $this->assertLessThanOrEqual(1024, strlen($fields['description']));

        foreach (self::found('~\bdocs/[\w./-]+\.md~', $text) as $page) {
            $this->assertFileExists($root . '/' . $page);
            $this->assertDoesNotMatchRegularExpression('~^docs/(?:research|superpowers|public)/~', $page);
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
