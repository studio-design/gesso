<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const JSON_THROW_ON_ERROR;

use ArrayObject;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchObserver;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\BodyBoundaryCases;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\ValidationIssue;

use function array_map;
use function json_decode;
use function json_encode;
use function serialize;

final class BodyBoundaryCompatibilityTest extends TestCase
{
    protected function setUp(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        SchemaBranchTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
    }

    /**
     * `fromJsonValue()` accepts any value, so its promise about JSON types
     * must not decide whether the body is converted (issue #1009).
     *
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function provideMixed_php_values_are_judged_by_their_json_shapeCases(): iterable
    {
        $item = ['role' => 'member'];
        $badItem = ['role' => 1];
        $subclass = new class extends stdClass {
            public string $nickname = 'Rex';
            protected int $items = 1;
        };

        yield 'associative arrays' => [['items' => [$item]], []];
        yield 'associative array inside a stdClass' => [(object) ['items' => [new stdClass(), $item]], []];
        yield 'associative array held by reference' => [(object) ['items' => [&$item]], []];
        yield 'stdClass subclass' => [$subclass, []];
        yield 'invalid associative array inside a stdClass' => [(object) ['items' => [new stdClass(), $badItem]], ['/items/1/role']];
        yield 'integer keys that are not a list' => [(object) ['items' => [1 => $item, 3 => $item]], ['/items']];
        yield 'object convert() passes through' => [(object) ['items' => [new ArrayObject()]], []];
    }

    #[Test]
    public function legacy_empty_array_remains_compatible_with_object_schemas(): void
    {
        foreach ([[], DecodedBody::present([])] as $body) {
            $this->assertBody('/object', $body, true);
            $this->assertBody('/nullable-object', $body, true);
            $this->assertBody('/array', $body, true);
        }
        $this->assertBody('/nullable-object', null, false);
        $this->assertBody('/nullable-object', DecodedBody::present(null), true);
    }

    #[Test]
    #[DataProviderExternal(BodyBoundaryCases::class, 'json')]
    public function explicit_json_values_preserve_wire_body_boundaries(string $path, string $wire, bool $valid): void
    {
        // Parsing failures belong to adapters, not to the decoded-value API.
        if ($wire === '{') {
            $this->expectException(JsonException::class);
        }
        $body = $wire === '' ? DecodedBody::absent() : DecodedBody::fromJsonValue(json_decode($wire, false, flags: JSON_THROW_ON_ERROR));
        $this->assertBody($path, $body, $valid);
    }

    #[Test]
    public function request_validation_leaves_the_callers_body_without_schema_defaults(): void
    {
        foreach (self::bodiesMissingDefaultedProperties() as $label => [$value, $body]) {
            $result = (new OpenApiRequestValidator())->validate('body-defaults', 'POST', '/profiles', [], [], DecodedBody::fromLegacy($body), 'application/json');

            $this->assertTrue($result->isValid(), $result->errorMessage());
            $this->assertSame('{"items":[{}]}', json_encode($value), $label);
        }
    }

    #[Test]
    public function response_validation_leaves_the_callers_body_without_schema_defaults(): void
    {
        foreach (self::bodiesMissingDefaultedProperties() as $label => [$value, $body]) {
            $result = (new OpenApiResponseValidator(new StrictRequiredTracker()))->validate('body-defaults', 'POST', '/profiles', 200, DecodedBody::fromLegacy($body), 'application/json');

            $this->assertTrue($result->isValid(), $result->errorMessage());
            $this->assertSame('{"items":[{}]}', json_encode($value), $label);
        }
    }

    /**
     * @param list<string> $paths instance path of each expected violation
     */
    #[Test]
    #[DataProvider('provideMixed_php_values_are_judged_by_their_json_shapeCases')]
    public function mixed_php_values_are_judged_by_their_json_shape(mixed $value, array $paths): void
    {
        foreach ([DecodedBody::fromJsonValue($value), DecodedBody::present($value)] as $body) {
            foreach (self::validateProfiles($body) as $result) {
                $this->assertSame($paths, array_map(static fn(ValidationIssue $issue): ?string => $issue->instancePath, $result->issues()), $result->errorMessage());
            }
        }
    }

