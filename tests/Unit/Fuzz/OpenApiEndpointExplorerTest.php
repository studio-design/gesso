<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const PHP_URL_PATH;
use const PHP_URL_QUERY;

use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Fuzz\ExplorationCaseKind;
use Studio\Gesso\Fuzz\ExplorationCases;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\ParameterWireCheck;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\ReportsFormTargets;

use function array_keys;
use function array_unique;
use function base64_decode;
use function count;
use function json_decode;
use function json_encode;
use function parse_str;
use function parse_url;
use function str_split;
use function strlen;
use function substr;

class OpenApiEndpointExplorerTest extends TestCase
{
    use ReportsFormTargets;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideEvery_invalid_form_case_breaks_its_target_on_the_wireCases(): iterable
    {
        yield 'array and enum' => ['fuzz-export', '/tokens'];
        yield 'compositions and nested objects' => ['fuzz-form-targets', '/forms'];
        yield 'names the pointer encodes' => ['fuzz-form-targets', '/names'];
        yield 'one required field' => ['contract-checks', '/oauth/revoke'];
        yield 'empty values' => ['contract-checks', '/oauth/form-shapes'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDrops_a_parameter_mutation_that_empties_an_optional_object_parameterCases(): iterable
    {
        yield 'query' => ['/filter', 'query/name required'];
        yield 'header' => ['/header-object', 'header/name required'];
        // A required header gets a removal target; an empty object must not stand in for it.
        yield 'required header' => ['/required-header-object', 'header/name required'];
        // `page` is not a property of the exploded `filter`, so `?page=…` alone leaves it absent.
        yield 'exploded form object' => ['/form-object', 'query/name required'];
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideExplores_a_number_with_fractional_bounds_without_a_generator_defectCases(): iterable
    {
        yield 'inclusive bounds (issue reproduction)' => ['/prices', 1666033708];
        // OpenAPI 3.0 boolean exclusive bounds, converted to the numeric form.
        yield 'exclusive bounds' => ['/discounts', 4];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideKeeps_the_sendable_filler_member_of_an_otherwise_empty_mapCases(): iterable
    {
        foreach (['names', 'ap-string'] as $schema) {
            yield "{$schema} query form" => ['GET', "/{$schema}/query-form", "/{$schema}/query-form?property0=value"];
            yield "{$schema} query deepObject" => ['GET', "/{$schema}/query-deep", "/{$schema}/query-deep?f%5Bproperty0%5D=value"];
            yield "{$schema} header" => ['GET', "/{$schema}/header", "/{$schema}/header H=" . '{"f":"property0,value"}'];
            yield "{$schema} path" => ['GET', "/{$schema}/path/{f}", "/{$schema}/path/property0,value"];
            yield "{$schema} cookie" => ['GET', "/{$schema}/cookie", "/{$schema}/cookie C=property0=value"];
            yield "{$schema} form body" => ['POST', "/{$schema}/form-body", "/{$schema}/form-body body=property0=value"];
        }
    }

    #[Test]
    public function rejects_zero_cases(): void
    {
        $this->expectException(InvalidArgumentException::class);

        OpenApiEndpointExplorer::explore('petstore-3.0', 'POST', '/v1/pets', cases: 0);
    }

    #[Test]
    public function rejects_unsupported_openapi_version(): void
    {
        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage("Unsupported OpenAPI version: '3.3.0' (string)");

        OpenApiEndpointExplorer::explore('unsupported-version', 'GET', '/v1/pets', cases: 1);
    }

    #[Test]
    public function rejects_unknown_path(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not declared');

        OpenApiEndpointExplorer::explore('petstore-3.0', 'POST', '/does/not/exist', cases: 1);
    }

    #[Test]
    public function rejects_method_not_on_path(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Operation');

        // POST /v1/pets/{petId} is not declared in petstore-3.0
        OpenApiEndpointExplorer::explore('petstore-3.0', 'POST', '/v1/pets/{petId}', cases: 1);
    }

    #[Test]
    public function explores_a_body_with_a_required_date_time_property(): void
    {
        $cases = OpenApiEndpointExplorer::explore('formats-and-numeric', 'POST', '/v1/profile', cases: 3, seed: 1);

        $this->assertCount(3, $cases);
        foreach ($cases as $case) {
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/',
                $case->body['lastSeen'],
            );
        }
    }

    #[DataProvider('provideExplores_a_number_with_fractional_bounds_without_a_generator_defectCases')]
    #[Test]
    public function explores_a_number_with_fractional_bounds_without_a_generator_defect(string $path, int $seed): void
    {
        $cases = OpenApiEndpointExplorer::explore('fuzz-fractional-number-bounds', 'GET', $path, cases: 3, seed: $seed);

        $this->assertCount(3, $cases);
    }

    #[Test]
    public function returns_exploration_cases_collection(): void
    {
        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'POST', '/v1/pets', cases: 3, seed: 1);

        $this->assertInstanceOf(ExplorationCases::class, $cases);
        $this->assertCount(3, $cases);
        foreach ($cases as $case) {
            $this->assertInstanceOf(ExploredCase::class, $case);
            $this->assertSame(HttpMethod::POST, $case->method);
            $this->assertSame('/v1/pets', $case->matchedPath);
        }
    }

    #[Test]
    public function explores_openapi_32_query_operation(): void
    {
        $cases = OpenApiEndpointExplorer::explore('openapi-3.2', 'QUERY', '/v1/search', cases: 2, seed: 1);

        foreach ($cases as $case) {
            $this->assertSame(HttpMethod::QUERY, $case->method);
            $this->assertSame('/v1/search', $case->matchedPath);
            $this->assertIsArray($case->body);
            $this->assertArrayHasKey('term', $case->body);
        }
    }

    #[Test]
    public function generates_request_body_conforming_to_spec(): void
    {
        // POST /v1/pets requires { name: string, tag?: string|null }
        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'POST', '/v1/pets', cases: 5, seed: 7);

        $bodySchema = (object) [
            'type' => 'object',
            'required' => ['name'],
            'properties' => (object) [
                'name' => (object) ['type' => 'string'],
                'tag' => (object) ['type' => ['string', 'null']],
            ],
        ];
        $validator = new Validator();

        foreach ($cases as $case) {
            $this->assertIsArray($case->body, 'POST /v1/pets must produce an object body');
            $bodyJson = json_decode((string) json_encode($case->body));
            $result = $validator->validate($bodyJson, $bodySchema);
            $this->assertTrue($result->isValid(), 'generated body must satisfy spec schema');
        }
    }

    #[Test]
    public function generates_required_property_named_security_with_empty_schema(): void
    {
        $cases = OpenApiEndpointExplorer::explore(
            'fuzz-empty-security-property',
            'POST',
            '/payload',
            cases: 1,
            seed: 1,
        );

        foreach ($cases as $case) {
            $this->assertIsArray($case->body);
            $this->assertArrayHasKey('security', $case->body);
        }
    }

    #[Test]
    public function generates_query_parameter_values(): void
    {
        // POST /v1/pets has a `dryRun` boolean query parameter.
        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'POST', '/v1/pets', cases: 4, seed: 1);

        $sawValue = false;
        foreach ($cases as $case) {
            if (isset($case->query['dryRun'])) {
                $this->assertIsBool($case->query['dryRun']);
                $sawValue = true;
            }
        }
        $this->assertTrue($sawValue, 'at least one case should generate the dryRun query param');
    }

