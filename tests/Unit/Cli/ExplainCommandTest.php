<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\ExplainCommand;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;

use function array_column;
use function array_keys;

final class ExplainCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    private string $stdout = '';
    private string $stderr = '';

    #[Test]
    public function explains_one_code_as_text(): void
    {
        $this->assertSame(ExplainCommand::EXIT_OK, $this->explain(['gso212']));

        $this->assertStringStartsWith('GSO212: ', $this->stdout);
        $this->assertStringContainsString('`response.body` with keyword `type`', $this->stdout);
        $this->assertStringContainsString('Docs: https://studio-design.github.io/gesso/3.x/failure-codes#gso212', $this->stdout);
        $this->assertSame('', $this->stderr);
    }

    #[Test]
    public function explains_one_code_as_json(): void
    {
        $this->assertSame(ExplainCommand::EXIT_OK, $this->explain(['GSO401', '--format=json']));

        $document = self::assertMatchesPublishedSchema('explain', $this->stdout);
        $this->assertSame(ExplainCommand::JSON_SCHEMA_VERSION, $document['schema_version']);
        $this->assertSame('GSO401', $document['code']);
        $this->assertSame(
            ['schema_version', 'tool', 'code', 'title', 'summary', 'source', 'causes', 'fix', 'do_not', 'docs_url'],
            array_keys($document),
        );
        $this->assertSame(FailureCatalogue::docsUrl('GSO401'), $document['docs_url']);
    }

    #[Test]
    public function lists_every_code_without_an_argument(): void
    {
        $this->assertSame(ExplainCommand::EXIT_OK, $this->explain(['--format=json']));

        $document = self::assertMatchesPublishedSchema('explain', $this->stdout);
        $this->assertSame(['schema_version', 'tool', 'codes'], array_keys($document));
        $this->assertSame(FailureCatalogue::codes(), array_column($document['codes'], 'code'));

        $this->stdout = '';
        $this->assertSame(ExplainCommand::EXIT_OK, $this->explain([]));
        $this->assertStringContainsString('GSO101  Request path is not in the spec', $this->stdout);
    }

    #[Test]
    public function an_unknown_code_exits_two_and_suggests_close_codes(): void
    {
        $this->assertSame(ExplainCommand::EXIT_USAGE, $this->explain(['GSO2122']));

        $this->assertSame('', $this->stdout);
        $this->assertStringContainsString('Unknown failure code: GSO2122.', $this->stderr);
        $this->assertStringContainsString('Did you mean GSO212', $this->stderr);
    }

    #[Test]
    public function rejects_extra_arguments_and_unknown_formats(): void
    {
        $this->assertSame(ExplainCommand::EXIT_USAGE, $this->explain(['GSO212', 'GSO211']));
        $this->assertStringContainsString('Unknown argument(s): GSO211', $this->stderr);

        $this->stderr = '';
        $this->assertSame(ExplainCommand::EXIT_USAGE, $this->explain(['GSO212', '--format=xml']));
        $this->assertStringContainsString('Unsupported --format=xml.', $this->stderr);
    }

    /** @param list<string> $argv */
    private function explain(array $argv): int
    {
        $command = new ExplainCommand(
            stdoutWriter: function (string $message): void {
                $this->stdout .= $message;
            },
            stderrWriter: function (string $message): void {
                $this->stderr .= $message;
            },
        );

        return $command->run(ExplainCommand::parseArgv($argv));
    }
}
