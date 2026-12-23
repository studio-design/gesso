<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\JsonValidationResultRenderer;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;

use function array_map;

/** Issue #1018: the JSON document names the members an issue is about. */
final class IssuePropertiesTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const string SPEC = 'issue-properties';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, list<array{string, string, ?array<string, mixed>}>}> */
    public static function provideA_response_issue_names_its_membersCases(): iterable
    {
        yield 'name is missing' => ['[{"id":1,"sku":2}]', [
            ['GSO211', '/0', ['kind' => 'missing', 'names' => ['name', 'a/b~c'], 'truncated' => false]],
        ]];
        yield 'sku is missing' => ['[{"id":1,"name":2}]', [
            ['GSO211', '/0', ['kind' => 'missing', 'names' => ['sku', 'a/b~c'], 'truncated' => false]],
        ]];
        yield 'two unexpected members, one with a comma' => ['[{"id":1,"name":2,"sku":3,"a/b~c":4,"extra, a":1,"extra/b~":2}]', [
            ['GSO213', '/0', ['kind' => 'unexpected', 'names' => ['extra, a', 'extra/b~'], 'truncated' => false]],
        ]];
        yield 'a present null is a type issue' => ['[{"id":1,"name":null,"sku":3,"a/b~c":4}]', [
            ['GSO212', '/0/name', null],
        ]];
        yield 'one issue per item' => ['[{"id":1,"sku":2,"name":3},{"id":1,"name":2,"sku":3,"a/b~c":4,"7":1}]', [
            ['GSO211', '/0', ['kind' => 'missing', 'names' => ['a/b~c'], 'truncated' => false]],
            ['GSO213', '/1', ['kind' => 'unexpected', 'names' => ['7'], 'truncated' => false]],
        ]];
    }

    /** @param list<array{string, string, ?array<string, mixed>}> $expected */
    #[Test]
    #[DataProvider('provideA_response_issue_names_its_membersCases')]
    public function a_response_issue_names_its_members(string $body, array $expected): void
    {
        $this->assertSame($expected, self::issues($this->respond($body)));
    }

    #[Test]
    public function a_response_header_issue_names_its_members(): void
    {
        $this->assertSame(
            [['GSO204', '', ['kind' => 'unexpected', 'names' => ['z'], 'truncated' => false]]],
            self::issues($this->respond('[]', 'k,v,z,1')),
        );
    }

    #[Test]
    public function request_body_and_query_issues_name_their_members(): void
    {
        $validator = new OpenApiRequestValidator();

        $body = $validator->validate(self::SPEC, 'POST', '/items', [], [], DecodedBody::decodeJson('{"id":1,"name":2}'), 'application/json');
        $this->assertSame([['GSO111', '', ['kind' => 'missing', 'names' => ['sku', 'a/b~c'], 'truncated' => false]]], self::issues($body));

        $query = $validator->validate(self::SPEC, 'GET', '/items', ['filter' => ['to' => 'x']], [], DecodedBody::absent(), rawQueryString: 'filter[to]=x');
        $this->assertSame([['GSO105', '', ['kind' => 'missing', 'names' => ['from'], 'truncated' => false]]], self::issues($query));
    }

    #[Test]
    public function a_capped_required_list_says_so(): void
    {
        $result = (new OpenApiResponseValidator(maxErrors: 2))->validate(
            self::SPEC,
            'GET',
            '/items',
            200,
            DecodedBody::decodeJson('[{}]'),
            'application/json',
            ['X-Meta' => ['k,v']],
        );

        $this->assertTrue($result->isTruncated());
        $this->assertSame([['GSO211', '/0', ['kind' => 'missing', 'names' => ['id', 'name'], 'truncated' => true]]], self::issues($result));
    }

    /** @return list<array{string, ?string, ?array<string, mixed>}> */
    private static function issues(OpenApiValidationResult $result): array
    {
        /** @var array{issues: list<array<string, mixed>>} $document */
        $document = self::assertMatchesPublishedSchema('validation', JsonValidationResultRenderer::render($result));

        return array_map(static fn(array $issue): array => [$issue['code'], $issue['instance_path'], $issue['properties']], $document['issues']);
    }

    private function respond(string $body, string $meta = 'k,v'): OpenApiValidationResult
    {
        return (new OpenApiResponseValidator())->validate(self::SPEC, 'GET', '/items', 200, DecodedBody::decodeJson($body), 'application/json', ['X-Meta' => [$meta]]);
    }
}
