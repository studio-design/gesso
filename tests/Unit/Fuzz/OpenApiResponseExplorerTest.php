<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Fuzz\GeneratedResponseCase;
use Studio\Gesso\Fuzz\GeneratedResponseCases;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\RecursiveSchemaNotGenerated;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function sort;
use function str_contains;

class OpenApiResponseExplorerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        SdkExerciseCoverageTracker::resetCurrent();
    }

    protected function tearDown(): void
    {
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, int, ?string, string}>
     */
    public static function provideRejects_unsupported_response_outcomes_loudlyCases(): iterable
    {
        yield 'no content' => ['/no-content', 'GET', 204, null, 'NoContent'];
        yield 'non-JSON only' => ['/text-only', 'GET', 200, null, 'NoJsonContent'];
        yield 'selected non-JSON schema' => ['/text-only', 'GET', 200, 'text/plain', 'NonJsonSchema'];
        yield 'JSON media type without schema' => ['/missing-schema', 'GET', 200, null, 'MissingSchema'];
        yield 'itemSchema streaming response' => ['/stream', 'GET', 200, null, 'ItemSchemaStreaming'];
    }

    /**
     * @return iterable<string, array{string, string, int, string}>
     */
    public static function providePreserves_structured_resolution_failuresCases(): iterable
    {
        yield 'unknown path' => ['/unknown', 'GET', 200, 'PathNotFound'];
        yield 'unknown method' => ['/oauth/introspect', 'GET', 200, 'MethodNotDefined'];
        yield 'unknown status' => ['/oauth/introspect', 'POST', 201, 'StatusNotDeclared'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideRejects_unknown_or_malformed_component_schemas_loudlyCases(): iterable
    {
        yield 'unknown schema name' => [
            'sdk-roundtrip',
            'MissingSchema',
            "Component schema 'MissingSchema' is not defined in 'sdk-roundtrip' spec",
        ];
        yield 'malformed components' => [
            'component-malformed-components',
            'Model',
            "Malformed 'components' in 'component-malformed-components' spec: expected object, got string",
        ];
        yield 'malformed schemas' => [
            'component-malformed-schemas',
            'Model',
            "Malformed 'components.schemas' in 'component-malformed-schemas' spec: expected object, got string",
        ];
        yield 'malformed selected schema' => [
            'sdk-roundtrip',
            'MalformedSchema',
            "Malformed 'components.schemas[\"MalformedSchema\"]' in 'sdk-roundtrip' spec: expected object, got string",
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideGenerates_map_values_that_satisfy_an_openapi_30_exclusive_boundCases(): iterable
    {
        yield 'additionalProperties' => ['/additional-properties'];
        yield 'patternProperties' => ['/pattern-properties'];
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function provideFills_objects_with_names_their_name_keywords_acceptCases(): iterable
    {
        foreach (['3.0', '3.1'] as $version) {
            yield "{$version} propertyNames pattern" => ["fuzz-fill-names-{$version}", '/property-names-pattern', 1];
            yield "{$version} closed patternProperties" => ["fuzz-fill-names-{$version}", '/pattern-properties-closed', 1];
            yield "{$version} propertyNames maxLength" => ["fuzz-fill-names-{$version}", '/property-names-max-length', 2];
            yield "{$version} propertyNames enum" => ["fuzz-fill-names-{$version}", '/property-names-enum', 1];
            yield "{$version} maxProperties fill" => ["fuzz-fill-names-{$version}", '/property-names-max-properties', 3];
        }
    }

    /**
     * @return iterable<string, array{string, string, int, list<string>, ?list<string>}>
     */
    public static function provideGenerates_a_discriminated_one_of_whose_branches_do_not_pin_the_propertyCases(): iterable
    {
        foreach (['unpinned-discriminator-3.1', 'unpinned-discriminator-3.0'] as $spec) {
            foreach (['/root', '/property', '/items', '/map-min', '/reversed', '/partial'] as $path) {
                foreach ([0, 4] as $extraCases) {
                    // Each mapped and implicit route is its own case at the
                    // root and under a required property; elsewhere the
                    // routes rotate, so only the subtypes are pinned.
                    $kinds = $path === '/root' || $path === '/property' ? ['Cat', 'Dog', 'cat', 'dog'] : null;
                    $members = $path === '/partial' ? ['bark', 'meow', 'wings'] : ['bark', 'meow'];

                    yield $spec . ' ' . $path . ' +' . $extraCases => [$spec, $path, $extraCases, $members, $kinds];
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, int, bool}>
     */
    public static function provideGenerates_a_discriminated_one_of_below_the_root_schemaCases(): iterable
    {
        foreach (['nested-discriminator-3.1', 'nested-discriminator-3.0'] as $spec) {
            foreach (['/root', '/property', '/items', '/map-min', '/map'] as $path) {
                foreach ([0, 4] as $extraCases) {
                    // The plain map has no choice point: its single
                    // rotation case carries one value, so only extra cases
                    // are meant to reach both subtypes.
                    $coversBoth = $path !== '/map' || $extraCases > 0;

                    yield $spec . ' ' . $path . ' +' . $extraCases => [$spec, $path, $extraCases, $coversBoth];
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function provideGenerates_a_discriminated_one_of_under_unique_items_prefix_items_or_all_ofCases(): iterable
    {
        foreach (['discriminator-placements-3.1', 'discriminator-placements-3.0'] as $spec) {
            // prefixItems is a 2020-12 keyword: OpenAPI 3.0 has no such path.
            $paths = $spec === 'discriminator-placements-3.1'
                ? ['/unique', '/prefix', '/all-of', '/all-of-property']
                : ['/unique', '/all-of', '/all-of-property'];
            foreach ($paths as $path) {
                foreach ([0, 4] as $extraCases) {
                    yield $spec . ' ' . $path . ' +' . $extraCases => [$spec, $path, $extraCases];
                }
            }
        }
    }

    #[Test]
    public function explores_a_named_component_with_branch_complete_cases_and_no_operation_metadata(): void
    {
        $cases = OpenApiResponseExplorer::exploreComponent(
            'sdk-roundtrip',
            'IntrospectResponse',
            seed: 1,
            extraCases: 1,
        );

        $this->assertSame(
            [
                '/properties/aud@0',
                '/properties/aud@1',
                '/properties/aud/oneOf@0',
                '/properties/aud/oneOf@1',
            ],
            array_values(array_filter(array_map(
                static fn(GeneratedResponseCase $case): ?string => $case->pinnedBranch,
                $cases->cases,
            ))),
        );
        foreach ($cases as $case) {
            $this->assertNull($case->status);
            $this->assertNull($case->contentType);
            $this->assertArrayNotHasKey('secret', $case->bodyAsArray() ?? []);
        }
        $this->assertStringContainsString(
            "OpenApiResponseExplorer::exploreComponent('sdk-roundtrip', 'IntrospectResponse', seed: 1, extraCases: 1)",
            $cases->cases[0]->replaySnippet(),
        );
    }

    #[Test]
    public function component_cases_keep_the_existing_round_trip_fidelity_assertion(): void
    {
        $case = OpenApiResponseExplorer::exploreComponent(
            'sdk-roundtrip',
            'IntrospectResponse',
            seed: 1,
        )->cases[2];
        $body = $case->bodyAsArray();
        $this->assertIsArray($body);
        $case->assertRoundTrip($body);

        unset($body['aud']);
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("missing generated key 'aud'");
        $case->assertRoundTrip($body);
    }

    #[Test]
    public function component_conversion_uses_the_document_json_schema_dialect(): void
    {
        $case = OpenApiResponseExplorer::exploreComponent(
            'dialect-draft07',
            'DialectProbe',
            seed: 1,
        )->cases[0];
        $body = $case->bodyAsArray();

        $this->assertIsArray($body);
        $case->assertRoundTrip([...$body, 'sdkExtra' => 'allowed by Draft 07']);
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function component_discriminator_mapping_resolves_against_the_document_root(): void
    {
        $cases = OpenApiResponseExplorer::exploreComponent(
            'sdk-roundtrip',
            'JsonWebKey',
            seed: 1,
        );
        $encoded = json_encode(array_map(
            static fn(GeneratedResponseCase $case): mixed => $case->body,
            $cases->cases,
        ));

        $this->assertIsString($encoded);
        $this->assertStringContainsString('RSA', $encoded);
        $this->assertStringContainsString('EC', $encoded);
    }

    #[Test]
    #[DataProvider('provideRejects_unknown_or_malformed_component_schemas_loudlyCases')]
    public function rejects_unknown_or_malformed_component_schemas_loudly(
        string $specName,
        string $schemaName,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        OpenApiResponseExplorer::exploreComponent($specName, $schemaName);
    }

    #[Test]
    public function rejects_negative_component_extra_cases_at_the_public_boundary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('OpenApiResponseExplorer::exploreComponent() requires extraCases >= 0');

        OpenApiResponseExplorer::exploreComponent(
            'sdk-roundtrip',
            'IntrospectResponse',
            extraCases: -1,
        );
    }

    #[Test]
    public function rejects_recursive_component_schemas_loudly(): void
    {
        $this->expectException(RecursiveSchemaNotGenerated::class);
        $this->expectExceptionMessage('RecursiveSchema: cases for refs-circular.json#/components/schemas/');

        OpenApiResponseExplorer::exploreComponent('refs-circular', 'Node');
    }

    #[Test]
    public function generates_every_incident_branch_plus_requested_extra_cases(): void
    {
        $cases = OpenApiResponseExplorer::explore(
            'sdk-roundtrip',
            'POST',
            '/oauth/introspect',
            200,
            seed: 1,
            extraCases: 2,
        );

        $this->assertInstanceOf(GeneratedResponseCases::class, $cases);
        $this->assertCount(6, $cases);
        $this->assertSame(
            [
                '/properties/aud@0',
                '/properties/aud@1',
                '/properties/aud/oneOf@0',
                '/properties/aud/oneOf@1',
            ],
            array_values(array_filter(array_map(
                static fn(GeneratedResponseCase $case): ?string => $case->pinnedBranch,
                $cases->cases,
            ))),
        );

        foreach ($cases as $index => $case) {
            $this->assertSame(200, $case->status);
            $this->assertSame('application/json', $case->contentType);
            $this->assertSame(1, $case->seed);
            $this->assertSame($index, $case->caseIndex);
        }
        $this->assertStringContainsString('extraCases: 2', $cases->cases[5]->replaySnippet());
    }

    #[Test]
    public function generation_and_plain_iteration_do_not_record_sdk_exercise(): void
    {
        $tracker = new SdkExerciseCoverageTracker();
        SdkExerciseCoverageTracker::setCurrent($tracker);

        $cases = OpenApiResponseExplorer::explore('sdk-roundtrip', 'POST', '/oauth/introspect', 200);
        foreach ($cases as $case) {
            $this->assertInstanceOf(GeneratedResponseCase::class, $case);
        }

        $this->assertSame([], $tracker->observationsForSpecOn('sdk-roundtrip'));
    }

    #[Test]
    public function each_records_immediately_before_a_decoder_failure(): void
    {
        $tracker = new SdkExerciseCoverageTracker();
        SdkExerciseCoverageTracker::setCurrent($tracker);
        $cases = OpenApiResponseExplorer::explore('sdk-roundtrip', 'POST', '/oauth/introspect', 200);

        try {
            $cases->each(static fn(GeneratedResponseCase $case): never => throw new RuntimeException('decoder failed'));
            $this->fail('The decoder failure must escape the collection.');
        } catch (RuntimeException) {
            $this->assertSame([
                'POST /oauth/introspect' => [
                    200 => ['application/json' => 1],
                ],
            ], $tracker->observationsForSpecOn('sdk-roundtrip'));
        }
    }

    #[Test]
    public function each_records_every_attempted_generated_case(): void
    {
        $tracker = new SdkExerciseCoverageTracker();
        SdkExerciseCoverageTracker::setCurrent($tracker);
        $cases = OpenApiResponseExplorer::explore('sdk-roundtrip', 'POST', '/oauth/introspect', 200);

        $cases->each(static fn(GeneratedResponseCase $case): null => null);

        $this->assertSame(
            count($cases),
            $tracker->observationsForSpecOn('sdk-roundtrip')['POST /oauth/introspect'][200]['application/json'],
        );
    }

    #[Test]
    public function component_exploration_is_not_an_operation_response_observation(): void
    {
        $tracker = new SdkExerciseCoverageTracker();
        SdkExerciseCoverageTracker::setCurrent($tracker);

        OpenApiResponseExplorer::exploreComponent('sdk-roundtrip', 'IntrospectResponse')
            ->each(static fn(GeneratedResponseCase $case): null => null);

        $this->assertSame([], $tracker->observationsForSpecOn('sdk-roundtrip'));
    }

    #[Test]
    public function is_deterministic_for_the_same_response_schema_and_seed(): void
    {
        $first = OpenApiResponseExplorer::explore('sdk-roundtrip', 'POST', '/oauth/introspect', 200, seed: 17);
        $second = OpenApiResponseExplorer::explore('sdk-roundtrip', 'POST', '/oauth/introspect', 200, seed: 17);

        $this->assertSame(
            json_encode(array_map(static fn(GeneratedResponseCase $case): mixed => $case->body, $first->cases)),
            json_encode(array_map(static fn(GeneratedResponseCase $case): mixed => $case->body, $second->cases)),
        );
        $this->assertSame(
            array_map(static fn(GeneratedResponseCase $case): ?string => $case->pinnedBranch, $first->cases),
            array_map(static fn(GeneratedResponseCase $case): ?string => $case->pinnedBranch, $second->cases),
        );
    }

    #[Test]
    public function omitted_seed_uses_a_replayable_deterministic_zero_seed(): void
    {
        $first = OpenApiResponseExplorer::explore('sdk-roundtrip', 'POST', '/oauth/introspect', 200);
        $second = OpenApiResponseExplorer::explore('sdk-roundtrip', 'POST', '/oauth/introspect', 200);
        $replayed = OpenApiResponseExplorer::explore(
            'sdk-roundtrip',
            'POST',
            '/oauth/introspect',
            200,
            seed: 0,
        );

        $this->assertSame(0, $first->cases[0]->seed);
        $this->assertStringContainsString('seed: 0', $first->cases[0]->replaySnippet());
        $this->assertSame(
            json_encode(array_map(static fn(GeneratedResponseCase $case): mixed => $case->body, $first->cases)),
            json_encode(array_map(static fn(GeneratedResponseCase $case): mixed => $case->body, $second->cases)),
        );
        $this->assertSame(
            json_encode(array_map(static fn(GeneratedResponseCase $case): mixed => $case->body, $first->cases)),
            json_encode(array_map(static fn(GeneratedResponseCase $case): mixed => $case->body, $replayed->cases)),
        );
    }

    #[Test]
    public function normalizes_content_type_and_replays_the_matched_path_template(): void
    {
        $cases = OpenApiResponseExplorer::explore(
            'sdk-roundtrip',
            'GET',
            '/accounts/123',
            200,
            contentType: 'Application/JSON; charset=UTF-8',
            seed: 9,
        );

        $this->assertCount(1, $cases);
        $this->assertSame('application/json', $cases->cases[0]->contentType);
        $this->assertStringContainsString("'GET', '/accounts/{accountId}', 200", $cases->cases[0]->replaySnippet());
    }

    #[Test]
    public function appends_requested_extra_cases_when_the_schema_has_no_choice_points(): void
    {
        $this->assertCount(
            1,
            OpenApiResponseExplorer::explore('sdk-roundtrip', 'GET', '/accounts/123', 200, extraCases: 0),
        );
        $this->assertCount(
            2,
            OpenApiResponseExplorer::explore('sdk-roundtrip', 'GET', '/accounts/123', 200, extraCases: 1),
        );
        $this->assertCount(
            3,
            OpenApiResponseExplorer::explore('sdk-roundtrip', 'GET', '/accounts/123', 200, extraCases: 2),
        );
    }

    #[Test]
    public function preserves_case_sensitive_openapi_32_additional_operation_names(): void
    {
        $cases = OpenApiResponseExplorer::explore(
            'sdk-roundtrip',
            'CopyThing',
            '/custom-operation',
            200,
            seed: 1,
        );

        $this->assertCount(1, $cases);
        $this->assertStringContainsString("'CopyThing', '/custom-operation'", $cases->cases[0]->replaySnippet());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outcome=MethodNotDefined');

        OpenApiResponseExplorer::explore('sdk-roundtrip', 'copything', '/custom-operation', 200, seed: 1);
    }

    #[Test]
    public function rejects_negative_extra_cases_at_the_public_boundary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('OpenApiResponseExplorer::explore() requires extraCases >= 0');

        OpenApiResponseExplorer::explore(
            'sdk-roundtrip',
            'POST',
            '/oauth/introspect',
            200,
            extraCases: -1,
        );
    }

    #[Test]
    #[DataProvider('provideRejects_unsupported_response_outcomes_loudlyCases')]
    public function rejects_unsupported_response_outcomes_loudly(
        string $path,
        string $method,
        int $status,
        ?string $contentType,
        string $outcome,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outcome=' . $outcome);

        OpenApiResponseExplorer::explore(
            'sdk-roundtrip',
            $method,
            $path,
            $status,
            $contentType,
        );
    }

    #[Test]
    #[DataProvider('providePreserves_structured_resolution_failuresCases')]
    public function preserves_structured_resolution_failures(
        string $path,
        string $method,
        int $status,
        string $outcome,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outcome=' . $outcome);

        OpenApiResponseExplorer::explore('sdk-roundtrip', $method, $path, $status);
    }

    #[Test]
    #[DataProvider('provideGenerates_map_values_that_satisfy_an_openapi_30_exclusive_boundCases')]
    public function generates_map_values_that_satisfy_an_openapi_30_exclusive_bound(string $path): void
    {
        $cases = OpenApiResponseExplorer::explore('fuzz-map-values', 'GET', $path, 200, extraCases: 3);

        $this->assertCount(4, $cases);
        foreach ($cases as $case) {
            if ($path === '/additional-properties') {
                $this->assertNotSame([], (array) $case->body);
            }
            foreach ((array) $case->body as $value) {
                $this->assertIsInt($value);
                $this->assertGreaterThan(5, $value);
            }
        }
    }

    /**
     * Every case is checked against its converted schema while generated;
     * the largest body shows the minProperties or maxProperties fill ran.
     */
    #[Test]
    #[DataProvider('provideFills_objects_with_names_their_name_keywords_acceptCases')]
    public function fills_objects_with_names_their_name_keywords_accept(string $spec, string $path, int $filled): void
    {
        $cases = OpenApiResponseExplorer::explore($spec, 'GET', $path, 200, seed: 1, extraCases: 5);

        $this->assertCount(6, $cases);
        $this->assertSame($filled, max(array_map(static fn(GeneratedResponseCase $case): int => count((array) $case->body), $cases->cases)));
    }

    #[Test]
    public function refuses_an_object_no_fill_name_can_satisfy(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Object schema at '#' cannot be generated: minProperties is 1");

        OpenApiResponseExplorer::explore('fuzz-fill-names-3.1', 'GET', '/unevaluated-properties', 200);
    }

    #[Test]
    #[DataProvider('provideGenerates_a_discriminated_one_of_below_the_root_schemaCases')]
    public function generates_a_discriminated_one_of_below_the_root_schema(
        string $spec,
        string $path,
        int $extraCases,
        bool $coversBoth,
    ): void {
        $cases = OpenApiResponseExplorer::explore($spec, 'GET', $path, 200, seed: 1, extraCases: $extraCases);

        $validator = new OpenApiResponseValidator();
        $kinds = [];
        foreach ($cases as $case) {
            $result = $validator->validateWithoutRecording($spec, 'GET', $path, 200, DecodedBody::fromLegacy($case->body), 'application/json');
            $this->assertTrue($result->isValid(), $result->errorMessage());
            $encoded = (string) json_encode($case->body);
            foreach (['cat', 'dog'] as $kind) {
                if (str_contains($encoded, '"kind":"' . $kind . '"')) {
                    $kinds[$kind] = true;
                }
            }
        }

        $this->assertSame($coversBoth ? ['cat', 'dog'] : ['cat'], array_keys($kinds));
    }

    /**
     * Branches that leave the discriminator open (`kind: {type: string}`)
     * cannot rule out a route to a sibling by themselves; the route is
     * realized through its own branch instead (#993).
     *
     * @param list<string> $members
     * @param ?list<string> $kinds
     */
    #[Test]
    #[DataProvider('provideGenerates_a_discriminated_one_of_whose_branches_do_not_pin_the_propertyCases')]
    public function generates_a_discriminated_one_of_whose_branches_do_not_pin_the_property(
        string $spec,
        string $path,
        int $extraCases,
        array $members,
        ?array $kinds,
    ): void {
        $cases = OpenApiResponseExplorer::explore($spec, 'GET', $path, 200, seed: 1, extraCases: $extraCases);

        $validator = new OpenApiResponseValidator();
        $seenMembers = [];
        $seenKinds = [];
        $walk = static function (mixed $value) use (&$walk, &$seenMembers, &$seenKinds): void {
            if (!is_array($value)) {
                return;
            }
            foreach ($value as $name => $member) {
                $seenMembers[$name] = true;
                if ($name === 'kind' && is_string($member)) {
                    $seenKinds[$member] = true;
                }
                $walk($member);
            }
        };
        foreach ($cases as $case) {
            $result = $validator->validateWithoutRecording($spec, 'GET', $path, 200, DecodedBody::fromLegacy($case->body), 'application/json');
            $this->assertTrue($result->isValid(), $result->errorMessage());
            $walk(json_decode((string) json_encode($case->body), true));
        }

        foreach ($members as $member) {
            $this->assertArrayHasKey($member, $seenMembers);
        }
        if ($kinds !== null) {
            $seenKinds = array_keys($seenKinds);
            sort($seenKinds);
            $this->assertSame($kinds, $seenKinds);
        }
    }

    /**
     * The default-mapping subtype is reached through its own name, through
     * an unmapped discriminator value, and without the property (#993).
     */
    #[Test]
    #[TestWith([0])]
    #[TestWith([4])]
    public function generates_the_default_mapping_pets_of_the_3_2_fixture(int $extraCases): void
    {
        $cases = OpenApiResponseExplorer::explore('openapi-3.2', 'GET', '/v1/pets/{petId}', 200, seed: 1, extraCases: $extraCases);

        $validator = new OpenApiResponseValidator();
        $members = [];
        $withoutKind = 0;
        $unmappedKind = 0;
        foreach ($cases as $case) {
            $result = $validator->validateWithoutRecording('openapi-3.2', 'GET', '/v1/pets/{petId}', 200, DecodedBody::fromLegacy($case->body), 'application/json');
            $this->assertTrue($result->isValid(), $result->errorMessage());
            $body = json_decode((string) json_encode($case->body), true);
            $this->assertIsArray($body);
            foreach (array_keys($body) as $name) {
                $members[$name] = true;
            }
            if (!isset($body['kind'])) {
                $withoutKind++;
            } elseif (!in_array($body['kind'], ['cat', 'dog', 'Cat', 'Dog', 'OtherPet'], true)) {
                $unmappedKind++;
            }
        }

        foreach (['lives', 'barks', 'name'] as $member) {
            $this->assertArrayHasKey($member, $members);
        }
        $this->assertGreaterThanOrEqual(1, $withoutKind);
        $this->assertGreaterThanOrEqual(1, $unmappedKind);
    }

    #[Test]
    public function keeps_the_seeded_output_of_a_pinned_discriminator_that_generates_on_the_dead_route_pass(): void
    {
        // These generate on the dead-route pass (#989); the last-resort pass
        // after it (#993) must not move a single case. Discriminator values,
        // not faker-produced values: they do not vary across faker versions.
        $kinds = static fn(string $path, string ...$at): array => array_map(
            static function (GeneratedResponseCase $case) use ($at): mixed {
                $value = json_decode((string) json_encode($case->body), true);
                foreach ([...$at, 'kind'] as $name) {
                    $value = is_array($value) ? $value[$name] ?? null : null;
                }

                return $value;
            },
            OpenApiResponseExplorer::explore('nested-discriminator-3.1', 'GET', $path, 200, seed: 1)->cases,
        );

        $this->assertSame(['cat', 'dog', 'cat', 'dog'], $kinds('/root'));
        $this->assertSame(['cat', 'dog', 'cat', 'dog'], $kinds('/property', 'p'));
    }

    #[Test]
    public function keeps_the_seeded_output_of_a_discriminated_any_of_that_generates_without_the_fallback(): void
    {
        // The historical pass generates this schema, so the dead-route
        // fallback (#989) must not move a single case.
        // Member names and the discriminator, not faker-produced values: they
        // show which historical round was adopted and do not vary across
        // faker versions.
        $shapes = array_map(
            static fn(GeneratedResponseCase $case): array => array_map(
                static fn(mixed $value): mixed => is_array($value) || is_object($value) ? ((array) $value)['kind'] ?? null : null,
                (array) $case->body,
            ),
            OpenApiResponseExplorer::explore('nested-discriminator-3.1', 'GET', '/optional-any-of', 200, seed: 1)->cases,
        );

        $this->assertSame(
            [['p' => 'cat'], ['q' => null], ['p' => 'cat'], ['p' => 'dog', 'q' => null],
                ['p' => 'cat'], ['p' => 'dog'], ['q' => null], ['property0' => null]],
            $shapes,
        );
    }

    #[Test]
    #[DataProvider('provideGenerates_a_discriminated_one_of_under_unique_items_prefix_items_or_all_ofCases')]
    public function generates_a_discriminated_one_of_under_unique_items_prefix_items_or_all_of(
        string $spec,
        string $path,
        int $extraCases,
    ): void {
        $cases = OpenApiResponseExplorer::explore($spec, 'GET', $path, 200, seed: 1, extraCases: $extraCases);

        $validator = new OpenApiResponseValidator();
        $kinds = [];
        foreach ($cases as $case) {
            $result = $validator->validateWithoutRecording($spec, 'GET', $path, 200, DecodedBody::fromLegacy($case->body), 'application/json');
            $this->assertTrue($result->isValid(), $result->errorMessage());
            $encoded = (string) json_encode($case->body);
            if ($path === '/unique') {
                $this->assertIsArray($case->body);
                $this->assertGreaterThanOrEqual(2, count($case->body));
                $this->assertSame(
                    count($case->body),
                    count(array_unique(array_map(static fn(mixed $item): string => (string) json_encode($item), $case->body))),
                    $encoded,
                );
            }
            foreach (['cat', 'dog'] as $kind) {
                if (str_contains($encoded, '"kind":"' . $kind . '"')) {
                    $kinds[$kind] = true;
                }
            }
        }

        $this->assertSame(['cat', 'dog'], array_keys($kinds));
    }

    #[Test]
    public function keeps_the_seeded_output_of_discriminated_items_that_generate_on_the_dead_route_pass(): void
    {
        // The dead-route pass (#989) generates this schema, so the last
        // pass (#994) must not move a single case. Discriminator values, not
        // faker-produced ones, measured at e1a3ef7e.
        $kinds = [];
        foreach (OpenApiResponseExplorer::explore('nested-discriminator-3.1', 'GET', '/items', 200, seed: 1)->cases as $case) {
            $this->assertIsArray($case->body);
            foreach ($case->body as $item) {
                $kinds[] = ((array) $item)['kind'] ?? null;
            }
        }

        $this->assertSame(
            ['cat', 'cat', 'cat', 'dog', 'dog', 'dog', 'cat', 'cat', 'cat', 'dog', 'dog', 'dog'],
            $kinds,
        );
    }
}
