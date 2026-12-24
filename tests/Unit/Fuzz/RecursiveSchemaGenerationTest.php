<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const JSON_THROW_ON_ERROR;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\FuzzExportCommand;
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\OpenApiContractChecks;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;
use Studio\Gesso\OpenApiFakeResponse;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\RecursiveSchemaNotGenerated;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;

use function array_column;
use function array_map;
use function bin2hex;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

final class RecursiveSchemaGenerationTest extends TestCase
{
    use RemovesDirectories;

    private const REASON = 'RecursiveSchema: cases for api.json#/components/schemas/Node are not generated.';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gesso-recursive-fuzz-' . bin2hex(random_bytes(6));
        mkdir($this->dir);

        $node = ['$ref' => '#/components/schemas/Node'];
        $content = static fn(array $schema): array => ['application/json' => ['schema' => $schema]];
        $responses = static fn(array $schema): array => ['200' => ['description' => 'ok', 'content' => $content($schema)]];
        file_put_contents($this->dir . '/api.json', json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => [
                '/body' => ['post' => ['operationId' => 'body', 'requestBody' => ['content' => $content($node)], 'responses' => $responses($node)]],
                '/query' => ['get' => ['operationId' => 'query', 'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'object', 'properties' => ['node' => $node]]]], 'responses' => $responses(['type' => 'string'])]],
                // Recursive only through the subtype the discriminator maps to.
                '/mapped' => ['get' => ['operationId' => 'mapped', 'responses' => $responses(['type' => 'object', 'discriminator' => ['propertyName' => 'kind', 'mapping' => ['n' => '#/components/schemas/Node']]])]],
                '/plain' => ['get' => ['operationId' => 'plain', 'responses' => $responses(['type' => 'string'])]],
            ],
            'components' => ['schemas' => ['Node' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'next' => $node]]]],
        ], JSON_THROW_ON_ERROR));
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->dir);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        $this->removeDir($this->dir);
    }

    /** @return iterable<string, array{Closure(): mixed}> */
    public static function provideA_single_call_throwsCases(): iterable
    {
        yield 'request body' => [static fn() => OpenApiEndpointExplorer::explore('api', 'POST', '/body', 1)];
        yield 'invalid request' => [static fn() => OpenApiEndpointExplorer::exploreInvalid('api', 'POST', '/body', [4], 1)];
        yield 'parameter' => [static fn() => OpenApiEndpointExplorer::explore('api', 'GET', '/query', 1)];
        yield 'response' => [static fn() => OpenApiResponseExplorer::explore('api', 'POST', '/body', 200)];
        yield 'component' => [static fn() => OpenApiResponseExplorer::exploreComponent('api', 'Node')];
        yield 'discriminator target' => [static fn() => OpenApiResponseExplorer::explore('api', 'GET', '/mapped', 200)];
        yield 'fake response' => [static fn() => OpenApiFakeResponse::for('api', 'POST', '/body', 200)];
    }

    /** @param Closure(): mixed $call */
    #[Test]
    #[DataProvider('provideA_single_call_throwsCases')]
    public function a_single_call_throws(Closure $call): void
    {
        $this->expectException(RecursiveSchemaNotGenerated::class);
        $this->expectExceptionMessage(self::REASON);

        $call();
    }

    #[Test]
    public function a_whole_document_run_lists_the_skip_and_goes_on(): void
    {
        $sent = [];
        $summary = OpenApiSpecExplorer::explore('api', 1, 1)
            ->dispatchUsing(static function ($case) use (&$sent): null {
                $sent[] = $case->matchedPath;

                return null;
            })
            ->assertResponses();

        $this->assertSame(['/mapped', '/plain'], $sent);
        $this->assertSame([self::REASON, self::REASON], array_column(array_map(static fn($skip): array => ['reason' => $skip->reason], $summary->skips), 'reason'));
    }

    #[Test]
    public function contract_checks_list_the_skip_and_go_on(): void
    {
        $summary = OpenApiContractChecks::run('api')
            ->checks([ContractCheck::PositiveDataAcceptance])
            ->dispatchUsing(static fn(): int => 200)
            ->report();

        $this->assertContains(self::REASON, array_map(static fn($skip): string => $skip->reason, $summary->skips));
        $this->assertGreaterThan(0, $summary->dispatchedProbes);
    }

    #[Test]
    public function a_round_trip_lists_the_skip_and_goes_on(): void
    {
        $identity = static fn($value) => $value;
        $summary = OpenApiResponseExplorer::exploreSpec('api')
            ->mapResponse('query', 200, static fn($case) => $case->body, $identity)
            ->mapResponse('plain', 200, static fn($case) => $case->body, $identity)
            ->mapResponse('body', 200, static fn($case) => $case->body, $identity)
            ->mapResponse('mapped', 200, static fn($case) => $case->body, $identity)
            ->assertRoundTrips();

        $this->assertSame(2, $summary->executedResponses);
        $this->assertSame(['POST /body', 'GET /mapped'], array_map(static fn($skip): string => $skip->operation->method . ' ' . $skip->operation->path, $summary->skips));
    }

    #[Test]
    public function the_export_lists_the_skips_and_exits_zero(): void
    {
        $stdout = '';
        $command = new FuzzExportCommand(
            static function (string $out) use (&$stdout): void {
                $stdout .= $out;
            },
            static function (string $err): void {},
        );

        $exit = $command->run(FuzzExportCommand::parseArgv(['--spec=' . $this->dir . '/api.json']));

        $this->assertSame(0, $exit);
        /** @var array{skips: list<array{reason: string}>} $document */
        $document = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $this->assertContains(self::REASON, array_column($document['skips'], 'reason'));
    }
}
