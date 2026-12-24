<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const JSON_THROW_ON_ERROR;

use Closure;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\FuzzExportCommand;
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\OpenApiContractChecks;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\GeneratedResponseCase;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;
use Studio\Gesso\Fuzz\RecursiveSchemaNotGenerated;
use Studio\Gesso\OpenApiFakeResponse;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;

use function array_column;
use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function bin2hex;
use function file_put_contents;
use function in_array;
use function json_decode;
use function json_encode;
use function max;
use function mkdir;
use function random_bytes;
use function sort;
use function strlen;
use function sys_get_temp_dir;

final class RecursiveSchemaGenerationTest extends TestCase
{
    use RemovesDirectories;

    private const NODE = ['$ref' => '#/components/schemas/Node'];
    private const ENDLESS = 'RecursiveSchema: no finite value exists for api.json#/components/schemas/Endless: a required member leads back to it at every depth.';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gesso-recursive-fuzz-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->dir);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        $this->removeDir($this->dir);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1?: string}> the component schemas, `Node` among them, and the only version they are for */
    public static function provideCases_satisfy_the_recursive_schemaCases(): iterable
    {
        $name = ['type' => 'string', 'minLength' => 1];
        $object = static fn(array $properties, array $required = []): array => ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
        $list = static fn(array $extra = []): array => ['type' => 'array', 'items' => self::NODE] + $extra;

        yield 'optional property' => [['Node' => $object(['name' => $name, 'next' => self::NODE], ['name'])]];
        yield 'required list' => [['Node' => $object(['name' => $name, 'children' => $list()], ['name', 'children'])]];
        yield 'list of at least one, or a leaf' => [['Node' => ['oneOf' => [$name, $list(['minItems' => 1])]]]];
        yield 'map' => [['Node' => ['type' => 'object', 'additionalProperties' => self::NODE]]];
        yield 'closed object' => [['Node' => $object(['next' => self::NODE], []) + ['additionalProperties' => false]]];
        yield 'nullable' => [['Node' => $object(['next' => ['nullable' => true, 'allOf' => [self::NODE]]], ['next'])], '3.0.3'];
        yield 'null or itself' => [['Node' => $object(['next' => ['anyOf' => [self::NODE, ['type' => 'null']]]], ['next'])], '3.1.0'];
        yield 'null or an object that needs the next' => [['Node' => ['type' => ['object', 'null']] + $object(['next' => self::NODE], ['next'])], '3.1.0'];
        yield 'a string or an object that needs the next' => [['Node' => ['type' => ['object', 'string']] + $object(['next' => self::NODE], ['next'])], '3.1.0'];
        yield 'a number or a list that needs the next' => [['Node' => ['type' => ['array', 'number'], 'minItems' => 1, 'items' => self::NODE]], '3.1.0'];
        yield 'required apart from a member that recurs itself' => [[
            'Node' => ['allOf' => [['type' => 'object', 'required' => ['owner']], ['$ref' => '#/components/schemas/Base']]],
            'Base' => $object(['owner' => ['$ref' => '#/components/schemas/Owner'], 'children' => $list()]),
            'Owner' => $object(['name' => $name, 'manager' => ['$ref' => '#/components/schemas/Owner']]),
        ]];
        yield 'required apart from the members it names' => [[
            'Node' => ['allOf' => [['$ref' => '#/components/schemas/Base'], ['type' => 'object', 'required' => ['id', 'name']]]],
            'Base' => $object(['id' => ['type' => 'integer'], 'name' => $name, 'children' => $list()]),
        ]];
        yield 'a member the reference asks for' => [['Node' => $object(['name' => $name, 'note' => $name, 'next' => ['allOf' => [self::NODE, ['type' => 'object', 'required' => ['note']]]]], ['name'])]];
        yield 'as many members as the reference counts' => [['Node' => $object(['name' => $name, 'note' => $name, 'next' => ['allOf' => [self::NODE, ['type' => 'object', 'minProperties' => 2]]]], ['name'])]];
        yield 'keywords beside the reference' => [['Node' => $object(['name' => $name, 'next' => self::NODE + ['minProperties' => 1]], ['name'])], '3.1.0'];
        yield 'tuple' => [['Node' => ['type' => 'array', 'prefixItems' => [$name, self::NODE]]], '3.1.0'];
        yield 'tuple with a rest' => [['Node' => ['type' => 'array', 'prefixItems' => [$name], 'items' => self::NODE, 'minItems' => 1]], '3.1.0'];
        yield 'dependent schema' => [['Node' => $object(['kind' => $name]) + ['dependentSchemas' => ['kind' => $object(['next' => self::NODE])]]], '3.1.0'];
        yield 'through another schema' => [[
            'Node' => $object(['name' => $name, 'page' => ['$ref' => '#/components/schemas/Page']], ['name']),
            'Page' => $object(['total' => ['type' => 'integer', 'minimum' => 1], 'items' => $list()], ['total', 'items']),
        ]];
        yield 'through a wrapper outside the cycle' => [[
            'Node' => $object(['tree' => ['$ref' => '#/components/schemas/Tree'], 'label' => ['$ref' => '#/components/schemas/Label']], ['tree']),
            'Tree' => $object(['label' => ['$ref' => '#/components/schemas/Label'], 'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tree']]], ['label', 'children']),
            'Label' => $object(['text' => $name], ['text']),
        ]];
        yield 'filter' => [['Node' => ['oneOf' => [
            $object(['field' => $name, 'value' => ['type' => 'integer']], ['field', 'value']),
            $object(['and' => $list(['minItems' => 1])], ['and']),
            $object(['not' => self::NODE], ['not']),
        ]]]];
        yield 'subtypes by discriminator' => [[
            'Node' => $object(['kind' => $name], ['kind']) + ['discriminator' => ['propertyName' => 'kind', 'mapping' => ['leaf' => '#/components/schemas/Leaf', 'group' => '#/components/schemas/Group']]],
            'Leaf' => $object(['kind' => $name, 'size' => ['type' => 'integer']], ['kind', 'size']),
            'Group' => $object(['kind' => $name, 'members' => $list(['minItems' => 1])], ['kind', 'members']),
        ]];
    }

    /** @return iterable<string, array{Closure(): mixed}> */
    public static function provideA_schema_without_a_finite_value_throwsCases(): iterable
    {
        yield 'request body' => [static fn() => OpenApiEndpointExplorer::explore('api', 'POST', '/endless', 1)];
        yield 'invalid request' => [static fn() => OpenApiEndpointExplorer::exploreInvalid('api', 'POST', '/endless', [4], 1)];
        yield 'parameter' => [static fn() => OpenApiEndpointExplorer::explore('api', 'GET', '/query', 1)];
        yield 'response' => [static fn() => OpenApiResponseExplorer::explore('api', 'POST', '/endless', 200)];
        yield 'component' => [static fn() => OpenApiResponseExplorer::exploreComponent('api', 'Endless')];
        yield 'fake response' => [static fn() => OpenApiFakeResponse::for('api', 'POST', '/endless', 200)];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideA_whole_document_run_skips_a_recursive_schema_the_generators_do_not_supportCases(): iterable
    {
        yield 'a required member it does not describe' => [['type' => 'object', 'required' => ['undeclared'], 'properties' => ['next' => self::NODE]]];
        yield 'a pattern' => [['type' => 'object', 'required' => ['code'], 'properties' => ['code' => ['type' => 'string', 'pattern' => '(?=a)b?c'], 'next' => self::NODE]]];
    }

    /** @param array<string, mixed> $schemas */
    #[Test]
    #[DataProvider('provideCases_satisfy_the_recursive_schemaCases')]
    public function cases_satisfy_the_recursive_schema(array $schemas, ?string $version = null): void
    {
        foreach ($version === null ? ['3.0.3', '3.1.0'] : [$version] as $version) {
            $this->write($version, $schemas);

            foreach (OpenApiEndpointExplorer::explore('api', 'POST', '/node', 6, 1) as $case) {
                $this->assertSame('', self::sent($case)->errorMessage(), $version);
            }
            foreach (OpenApiEndpointExplorer::exploreInvalid('api', 'POST', '/node', [4], 12, 1) as $case) {
                $violated = array_map(static fn($issue): ?string => $issue->keyword, self::sent($case)->issues());
                $this->assertNotSame([], $violated, $version . ' ' . json_encode($case->body));
                // A composition is reported through its branches, a missing body without a keyword.
                if (!in_array($case->targetKeyword, ['allOf', 'anyOf', 'oneOf'], true) && $violated !== [null]) {
                    $this->assertContains($case->targetKeyword, $violated, $version . ' ' . $case->targetPointer);
                }
            }

            $received = [
                ...array_map(static fn(GeneratedResponseCase $case): mixed => $case->body, OpenApiResponseExplorer::explore('api', 'POST', '/node', 200, seed: 1, extraCases: 3)->cases),
                ...array_map(static fn(GeneratedResponseCase $case): mixed => $case->body, OpenApiResponseExplorer::exploreComponent('api', 'Node', 1, 3)->cases),
                OpenApiFakeResponse::for('api', 'POST', '/node', 200)->body(),
            ];
            foreach ($received as $body) {
                $result = (new OpenApiResponseValidator())->validate('api', 'POST', '/node', 200, DecodedBody::fromJsonValue(json_decode((string) json_encode($body))), 'application/json');
                $this->assertSame('', $result->errorMessage(), $version);
            }
        }
    }

    #[Test]
    public function a_reference_becomes_the_shortest_form_of_its_target(): void
    {
        $this->write('3.1.0', ['Node' => [
            'type' => 'object',
            'required' => ['id', 'children'],
            'properties' => ['id' => ['const' => 7], 'parent' => self::NODE, 'children' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 1, 'items' => ['anyOf' => [self::NODE, ['type' => 'null']]]]],
        ]]);

        $bodies = array_map(static fn(GeneratedResponseCase $case): array => $case->bodyAsArray(), OpenApiResponseExplorer::explore('api', 'POST', '/node', 200, seed: 1)->cases);

        // `parent` can be left out, so the form has none; a child has to be there, and `null` is the short one.
        $form = ['id' => 7, 'children' => [null]];
        $below = array_merge(array_column($bodies, 'parent'), ...array_column($bodies, 'children'));
        $this->assertContains($form, $below);
        $this->assertSame([], array_filter($below, static fn(mixed $node): bool => $node !== $form && $node !== null));
    }

    #[Test]
    public function each_alternative_of_the_first_recursive_schema_and_its_members_has_a_case(): void
    {
        $many = [];
        for ($i = 0; $i < 300; $i++) {
            $many['m' . $i] = ['type' => 'string'];
        }
        $schemas = ['Node' => ['type' => 'object', 'properties' => [
            'next' => self::NODE,
            'owner' => ['oneOf' => [['type' => 'string'], ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string'], ...$many]]]],
            'parts' => ['type' => 'array', 'items' => ['oneOf' => [['type' => 'integer'], ['type' => 'boolean'], self::NODE]]],
        ]]];
        $this->write('3.1.0', $schemas);

        $cases = OpenApiResponseExplorer::explore('api', 'POST', '/node', 200, seed: 1)->cases;

        $pinned = array_values(array_unique(array_map(static fn(GeneratedResponseCase $case): string => (string) $case->pinnedBranch, $cases)));
        sort($pinned);
        $this->assertSame([
            '/properties/next@0', '/properties/next@1',
            '/properties/owner/oneOf@0', '/properties/owner/oneOf@1', '/properties/owner@0', '/properties/owner@1',
            '/properties/parts/items/oneOf@0', '/properties/parts/items/oneOf@1', '/properties/parts/items/oneOf@2', '/properties/parts@0', '/properties/parts@1',
        ], $pinned);

        // The bound holds for what the guarantee covers.
        $schemas['Node']['properties'] += $many;
        $this->write('3.1.0', $schemas);
        $this->expectException(RecursiveSchemaNotGenerated::class);
        $this->expectExceptionMessage('RecursiveSchema: no case could be generated. Choice-point enumeration exceeded the maximum of 256 choice points.');
        OpenApiResponseExplorer::explore('api', 'POST', '/node', 200);
    }

    #[Test]
    public function a_schema_that_grows_too_large_throws(): void
    {
        $schemas = ['Node' => ['type' => 'object', 'properties' => ['next' => self::NODE, 'n0' => ['$ref' => '#/components/schemas/N0']]]];
        for ($i = 0; $i < 17; $i++) {
            $below = ['$ref' => '#/components/schemas/N' . ($i + 1)];
            $schemas['N' . $i] = ['type' => 'object', 'properties' => ['a' => $below, 'b' => $below]];
        }
        $schemas['N17'] = ['type' => 'string'];
        $this->write('3.1.0', $schemas);

        $this->expectException(RecursiveSchemaNotGenerated::class);
        $this->expectExceptionMessage('RecursiveSchema: written out for generation, the schema has more than 100000 parts.');

        OpenApiResponseExplorer::explore('api', 'POST', '/node', 200);
    }

    #[Test]
    public function schemas_that_all_refer_to_each_other_stay_small(): void
    {
        $schemas = [];
        for ($i = 0; $i < 30; $i++) {
            $schemas[$i === 0 ? 'Node' : 'N' . $i] = ['type' => 'object', 'properties' => []];
        }
        foreach ($schemas as $from => $_) {
            foreach ($schemas as $to => $__) {
                $schemas[$from]['properties']['to' . $to] = ['$ref' => '#/components/schemas/' . $to];
            }
        }
        $this->write('3.1.0', $schemas);

        $cases = OpenApiResponseExplorer::explore('api', 'POST', '/node', 200)->cases;

        $this->assertLessThan(1000, max(array_map(static fn(GeneratedResponseCase $case): int => strlen((string) json_encode($case->body)), $cases)));
    }

    #[Test]
    public function an_sdk_may_add_what_the_short_form_leaves_out(): void
    {
        $this->write('3.1.0', ['Node' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string'], 'next' => ['type' => 'object', 'additionalProperties' => self::NODE]]]]);
        $case = OpenApiResponseExplorer::explore('api', 'POST', '/node', 200)->cases[0];
        /** @var array{next: array<string, mixed>} $body */
        $body = $case->bodyAsArray();

        $body['next']['added'] = ['name' => 'x', 'next' => ['deeper' => ['name' => 'y']]];
        $case->assertRoundTrip($body);

        $body['next']['added'] = ['name' => 'x', 'next' => ['deeper' => ['name' => 1]]];
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('SDK round trip does not satisfy the resolved response schema.');
        $case->assertRoundTrip($body);
    }

    /** @param Closure(): mixed $call */
    #[Test]
    #[DataProvider('provideA_schema_without_a_finite_value_throwsCases')]
    public function a_schema_without_a_finite_value_throws(Closure $call): void
    {
        $this->writeEndless();

        $this->expectException(RecursiveSchemaNotGenerated::class);
        $this->expectExceptionMessage(self::ENDLESS);

        $call();
    }

    #[Test]
    public function a_member_that_another_part_requires_can_be_endless_too(): void
    {
        $this->write('3.1.0', ['Node' => ['allOf' => [['required' => ['next']], ['type' => 'object', 'properties' => ['next' => self::NODE]]]]]);

        $this->expectException(RecursiveSchemaNotGenerated::class);
        $this->expectExceptionMessage('RecursiveSchema: no finite value exists for api.json#/components/schemas/Node: ');

        OpenApiResponseExplorer::explore('api', 'POST', '/node', 200);
    }

    #[Test]
    public function an_endless_schema_with_keywords_beside_its_reference_is_named_too(): void
    {
        $this->write('3.1.0', ['Node' => ['type' => 'object', 'required' => ['next'], 'properties' => ['next' => self::NODE + ['minProperties' => 1]]]]);

        $this->expectException(RecursiveSchemaNotGenerated::class);
        $this->expectExceptionMessage('RecursiveSchema: no finite value exists for Node: ');

        OpenApiResponseExplorer::explore('api', 'POST', '/node', 200);
    }

    #[Test]
    public function a_marker_the_document_brought_along_takes_no_case_away(): void
    {
        $node = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'string']]];
        $this->write('3.1.0', ['Node' => $node + [OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION => true]]);

        $this->assertCount(4, OpenApiResponseExplorer::explore('api', 'POST', '/node', 200));
    }

    /** @param array<string, mixed> $node */
    #[Test]
    #[DataProvider('provideA_whole_document_run_skips_a_recursive_schema_the_generators_do_not_supportCases')]
    public function a_whole_document_run_skips_a_recursive_schema_the_generators_do_not_support(array $node): void
    {
        $this->write('3.1.0', ['Node' => $node]);

        $requests = OpenApiSpecExplorer::explore('api', 1, 1)->dispatchUsing(static fn(): null => null)->assertResponses();
        $responses = OpenApiResponseExplorer::exploreSpec('api')
            ->mapResponse('node', 200, static fn($case) => $case->body, static fn($value) => $value)
            ->assertRoundTrips();

        $reasons = array_map(static fn($skip): string => $skip->reason, [...$requests->skips, ...$responses->skips]);
        $this->assertCount(2, $reasons);
        foreach ($reasons as $reason) {
            $this->assertStringStartsWith('RecursiveSchema: no case could be generated. ', $reason);
        }
    }

    #[Test]
    public function a_generated_header_is_checked_against_the_recursive_schema(): void
    {
        // `not` accepts more of a shorter schema: the first value is valid for the short form only.
        $node = ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'next' => ['not' => self::NODE]]];
        $header = ['allOf' => [self::NODE], 'enum' => [['next' => ['name' => 'a']], ['name' => 'b']]];
        $this->write('3.1.0', ['Node' => $node], [
            '/header' => ['get' => ['responses' => ['204' => ['description' => 'ok', 'headers' => ['X-Tree' => ['content' => self::json($header)]]]]]],
        ]);

        $this->assertSame([], OpenApiFakeResponse::for('api', 'GET', '/header', 204)->headers());
    }

    #[Test]
    public function a_whole_document_run_lists_the_skip_and_goes_on(): void
    {
        $this->writeEndless();
        $sent = [];
        $summary = OpenApiSpecExplorer::explore('api', 1, 1)
            ->dispatchUsing(static function (ExploredCase $case) use (&$sent): null {
                $sent[] = $case->matchedPath;

                return null;
            })
            ->assertResponses();

        $this->assertSame(['/node', '/plain'], $sent);
        $this->assertSame([self::ENDLESS, self::ENDLESS], array_map(static fn($skip): string => $skip->reason, $summary->skips));
    }

    #[Test]
    public function contract_checks_list_the_skip_and_go_on(): void
    {
        $this->writeEndless();
        $summary = OpenApiContractChecks::run('api')
            ->checks([ContractCheck::PositiveDataAcceptance])
            ->dispatchUsing(static fn(): int => 200)
            ->report();

        $this->assertContains(self::ENDLESS, array_map(static fn($skip): string => $skip->reason, $summary->skips));
        $this->assertGreaterThan(0, $summary->dispatchedProbes);
    }

    #[Test]
    public function a_round_trip_lists_the_skip_and_goes_on(): void
    {
        $this->writeEndless();
        $identity = static fn($value) => $value;
        $summary = OpenApiResponseExplorer::exploreSpec('api')
            ->mapResponse('node', 200, static fn($case) => $case->body, $identity)
            ->mapResponse('query', 200, static fn($case) => $case->body, $identity)
            ->mapResponse('plain', 200, static fn($case) => $case->body, $identity)
            ->mapResponse('endless', 200, static fn($case) => $case->body, $identity)
            ->assertRoundTrips();

        $this->assertSame(3, $summary->executedResponses);
        $this->assertSame(['POST /endless'], array_map(static fn($skip): string => $skip->operation->method . ' ' . $skip->operation->path, $summary->skips));
    }

    #[Test]
    public function the_export_lists_the_skip_and_exits_zero(): void
    {
        $this->writeEndless();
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
        $this->assertContains(self::ENDLESS, array_column($document['skips'], 'reason'));
    }

    private static function sent(ExploredCase $case): OpenApiValidationResult
    {
        return (new OpenApiRequestValidator())->validate(
            'api',
            $case->method->value,
            $case->matchedPath,
            [],
            [],
            // The case of a required body that is missing.
            $case->targetPointer === 'body' && $case->targetKeyword === 'required' ? DecodedBody::absent() : DecodedBody::fromJsonValue(json_decode($case->bodyAsJson())),
            'application/json',
        );
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function json(array $schema): array
    {
        return ['application/json' => ['schema' => $schema]];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<int, mixed>
     */
    private static function ok(array $schema): array
    {
        return ['200' => ['description' => 'ok', 'content' => self::json($schema)]];
    }

    private function writeEndless(): void
    {
        $endless = ['$ref' => '#/components/schemas/Endless'];
        $this->write('3.1.0', [
            'Node' => ['type' => 'object', 'properties' => ['next' => self::NODE]],
            'Endless' => ['type' => 'object', 'required' => ['next'], 'properties' => ['next' => $endless]],
        ], [
            '/endless' => ['post' => ['operationId' => 'endless', 'requestBody' => ['content' => self::json($endless)], 'responses' => self::ok($endless)]],
            '/query' => ['get' => ['operationId' => 'query', 'parameters' => [['name' => 'q', 'in' => 'query', 'required' => true, 'schema' => $endless]], 'responses' => self::ok(['type' => 'string'])]],
            '/plain' => ['get' => ['operationId' => 'plain', 'responses' => self::ok(['type' => 'string'])]],
        ]);
    }

    /**
     * @param array<string, mixed> $schemas
     * @param array<string, mixed> $paths
     */
    private function write(string $version, array $schemas, array $paths = []): void
    {
        OpenApiSpecLoader::clearCache();
        file_put_contents($this->dir . '/api.json', json_encode([
            'openapi' => $version,
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/node' => ['post' => ['operationId' => 'node', 'requestBody' => ['required' => true, 'content' => self::json(self::NODE)], 'responses' => self::ok(self::NODE)]]] + $paths,
            'components' => ['schemas' => $schemas],
        ], JSON_THROW_ON_ERROR));
    }
}