    #[Test]
    #[TestWith(['{"nickname":"x","items":[{"role":"member"},{}]}', 0])]
    #[TestWith(['{"nickname":5}', 1])]
    #[TestWith(['{"items":[{},{"role":1}]}', 1])]
    #[TestWith(['{"items":{}}', 1])]
    public function repeated_validation_of_one_body_keeps_its_diagnostics_and_value(string $json, int $issues): void
    {
        $value = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        $body = DecodedBody::fromJsonValue($value);
        // An associative root always takes the converting path.
        $expected = self::validateProfiles(DecodedBody::fromJsonValue((array) $value));

        for ($i = 0; $i < 3; $i++) {
            foreach (self::validateProfiles($body) as $side => $result) {
                $this->assertCount($issues, $result->issues());
                $this->assertSame(serialize($expected[$side]->issues()), serialize($result->issues()));
                $this->assertSame($expected[$side]->errors(), $result->errors());
                $this->assertSame($json, json_encode($value, JSON_THROW_ON_ERROR));
            }
        }
    }

    #[Test]
    public function recording_neither_changes_nor_keeps_the_callers_body(): void
    {
        $branches = new SchemaBranchTracker();
        $branches->setRecording(true);
        SchemaBranchTracker::setCurrent($branches);
        $additional = new StrictAdditionalPropertiesTracker();
        $additional->setRecording(true);
        StrictAdditionalPropertiesTracker::setCurrent($additional);
        $required = new StrictRequiredTracker();
        $validator = new OpenApiResponseValidator($required);
        $state = static fn(): string => serialize([$branches->exportStateOn(), $required->exportStateOn(), $additional->exportStateOn()]);

        $value = json_decode('{"items":[{}],"extra":1}', false, flags: JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(stdClass::class, $value);
        $this->assertIsArray($value->items);
        $item = $value->items[0];
        $this->assertInstanceOf(stdClass::class, $item);
        $result = $validator->validate('body-defaults', 'POST', '/profiles', 200, DecodedBody::fromJsonValue($value), 'application/json');

        $this->assertTrue($result->isValid(), $result->errorMessage());
        $this->assertSame('{"items":[{}],"extra":1}', json_encode($value, JSON_THROW_ON_ERROR));
        $this->assertSame($item, $value->items[0]);

        // The body never shows `role`, so this outcome is proven on an edited copy.
        $rows = $branches->rowsOn('body-defaults', 'POST', '/profiles', '200', 'application/json');
        $this->assertSame(
            [SchemaBranchObserver::ABSENT => true, SchemaBranchObserver::PRESENT => false],
            $rows['/properties/items/items/properties/role']['outcomes'] ?? null,
        );

        $recorded = $state();
        $this->assertNotSame([], $required->getObservationsOn('body-defaults'));
        $this->assertNotSame([], $additional->getObservationsOn('body-defaults'));
        $item->role = 'changed';
        $value->items[] = 'changed';
        unset($value->extra);
        $this->assertSame($recorded, $state());
    }

    /**
     * Each body omits `nickname` and `items[0].role`, both of which carry a
     * schema `default` that opis writes into the object it validates.
     *
     * @return iterable<string, array{object, mixed}>
     */
    private static function bodiesMissingDefaultedProperties(): iterable
    {
        $decoded = json_decode('{"items":[{}]}', false, flags: JSON_THROW_ON_ERROR);
        yield 'decoded JSON object' => [$decoded, DecodedBody::fromJsonValue($decoded)];

        $item = new stdClass();
        $holder = (object) ['items' => [$item]];
        yield 'array holding an object' => [$holder, ['items' => [$item]]];
    }

    /**
     * @return array{request: OpenApiValidationResult, response: OpenApiValidationResult}
     */
    private static function validateProfiles(DecodedBody $body): array
    {
        return [
            'request' => (new OpenApiRequestValidator())->validate('body-defaults', 'POST', '/profiles', [], [], $body, 'application/json'),
            'response' => (new OpenApiResponseValidator(new StrictRequiredTracker()))->validate('body-defaults', 'POST', '/profiles', 200, $body, 'application/json'),
        ];
    }

    private function assertBody(string $path, mixed $body, bool $valid): void
    {
        $request = (new OpenApiRequestValidator())->validate('body-boundaries', 'POST', $path, [], [], DecodedBody::fromLegacy($body), 'application/json');
        $response = (new OpenApiResponseValidator(new StrictRequiredTracker()))->validate('body-boundaries', 'POST', $path, 200, DecodedBody::fromLegacy($body), 'application/json');

        $this->assertSame($valid, $request->isValid(), $request->errorMessage());
        $this->assertSame($valid, $response->isValid(), $response->errorMessage());
    }
}