    #[Test]
    public function generated_boolean_query_round_trips_through_uri_and_request_validation(): void
    {
        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'POST', '/v1/pets', cases: 2, seed: 1);
        $validator = new OpenApiRequestValidator();
        $serialisedValues = [];

        foreach ($cases as $case) {
            $uri = $case->uri();
            $path = parse_url($uri, PHP_URL_PATH);
            $queryString = parse_url($uri, PHP_URL_QUERY);
            $this->assertIsString($path);
            $this->assertIsString($queryString);

            $query = [];
            parse_str($queryString, $query);
            $serialisedValues[] = $query['dryRun'] ?? null;

            $result = $validator->validate(
                'petstore-3.0',
                'POST',
                $path,
                $query,
                [],
                DecodedBody::fromLegacy($case->body),
                'application/json',
            );

            $this->assertTrue($result->isValid(), $result->errorMessage());
        }

        $this->assertSame(['false', 'true'], $serialisedValues);
    }

    #[Test]
    public function generates_fixed_quantifier_pattern_for_query_parameter(): void
    {
        $first = OpenApiEndpointExplorer::explore(
            'fuzz-fixed-quantifier-query',
            'GET',
            '/oauth/callback',
            cases: 3,
            seed: 42,
        );
        $replayed = OpenApiEndpointExplorer::explore(
            'fuzz-fixed-quantifier-query',
            'GET',
            '/oauth/callback',
            cases: 3,
            seed: 42,
        );

        $states = [];
        $validator = new OpenApiRequestValidator();
        foreach ($first as $case) {
            $states[] = $case->query['state'];
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $case->query['state']);
            $uri = $case->uri();
            $path = parse_url($uri, PHP_URL_PATH);
            $queryString = parse_url($uri, PHP_URL_QUERY);
            $this->assertIsString($path);
            $this->assertIsString($queryString);
            $query = [];
            parse_str($queryString, $query);
            $result = $validator->validate(
                'fuzz-fixed-quantifier-query',
                'GET',
                $path,
                $query,
                [],
                DecodedBody::absent(),
            );
            $this->assertTrue($result->isValid(), $result->errorMessage());
        }

        $replayedStates = [];
        foreach ($replayed as $case) {
            $replayedStates[] = $case->query['state'];
        }

        $this->assertSame($states, $replayedStates);
        $this->assertCount(3, array_unique($states));
        $this->assertGreaterThan(1, count(array_unique(str_split($states[1]))));
    }

    #[Test]
    public function generates_path_parameters_for_template_form(): void
    {
        // /v1/pets/{petId} has a path param `petId` of type integer.
        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'GET', '/v1/pets/{petId}', cases: 2, seed: 1);

        foreach ($cases as $case) {
            $this->assertSame('/v1/pets/{petId}', $case->matchedPath);
            $this->assertArrayHasKey('petId', $case->pathParams);
        }
    }

    #[Test]
    public function generated_boolean_path_round_trips_through_uri_and_request_validation(): void
    {
        $cases = OpenApiEndpointExplorer::explore(
            'fuzz-boolean-path',
            'GET',
            '/flags/{enabled}',
            cases: 2,
            seed: 1,
        );
        $validator = new OpenApiRequestValidator();
        $uris = [];

        foreach ($cases as $case) {
            $uri = $case->uri();
            $uris[] = $uri;
            $result = $validator->validate('fuzz-boolean-path', 'GET', $uri, [], [], DecodedBody::absent());

            $this->assertTrue($result->isValid(), $result->errorMessage());
        }

        $this->assertSame(['/flags/false', '/flags/true'], $uris);
    }

    #[Test]
    public function resolves_concrete_uri_to_spec_template(): void
    {
        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'GET', '/v1/pets/123', cases: 1, seed: 1);

        $this->assertCount(1, $cases);
        foreach ($cases as $case) {
            $this->assertSame('/v1/pets/{petId}', $case->matchedPath);
        }
    }

    #[Test]
    public function null_body_when_operation_has_no_request_body(): void
    {
        // GET /v1/pets has no requestBody.
        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'GET', '/v1/pets', cases: 2, seed: 1);

        foreach ($cases as $case) {
            $this->assertNull($case->body);
        }
    }

    #[Test]
    public function honors_strip_prefixes_for_concrete_uri(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs', stripPrefixes: ['/api']);

        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'GET', '/api/v1/pets/123', cases: 1, seed: 1);

        $this->assertCount(1, $cases);
        foreach ($cases as $case) {
            $this->assertSame('/v1/pets/{petId}', $case->matchedPath);
        }
    }

    #[Test]
    public function throws_when_required_request_body_has_no_schema(): void
    {
        // PUT /v1/pets/{petId} in petstore-3.0 declares `application/json: {}`
        // (required:true but no schema). Without a loud failure, every fuzzed
        // case would 4xx and the user would have no signal back to the
        // explorer.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requestBody.required: true');

        OpenApiEndpointExplorer::explore('petstore-3.0', 'PUT', '/v1/pets/{petId}', cases: 1);
    }

    #[Test]
    public function rejects_unsupported_http_method(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unsupported HTTP method 'TRACE'");

        OpenApiEndpointExplorer::explore('petstore-3.0', 'TRACE', '/v1/pets', cases: 1);
    }

    #[Test]
    public function exposes_method_as_http_method_enum(): void
    {
        $cases = OpenApiEndpointExplorer::explore('petstore-3.0', 'post', '/v1/pets', cases: 1, seed: 1);

        $this->assertCount(1, $cases);
        foreach ($cases as $case) {
            $this->assertSame(HttpMethod::POST, $case->method);
        }
    }

    #[Test]
    public function negative_exploration_requires_expected_status_classes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('expected HTTP status class');

        OpenApiEndpointExplorer::exploreInvalid('petstore-3.0', 'POST', '/v1/pets', [], cases: 1);
    }

    #[Test]
    public function negative_exploration_exposes_target_and_replay_metadata(): void
    {
        $cases = OpenApiEndpointExplorer::exploreInvalid(
            'petstore-3.0',
            'POST',
            '/v1/pets',
            expectedStatusClasses: [4],
            cases: 3,
            seed: 17,
        );

        foreach ($cases as $index => $case) {
            $this->assertSame(ExplorationCaseKind::Invalid, $case->kind);
            $this->assertNotNull($case->targetKeyword);
            $this->assertSame([4], $case->expectedStatusClasses);
            $this->assertSame(17, $case->seed);
            $this->assertSame($index, $case->caseIndex);
            $this->assertNotSame('', $case->replayToken());
        }
    }

    #[Test]
    public function explores_an_operation_whose_only_body_media_type_is_form_urlencoded(): void
    {
        // Issue #498: generated form cases must validate as the form they are.
        $validator = new OpenApiRequestValidator();

        foreach (OpenApiEndpointExplorer::explore('contract-checks', 'POST', '/oauth/token', 3, seed: 7) as $case) {
            $this->assertSame('application/x-www-form-urlencoded', $case->contentType);
            $this->assertIsString($case->bodyAsFormFields()['grant_type'] ?? null);

            $result = $validator->validate('contract-checks', 'POST', '/oauth/token', [], [], DecodedBody::fromLegacy($case->bodyAsString()), $case->contentType);
            $this->assertTrue($result->isValid(), $result->errorMessage());
            $this->assertFalse($result->isSkipped());
        }
    }

    #[Test]
    public function prefers_json_over_a_form_media_type(): void
    {
        foreach (OpenApiEndpointExplorer::explore('contract-checks', 'POST', '/oauth/form-or-json', 1, seed: 7) as $case) {
            $this->assertSame('application/json', $case->contentType);
        }
    }

    #[Test]
    public function still_throws_for_a_required_multipart_only_body(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/requestBody\.required: true.*multipart\/form-data/s');

        OpenApiEndpointExplorer::explore('contract-checks', 'POST', '/uploads/multipart-only', 1);
    }

    #[Test]
    public function every_invalid_form_case_is_rejected_on_the_wire(): void
    {
        // A form carries strings and drops empty / null fields, so a mutation
        // that is invalid as JSON can be valid as a form (`"42"` is a fine
        // string, `tags=[]` disappears). Only the ones that survive are kept.
        $validator = new OpenApiRequestValidator();
        $targets = [];
        foreach (['/oauth/revoke', '/oauth/form-shapes'] as $path) {
            foreach (OpenApiEndpointExplorer::exploreInvalid('contract-checks', 'POST', $path, [4], 30, seed: 7) as $case) {
                $this->assertSame('application/x-www-form-urlencoded', $case->contentType);
                if ($case->body !== null) {
                    $result = $validator->validate('contract-checks', 'POST', $path, [], ['X-Api-Key' => 'k'], DecodedBody::fromLegacy($case->bodyAsString()), $case->contentType);
                    $this->assertFalse($result->isValid(), "{$path} {$case->targetPointer} {$case->targetKeyword}");
                }
                $targets[] = $case->targetPointer . ' ' . $case->targetKeyword;
            }
        }

        $this->assertContains('body/token maxLength', $targets);
        $this->assertContains('body/token_type_hint enum', $targets);
        $this->assertNotContains('body/tags minItems', $targets);
    }

    #[Test]
    #[DataProvider('provideEvery_invalid_form_case_breaks_its_target_on_the_wireCases')]
    public function every_invalid_form_case_breaks_its_target_on_the_wire(string $spec, string $path): void
    {
        // Issue #1122: `scopes=not-an-array` reads as a one-item list, so it
        // breaks the item's `enum`, not `type`.
        foreach (OpenApiEndpointExplorer::exploreInvalid($spec, 'POST', $path, [4], 60, seed: 1) as $case) {
            $wire = $case->bodyAsString();
            $this->assertTrue(
                self::reportsFormTarget($spec, $path, $wire, substr((string) $case->targetPointer, strlen('body')), (string) $case->targetKeyword),
                "{$case->targetPointer} {$case->targetKeyword}: {$wire}",
            );
        }
    }

    #[Test]
    public function keeps_the_form_targets_that_survive_encoding(): void
    {
        // Not `type` of `scopes` and `email`, nor `minItems`: as a form,
        // `not-an-array` is a list, `42` is a string, and `[]` is absent.
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-form-targets', 'POST', '/forms', [4], 60, seed: 1) as $case) {
            $targets[$case->targetPointer . ' ' . $case->targetKeyword] = true;
        }

        $this->assertSame([
            'body required',
            'body/scopes required',
            'body/email required',
            'body/code required',
            'body/pet required',
            'body/meta required',
            'body/email format',
            'body/code allOf',
            'body/pet oneOf',
            'body/meta type',
            'body/meta/level required',
            'body/meta/__unexpected__ additionalProperties',
            'body/meta/level type',
            'body/meta/level maximum',
        ], array_keys($targets));
    }

    #[Test]
    public function keeps_the_form_targets_of_names_the_pointer_encodes(): void
    {
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-form-targets', 'POST', '/names', [4], 20, seed: 1) as $case) {
            $targets[$case->targetPointer . ' ' . $case->targetKeyword] = true;
        }

        $this->assertArrayHasKey('body/é minLength', $targets);
        $this->assertArrayHasKey('body/a~0b minLength', $targets);
        $this->assertArrayHasKey('body/名前 allOf', $targets);
    }

    #[Test]
    public function drops_an_oas_32_cookie_parameter_the_validator_rejects_as_a_spec_error(): void
    {
        // #889: the explorer reads parameters through the same collector as
        // the validator, so a 3.2 `explode: false` array cookie is dropped
        // like any other malformed declaration instead of being explored.
        // (An exploded array cookie has no sendable mutation either: its
        // repeated name does not fit a cookie map, #929.)
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('cookie-explode-matrix', 'GET', '/form/object/true', [4], 1, seed: 7) as $case) {
            $targets[] = $case->targetPointer;
        }
        $this->assertContains('cookie', $targets);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('has no supported invalid mutation target');
        OpenApiEndpointExplorer::exploreInvalid('cookie-explode-matrix', 'GET', '/form/array/false', [4], 1, seed: 7);
    }

    #[Test]
    public function every_invalid_parameter_case_is_rejected_on_the_wire(): void
    {
        // Issue #819: a parameter travels as text, so `42` for a string is the
        // valid string "42". Only mutations that stay invalid on the wire count.
        $pageTypeCases = 0;
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', '/search/{scope}', [4], 60, seed: 7) as $case) {
            $targets[] = $case->targetPointer . ' ' . $case->targetKeyword;
            [, $path, $query, $headers] = $this->assertRejectedOnWire($case);
            $this->assertNotSame('/search/42', $path);
            $this->assertNotSame('42', $query['search'] ?? null);
            $this->assertNotSame('42', $query['filter[name]'] ?? null);
            $this->assertNotSame('42', $headers['X-Trace'] ?? null);
            if (($query['page'] ?? null) === 'not-a-number') {
                $pageTypeCases++;
            }
        }

        $this->assertGreaterThan(0, $pageTypeCases, 'An integer query parameter keeps its type mutation.');
        // #839: an absent path parameter goes out as the literal `{scope}`.
        $this->assertNotContains('path required', $targets);
        // #840: `filter` requires two properties, so removing one leaves it on the wire.
        $this->assertContains('query/name required', $targets);
    }

    #[Test]
    #[DataProvider('provideDrops_a_parameter_mutation_that_empties_an_optional_object_parameterCases')]
    public function drops_a_parameter_mutation_that_empties_an_optional_object_parameter(string $path, string $emptied): void
    {
        // Issue #840: removing the only property leaves the parameter `{}`,
        // which is not sent, so the request goes out without it and is valid.
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', $path, [4], 12, seed: 7) as $case) {
            $targets[] = $case->targetPointer . ' ' . $case->targetKeyword;
            $this->assertRejectedOnWire($case);
        }

        $this->assertNotContains($emptied, $targets);
    }

    #[Test]
    public function keeps_a_type_mutation_of_a_query_parameter_whose_name_has_a_dot(): void
    {
        // The wire check must keep `page.size`; parse_str() would read it as `page_size`.
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', '/dotted', [4], 4, seed: 7) as $case) {
            $targets[] = $case->uri();
        }

        $this->assertContains('/dotted?page.size=not-a-number', $targets);
    }

    #[Test]
    public function a_query_name_php_renames_is_not_generatable_in_php_syntax(): void
    {
        // parse_str() reads `page.size` as `page_size`, so the value never arrives.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("query parameter 'page.size' does not arrive as generated");

        OpenApiEndpointExplorer::explore('fuzz-string-parameters', 'GET', '/dotted', 1, seed: 7, querySyntax: QuerySyntax::Php);
    }

    #[Test]
    public function a_required_parameter_that_must_stay_empty_is_not_generatable(): void
    {
        // `ids` is required with `maxItems: 0`: an empty list sends nothing.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("query parameter 'ids' does not arrive as generated");

        OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', '/attribution', [4], 1, seed: 7);
    }

    #[Test]
    public function keeps_a_max_items_mutation_of_a_query_array(): void
    {
        // Issue #843: a lone `ids=not-an-array` is the valid one-item list
        // `["not-an-array"]`, so it is not a wrong-type case.
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', '/ids', [4], 4, seed: 7) as $case) {
            $targets[] = $case->targetPointer . ' ' . $case->targetKeyword;
            $this->assertRejectedOnWire($case);
        }

        $this->assertContains('query maxItems', $targets);
    }

    #[Test]
    public function every_nested_array_parameter_case_is_rejected_on_the_wire(): void
    {
        // Issue #843: the validator reads a lone value as a one-item list
        // inside a deepObject property too.
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', '/ids-nested', [4], 20, seed: 7, querySyntax: QuerySyntax::Php) as $case) {
            $targets[] = $case->targetPointer . ' ' . $case->targetKeyword;
            $this->assertRejectedOnWire($case, QuerySyntax::Php);
        }

        $this->assertContains('query/tags maxItems', $targets);
        // `codes=not-an-array` is a list whose item is no integer: not an array type case.
        $this->assertNotContains('query/codes type', $targets);
    }

    #[Test]
    public function a_nested_deep_object_is_not_generatable_in_openapi_syntax(): void
    {
        // OAS defines no spelling for a deepObject's nested values.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("query parameter 'filter' does not arrive as generated");

        OpenApiEndpointExplorer::explore('fuzz-string-parameters', 'GET', '/ids-nested', 20, seed: 7);
    }

    #[Test]
    public function keeps_a_type_mutation_of_an_array_under_an_untyped_object_parameter(): void
    {
        // Without `type: object` on the parent the validator does not coerce
        // `tags`, so a lone `filter[tags]=not-an-array` stays a string (#843).
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', '/ids-untyped-parent', [4], 4, seed: 7, querySyntax: QuerySyntax::Php) as $case) {
            $targets[] = $case->targetPointer . ' ' . $case->targetKeyword;
            $this->assertRejectedOnWire($case, QuerySyntax::Php);
        }

        $this->assertContains('query/tags type', $targets);
    }

    #[Test]
    public function an_unconstrained_string_query_parameter_has_no_invalid_target(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no supported invalid mutation target');

        OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', '/only-string', [4], 1, seed: 7);
    }

    #[Test]
    public function keeps_an_empty_object_field_an_object_on_the_wire(): void
    {
        $validator = new OpenApiRequestValidator();
        foreach (OpenApiEndpointExplorer::explore('contract-checks', 'POST', '/oauth/form-shapes', 5, seed: 7) as $case) {
            $result = $validator->validate('contract-checks', 'POST', '/oauth/form-shapes', [], [], DecodedBody::fromLegacy($case->bodyAsString()), $case->contentType);
            $this->assertTrue($result->isValid(), $result->errorMessage());
            $this->assertStringContainsString('meta=%7B', $case->bodyAsString());
        }
    }

    #[Test]
    public function throws_for_a_valid_form_body_a_form_cannot_express(): void
    {
        // A required list that must stay empty vanishes from a form.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('once form-encoded');

        OpenApiEndpointExplorer::explore('contract-checks', 'POST', '/oauth/form-required-empty-list', 1, seed: 7);
    }

    #[Test]
    public function throws_for_a_required_form_body_that_serializes_to_nothing(): void
    {
        // An empty form body reaches the validator as absent, so a required
        // one cannot be sent — even though `{}` satisfies the schema.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('once form-encoded');

        OpenApiEndpointExplorer::explore('contract-checks', 'POST', '/oauth/form-required-empty-object', 1, seed: 7);
    }

    #[Test]
    public function throws_for_a_required_null_form_body(): void
    {
        // A null form body goes out empty, which the validator reads as a
        // missing required body — even though the schema accepts null.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('once form-encoded');

        OpenApiEndpointExplorer::explore('contract-checks', 'POST', '/oauth/form-required-nullable', 5, seed: 7);
    }

    /**
     * A style the location does not allow is an invalid declaration (#958):
     * every entry point refuses it with the request validator's message
     * instead of generating cases without the parameter.
     */
    #[Test]
    public function a_style_the_location_does_not_allow_is_refused_by_every_entry_point(): void
    {
        $message = "Malformed parameter 'header.v' for GET /header/matrix: declares 'style: matrix', which OpenAPI 3.1 does not allow for an 'in: header' parameter (allowed: simple). The declaration is invalid in spec 'parameter-style-locations'";
        $entryPoints = [
            'explore' => static fn(): mixed => OpenApiEndpointExplorer::explore('parameter-style-locations', 'GET', '/header/matrix', 1, seed: 1),
            'exploreInvalid' => static fn(): mixed => OpenApiEndpointExplorer::exploreInvalid('parameter-style-locations', 'GET', '/header/matrix', [4], 1, seed: 1),
            'exploreUriOnly' => static fn(): mixed => OpenApiEndpointExplorer::exploreUriOnly('parameter-style-locations', 'GET', '/header/matrix', 1, seed: 1),
        ];
        foreach ($entryPoints as $name => $explore) {
            try {
                $explore();
                $this->fail("{$name} explored an invalid declaration");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $name);
            }
        }

        $this->assertCount(1, OpenApiEndpointExplorer::explore('parameter-style-locations', 'GET', '/header/simple', 1, seed: 1));
    }

    /**
     * The filler member of a map that generates no members is what makes a
     * required parameter or form body sendable at all; `{}` has no wire form.
     */
    #[Test]
    #[DataProvider('provideKeeps_the_sendable_filler_member_of_an_otherwise_empty_mapCases')]
    public function keeps_the_sendable_filler_member_of_an_otherwise_empty_map(string $method, string $path, string $expected): void
    {
        $cases = OpenApiEndpointExplorer::explore('fuzz-map-parameters', $method, $path, cases: 3, seed: 1);

        $this->assertCount(3, $cases);
        foreach ($cases as $case) {
            $wire = $case->uri();
            if ($case->headers !== []) {
                $wire .= ' H=' . json_encode($case->wireHeaders());
            }
            if ($case->cookieHeader() !== null) {
                $wire .= ' C=' . $case->cookieHeader();
            }
            if ($method === 'POST') {
                $wire .= ' body=' . $case->bodyAsString();
            }
            $this->assertSame($expected, $wire);
        }
    }

    #[Test]
    public function explores_an_https_only_uri_for_every_seed(): void
    {
        for ($seed = 1; $seed <= 50; $seed++) {
            $body = OpenApiEndpointExplorer::explore('fuzz-format-pattern', 'POST', '/links', cases: 1, seed: $seed)->cases[0]->body;
            $this->assertStringStartsWith('https://', $body['target'], "seed {$seed}");

            $query = OpenApiEndpointExplorer::explore('fuzz-format-pattern', 'GET', '/links', cases: 1, seed: $seed)->cases[0]->query;
            $this->assertStringStartsWith('https://', $query['target'], "seed {$seed}");
        }
    }

    #[Test]
    public function explores_invalid_cases_of_an_https_only_uri(): void
    {
        $keywords = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-format-pattern', 'POST', '/links', [4], cases: 20, seed: 1) as $case) {
            $keywords[] = $case->targetKeyword;
        }

        $this->assertCount(20, $keywords);
        $this->assertContains('type', $keywords);
    }

    #[Test]
    public function targets_property_names_that_need_pointer_escaping(): void
    {
        // Issue #1118: `a/b` read as two segments, so its mutations were dropped.
        $bodies = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-escaped-names', 'POST', '/body', [4], 8, seed: 1) as $case) {
            $bodies[$case->targetPointer . ' ' . $case->targetKeyword] = $case->body;
        }
        $this->assertSame(['c~d' => 'y'], $bodies['body/a~1b required'] ?? null);
        $this->assertSame(['a/b' => 'x'], $bodies['body/c~0d required'] ?? null);
        $this->assertNotSame('x', $bodies['body/a~1b enum']['a/b'] ?? 'x');
        $this->assertNotSame('y', $bodies['body/c~0d enum']['c~d'] ?? 'y');

        // A parameter keeps a mutation only when the validator reports that pointer.
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-escaped-names', 'GET', '/filter', [4], 8, seed: 1) as $case) {
            $targets[] = $case->targetPointer . ' ' . $case->targetKeyword;
        }
        foreach (['query/a~1b required', 'query/c~0d required', 'query/a~1b enum', 'query/c~0d enum'] as $target) {
            $this->assertContains($target, $targets);
        }
    }

    #[Test]
    public function the_target_parameter_survives_a_copy_and_stays_out_of_the_replay_token(): void
    {
        $case = OpenApiEndpointExplorer::exploreInvalid('fuzz-export-targets', 'GET', '/prices', [4], 3, seed: 1)->cases[2];

        $this->assertSame('scale', $case->targetParameter);
        $this->assertSame('scale', $case->withHeaders(['X-Trace' => 'a'])->targetParameter);
        $this->assertSame(
            ['method', 'path', 'seed', 'case', 'kind', 'keyword', 'pointer', 'syntax'],
            array_keys(json_decode((string) base64_decode($case->replayToken(), true), true)),
        );
        $this->assertNull(OpenApiEndpointExplorer::explore('fuzz-export-targets', 'GET', '/prices', 1, seed: 1)->cases[0]->targetParameter);
    }

    #[Test]
    public function explores_a_path_listed_twice_under_the_one_that_declares_the_method(): void
    {
        foreach (['/users/{name}', '/users/{id}', '/users/ann'] as $path) {
            $case = OpenApiEndpointExplorer::explore('identical-paths', 'GET', $path, 1, seed: 1)->cases[0];

            $this->assertSame(['/users/{name}', ['name']], [$case->matchedPath, array_keys($case->pathParams)]);
        }
    }

    /**
     * Rebuild the request as the server receives it in the case's query
     * syntax and assert it is invalid.
     *
     * @return array{string, string, array<array-key, mixed>, array<string, string>}
     */
    private function assertRejectedOnWire(ExploredCase $case, QuerySyntax $syntax = QuerySyntax::OpenApi): array
    {
        $uri = $case->uri();
        $path = parse_url($uri, PHP_URL_PATH);
        $this->assertIsString($path);
        $queryString = (string) parse_url($uri, PHP_URL_QUERY);
        $query = ParameterWireCheck::readQuery($queryString, $syntax);
        $headers = $case->wireHeaders();

        $result = (new OpenApiRequestValidator())->validate('fuzz-string-parameters', 'GET', $path, $query, $headers, DecodedBody::absent(), rawQueryString: $queryString === '' ? null : $queryString);
        $this->assertFalse($result->isValid(), "{$uri} {$case->targetPointer} {$case->targetKeyword}");

        return [$uri, $path, $query, $headers];
    }
}
