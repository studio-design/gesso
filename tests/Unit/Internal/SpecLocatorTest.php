<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\SpecDocumentDecoder;
use Studio\Gesso\Internal\SpecLocator;

use function file_get_contents;
use function implode;
use function is_string;
use function json_encode;

final class SpecLocatorTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string, bool}> path, pointer, key, expected position or reason, shared */
    public static function provideRequired_belongs_where_the_property_is_declaredCases(): iterable
    {
        $schema = 'get responses 200 content application/json schema';
        yield 'inline' => ['/inline', '/', 'name', "paths /inline {$schema}", false];
        yield 'array items' => ['/inline', '/data[*]', 'a', "paths /inline {$schema} properties data items", false];
        yield 'one reference each' => ['/once', '/', 'id', 'components schemas Single', false];
        yield 'component used twice' => ['/shared/{id}', '/', 'name', 'components schemas Pet', true];
        yield 'root array' => ['/shared', '[*]', 'name', 'components schemas Pet', true];
        yield 'the last branch wins' => ['/composed', '/', 'x', "paths /composed {$schema} allOf 1", false];
        yield 'nullable union' => ['/nullable', '/owner', 'email', 'components schemas Owner', false];
        yield 'beside a reference' => ['/siblings', '/', 'extra', "paths /siblings {$schema}", false];
        yield 'behind the reference' => ['/siblings', '/', 'id', 'components schemas Base', false];
        yield 'inside a component used elsewhere' => ['/inside', '/', 'z', 'components schemas Outer properties inner', true];
        yield 'already required' => ['/inline', '/', 'id', SpecLocator::ALREADY_IN_SPEC, false];
        yield 'undeclared' => ['/inline', '/', 'nope', SpecLocator::NOT_DECLARED, false];
        yield 'union' => ['/union', '/a', 'b', SpecLocator::NOT_FOUND, false];
        yield 'unknown path' => ['/gone', '/', 'id', SpecLocator::NOT_FOUND, false];
        yield 'webhook' => ['#/webhooks/x', '/', 'id', SpecLocator::WEBHOOK_OR_CALLBACK, false];
    }

    /** @return iterable<string, array{string, string, string, string}> path, pointer, property, expected position or reason */
    public static function provideAn_undeclared_property_belongs_to_its_parentCases(): iterable
    {
        $schema = 'get responses 200 content application/json schema';
        yield 'root' => ['/inline', '/new', 'new', "paths /inline {$schema}"];
        yield 'array element' => ['/inline', '/data[*]/new', 'new', "paths /inline {$schema} properties data items"];
        yield 'escaped name' => ['/inline', '/a~1b[~*]', 'a/b[*]', "paths /inline {$schema}"];
        yield 'behind a reference' => ['/shared', '[*]/new', 'new', 'components schemas Pet'];
        yield 'last branch with properties' => ['/composed', '/new', 'new', "paths /composed {$schema} allOf 1"];
        yield 'union' => ['/union', '/new', 'new', SpecLocator::NOT_FOUND];
        yield 'declared since' => ['/inline', '/name', 'name', SpecLocator::ALREADY_IN_SPEC];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideA_discriminator_target_counts_as_a_referenceCases(): iterable
    {
        yield 'mapping by name' => [['mapping' => ['pet' => 'Pet']]];
        yield 'mapping by reference' => [['mapping' => ['pet' => '#/components/schemas/Pet']]];
        yield 'defaultMapping' => [['defaultMapping' => 'Pet']];
    }

    #[Test]
    #[DataProvider('provideRequired_belongs_where_the_property_is_declaredCases')]
    public function required_belongs_where_the_property_is_declared(string $path, string $pointer, string $key, string $expected, bool $shared): void
    {
        $locator = new SpecLocator(self::spec());
        $place = $locator->declaring("GET {$path}", '200', 'application/json', $pointer, $key);

        $this->assertSame($expected, is_string($place) ? $place : implode(' ', $place['at']));
        if (!is_string($place)) {
            $this->assertSame($shared, $locator->isShared($place));
        }
    }

    #[Test]
    #[DataProvider('provideAn_undeclared_property_belongs_to_its_parentCases')]
    public function an_undeclared_property_belongs_to_its_parent(string $path, string $pointer, string $property, string $expected): void
    {
        $place = (new SpecLocator(self::spec()))->parentOf("GET {$path}", '200', 'application/json', $pointer, $property);

        $this->assertSame($expected, is_string($place) ? $place : implode(' ', $place['at']));
    }

    #[Test]
    public function a_reference_to_another_file_is_not_followed(): void
    {
        $locator = self::withSchema(['$ref' => 'schemas/pet.json']);

        $this->assertTrue($locator->hasExternalReferences());
        $this->assertSame(SpecLocator::EXTERNAL_REF, $locator->declaring('GET /x', '200', 'application/json', '/', 'id'));
        $this->assertSame(SpecLocator::EXTERNAL_REF, $locator->parentOf('GET /x', '200', 'application/json', '/id', 'id'));
        $this->assertFalse((new SpecLocator(self::spec()))->hasExternalReferences());
    }

    #[Test]
    public function a_local_branch_beside_another_file_is_still_found(): void
    {
        $locator = self::withSchema(['allOf' => [['$ref' => 'schemas/pet.json'], ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]]]);
        $place = $locator->declaring('GET /x', '200', 'application/json', '/', 'id');

        $this->assertIsArray($place);
        $this->assertSame(['allOf', 1], [$place['at'][8], $place['at'][9]]);
        $this->assertSame(SpecLocator::EXTERNAL_REF, $locator->declaring('GET /x', '200', 'application/json', '/', 'name'));
    }

    /** OpenAPI 3.0 ignores what sits next to a `$ref`, so an edit there would do nothing. */
    #[Test]
    public function openapi_30_reference_siblings_are_not_a_place(): void
    {
        $schema = ['$ref' => '#/components/schemas/Pet', 'properties' => ['extra' => ['type' => 'string']]];

        $this->assertSame(SpecLocator::NOT_DECLARED, self::withSchema($schema, '3.0.3')->declaring('GET /x', '200', 'application/json', '/', 'extra'));
        $this->assertIsArray(self::withSchema($schema)->declaring('GET /x', '200', 'application/json', '/', 'extra'));
    }

    #[Test]
    public function a_reference_cycle_ends(): void
    {
        $locator = self::withSchema(['$ref' => '#/components/schemas/Loop']);

        $this->assertSame(SpecLocator::NOT_FOUND, $locator->declaring('GET /x', '200', 'application/json', '/', 'id'));
    }

    /** The one reference is the way here, but `GET /y` owns the schema. */
    #[Test]
    public function a_schema_written_inline_elsewhere_is_shared(): void
    {
        $locator = self::withSchema(['$ref' => '#/paths/~1y/get/responses/200/content/application~1json/schema'], paths: ['/y' => self::pathItem([
            'type' => 'object', 'properties' => ['id' => ['type' => 'integer']],
        ])]);
        $place = $locator->declaring('GET /x', '200', 'application/json', '/', 'id');

        $this->assertIsArray($place);
        $this->assertTrue($locator->isShared($place));
    }

    /** `[*]` stands for every element, and `prefixItems` gives some of them another schema. */
    #[Test]
    public function an_array_with_prefix_items_is_not_a_place(): void
    {
        $locator = self::withSchema(['type' => 'array', 'prefixItems' => [['type' => 'object']], 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]]);

        $this->assertSame(SpecLocator::NOT_FOUND, $locator->parentOf('GET /x', '200', 'application/json', '[*]/new', 'new'));
    }

    #[Test]
    public function a_custom_method_is_found_by_its_exact_name(): void
    {
        $item = ['additionalOperations' => ['purgeAll' => self::pathItem(['type' => 'object'])['get']]];
        $locator = self::withSchema(['type' => 'object'], '3.2.0', paths: ['/y' => $item]);
        $place = $locator->parentOf('purgeAll /y', '200', 'application/json', '/new', 'new');

        $this->assertIsArray($place);
        $this->assertSame(['paths', '/y', 'additionalOperations', 'purgeAll'], [$place['at'][0], $place['at'][1], $place['at'][2], $place['at'][3]]);
        $this->assertSame(SpecLocator::NOT_FOUND, $locator->parentOf('PURGEALL /y', '200', 'application/json', '/new', 'new'));
    }

    /** @param array<string, mixed> $discriminator */
    #[Test]
    #[DataProvider('provideA_discriminator_target_counts_as_a_referenceCases')]
    public function a_discriminator_target_counts_as_a_reference(array $discriminator): void
    {
        $locator = self::withSchema(['$ref' => '#/components/schemas/Pet'], '3.2.0', ['Any' => ['discriminator' => ['propertyName' => 'kind', ...$discriminator]]]);
        $place = $locator->declaring('GET /x', '200', 'application/json', '/', 'id');

        $this->assertIsArray($place);
        $this->assertTrue($locator->isShared($place));
    }

    /** @return array<string, mixed> */
    private static function spec(): array
    {
        return SpecDocumentDecoder::decodeJson((string) file_get_contents(__DIR__ . '/../../fixtures/specs/suggest.json'), 'suggest.json');
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $paths
     */
    private static function withSchema(array $schema, string $version = '3.1.0', array $extra = [], array $paths = []): SpecLocator
    {
        return new SpecLocator(SpecDocumentDecoder::decodeJson(json_encode([
            'openapi' => $version,
            'paths' => ['/x' => self::pathItem($schema), ...$paths],
            'components' => ['schemas' => [
                'Pet' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
                'Loop' => ['$ref' => '#/components/schemas/Loop'],
                ...$extra,
            ]],
        ], JSON_THROW_ON_ERROR), 'inline'));
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array{get: array<string, mixed>}
     */
    private static function pathItem(array $schema): array
    {
        return ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => $schema]]]]]];
    }
}
