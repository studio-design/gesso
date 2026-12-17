<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const PHP_URL_PATH;
use const PHP_URL_QUERY;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\ContractCheckSkip;
use Studio\Gesso\Contract\OpenApiContractChecks;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Fuzz\ExplorationSkip;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;
use Studio\Gesso\Fuzz\ParameterWireCheck;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\Fuzz\SchemaMutation;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Psr7\OpenApiPsr7Validator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Integration\ParameterStylesTest;
use Studio\Gesso\ValidationIssue;

use function array_column;
use function array_map;
use function base64_decode;
use function basename;
use function count;
use function ini_get;
use function parse_url;
use function str_contains;

/**
 * Explored cases are written in each parameter's declared `style` /
 * `explode` (OAS 3.2 §4.12.6 Style Examples) and checked the way their
 * receiver reads them, #809. The C* names follow the design's test plan.
 */
final class ParameterSerializationTest extends TestCase
{
    private const SPEC = 'fuzz-parameter-styles';
    private const VALUES = [
        'string' => 'blue',
        'array' => ['blue', 'black', 'brown'],
        'object' => ['R' => 100, 'G' => 200, 'B' => 150],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, string}> location, operation, Style Examples spelling
     */
    public static function provideStyleRowCases(): iterable
    {
        foreach ([
            'path' => ParameterStylesTest::providePath_parameter_stylesCases(),
            'header' => ParameterStylesTest::provideHeader_parameter_stylesCases(),
            'query' => ParameterStylesTest::provideQuery_parameter_stylesCases(),
        ] as $in => $cases) {
            foreach ($cases as [$operation, $wire, $valid]) {
                if ($valid) {
                    yield "{$in} {$operation}" => [$in, $operation, $wire];
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string, QuerySyntax}>
     */
    public static function provideC4_every_invalid_case_is_rejected_for_its_target_keywordCases(): iterable
    {
        foreach (['/labels/{tags}', '/matrix/{point}', '/closed', '/open', '/required-text', '/comma', '/header-eq'] as $path) {
            foreach (QuerySyntax::cases() as $syntax) {
                yield "{$path} {$syntax->value}" => [$path, $syntax];
            }
        }
    }

    /**
     * @return iterable<string, array{string, QuerySyntax, string}> path, syntax, reason
     */
    public static function provideC5_c17_c24_values_that_do_not_arrive_as_generated_are_not_generatableCases(): iterable
    {
        $notAsGenerated = 'does not arrive as generated';
        // `max_input_vars` (PHP_INI_PERDIR) decides where parse_str() stops.
        if (ini_get('max_input_vars') === '1000') {
            yield '1,001 elements cut at 1,000 (Php)' => ['/many', QuerySyntax::Php, "query parameter 't' {$notAsGenerated}"];
        }
        yield 'deepObject key a]tail (Php)' => ['/odd-key', QuerySyntax::Php, "query parameter 'f' {$notAsGenerated}"];
        foreach (QuerySyntax::cases() as $syntax) {
            yield "pipeDelimited element a|b ({$syntax->value})" => ['/pipe-enum', $syntax, "query parameter 't' {$notAsGenerated}"];
            yield "capture shifted by a.tar ({$syntax->value})" => ['/files/{name}.{ext}', $syntax, "path parameter 'name' {$notAsGenerated}"];
            yield "header trimmed ({$syntax->value})" => ['/padded', $syntax, "header parameter 'X-Pad' {$notAsGenerated}"];
            yield "exploded object property named like itself ({$syntax->value})" => ['/same-name', $syntax, "query parameter 'filter' {$notAsGenerated}"];
            yield "two open exploded objects ({$syntax->value})" => ['/two-open', $syntax, "query parameter 'a' {$notAsGenerated}"];
            yield "C17 null property ({$syntax->value})" => ['/lost', $syntax, 'is read back as null'];
            yield "C24 pipeDelimited scalar ({$syntax->value})" => ['/pipe-scalar', $syntax, 'has style pipeDelimited, which carries only an array or object'];
            yield "C24 deepObject scalar ({$syntax->value})" => ['/deep-scalar', $syntax, 'has style deepObject, which carries only an object'];
        }
        yield 'declared name tags[] (Php)' => ['/literal-brackets', QuerySyntax::Php, "query parameter 'tags[]' {$notAsGenerated}"];
        yield 'array and object property share a key (Php)' => ['/collide', QuerySyntax::Php, "query parameter 'tags' {$notAsGenerated}"];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideC7_a_style_the_location_cannot_use_fails_loudlyCases(): iterable
    {
        // An invalid declaration (#958): the same message request validation
        // and `gesso doctor` report.
        $invalid = 'The declaration is invalid';
        yield 'header matrix' => ['/bad/header-matrix', "declares 'style: matrix', which OpenAPI 3.1 does not allow for an 'in: header' parameter (allowed: simple). {$invalid}"];
        yield 'deepObject explode null' => ['/bad/deep-null', "'explode' must be a boolean. {$invalid}"];
        yield 'header explode null' => ['/bad/header-explode-null', "'explode' must be a boolean. {$invalid}"];
        // A valid declaration the explorer cannot serialize.
        yield 'spaceDelimited explode true' => ['/bad/space-explode', '`style: spaceDelimited` with `explode: true`, which has no defined serialization; the explorer cannot write it'];
        // OAS 3.1.1 §4.8.12.2.2: "the combination of `false` with `deepObject` is undefined".
        yield 'deepObject explode false (3.1)' => ['/bad/deep-flat', '`style: deepObject` with `explode: false`, which has no defined serialization; the explorer cannot write it'];
    }

    /**
     * OAS 3.2 §4.12.2.2: `explode` "has no effect" when `style` is
     * `deepObject`, so `explode: false` is written as `color[R]=100` too.
     */
    #[Test]
    public function c7_a_3_2_deep_object_ignores_explode_false(): void
    {
        $spec = 'fuzz-deep-object-3.2';
        $validator = new OpenApiPsr7Validator($spec);

        $valid = OpenApiEndpointExplorer::explore($spec, 'GET', '/deep-flat', 5, seed: 7);
        $this->assertNotEmpty($valid->cases);
        foreach ($valid as $case) {
            $this->assertStringContainsString('color%5BR%5D=', $case->uri());
            $result = $validator->validateRequest(new Request('GET', $case->uri()));
            $this->assertTrue($result->isValid(), $case->uri() . "\n" . $result->errorMessage());
        }

        $invalid = OpenApiEndpointExplorer::exploreInvalid($spec, 'GET', '/deep-flat', [4], 12, seed: 7);
        $this->assertNotEmpty($invalid->cases);
        foreach ($invalid as $case) {
            $result = $validator->validateRequest(new Request('GET', $case->uri()));
            $this->assertFalse($result->isValid(), "{$case->uri()} {$case->targetPointer} {$case->targetKeyword}");
            $this->assertContains(
                $case->targetKeyword,
                array_map(static fn(ValidationIssue $issue): ?string => $issue->keyword, $result->issues()),
                "{$case->uri()} {$case->targetPointer}: " . $result->errorMessage(),
            );
        }
    }

    #[DataProvider('provideStyleRowCases')]
    #[Test]
    public function c1_explored_cases_are_sent_in_the_declared_style(string $in, string $operation, string $wire): void
    {
        $path = "/{$in}/{$operation}" . ($in === 'path' ? '/{color}' : '');
        $validator = new OpenApiPsr7Validator('parameter-styles');

        $cases = OpenApiEndpointExplorer::explore('parameter-styles', 'GET', $path, 5, seed: 7);
        foreach ($cases as $case) {
            $result = $validator->validateRequest(new Request('GET', $case->uri(), $in === 'header' ? $case->wireHeaders() : []));
            $this->assertTrue($result->isValid(), $case->uri() . "\n" . $result->errorMessage());
        }
        $case = $cases->cases[0];

        $value = self::VALUES[basename($operation)];
        $case = match ($in) {
            'path' => $case->withPathParams(['color' => $value]),
            'header' => $case->withHeaders(['color' => $value]),
            default => $case->withQuery(['color' => $value]),
        };
        match ($in) {
            'path' => $this->assertSame("/path/{$operation}/{$wire}", $case->uri()),
            'header' => $this->assertSame(['color' => $wire], $case->wireHeaders()),
            default => $this->assertSame("/query/{$operation}?{$wire}", $case->uri()),
        };
    }

    #[DataProvider('provideStyleRowCases')]
    #[Test]
    public function c2_php_syntax_cases_are_valid_as_php_reads_them(string $in, string $operation, string $wire): void
    {
        $path = "/{$in}/{$operation}" . ($in === 'path' ? '/{color}' : '');

        $cases = OpenApiEndpointExplorer::explore('parameter-styles', 'GET', $path, 5, seed: 7, querySyntax: QuerySyntax::Php);
        foreach ($cases as $case) {
            $result = self::sendAsPhp('parameter-styles', $case);
            $this->assertTrue($result->isValid(), $case->uri() . "\n" . $result->errorMessage());
        }
        $case = $cases->cases[0];

        $case = $case->withQuery($in === 'query' ? ['color' => self::VALUES[basename($operation)]] : $case->query);
        if ($operation === 'form/explode/array') {
            $this->assertSame('/query/form/explode/array?color%5B0%5D=blue&color%5B1%5D=black&color%5B2%5D=brown', $case->uri());
        } elseif ($in === 'query') {
            $this->assertSame("/query/{$operation}?{$wire}", $case->uri());
        }
    }

    #[DataProvider('provideC4_every_invalid_case_is_rejected_for_its_target_keywordCases')]
    #[Test]
    public function c4_every_invalid_case_is_rejected_for_its_target_keyword(string $path, QuerySyntax $syntax): void
    {
        $cases = OpenApiEndpointExplorer::exploreInvalid(self::SPEC, 'GET', $path, [4], 12, seed: 7, querySyntax: $syntax);
        foreach ($cases as $case) {
            $result = $syntax === QuerySyntax::OpenApi
                ? (new OpenApiPsr7Validator(self::SPEC))->validateRequest(new Request('GET', $case->uri(), $case->wireHeaders()))
                : self::sendAsPhp(self::SPEC, $case);

            $this->assertFalse($result->isValid(), "{$case->uri()} {$case->targetPointer} {$case->targetKeyword}");
            $this->assertContains(
                $case->targetKeyword,
                array_map(static fn(ValidationIssue $issue): ?string => $issue->keyword, $result->issues()),
                "{$case->uri()} {$case->targetPointer}: " . $result->errorMessage(),
            );
        }
    }

    #[Test]
    public function c4_c8_a_mutation_the_receiver_reads_differently_is_not_offered(): void
    {
        foreach (QuerySyntax::cases() as $syntax) {
            $targets = self::targets('/labels/{tags}', $syntax);
            // `.not-an-array` reads back as the one-element list ["not-an-array"].
            $this->assertNotContains('path type', $targets);
            $this->assertContains('path maxItems', $targets);

            // `;point=not-an-object` is reported as `required`, not `type`.
            $targets = self::targets('/matrix/{point}', $syntax);
            $this->assertNotContains('path type', $targets);
            $this->assertContains('path/x required', $targets);
        }
    }

    #[DataProvider('provideC5_c17_c24_values_that_do_not_arrive_as_generated_are_not_generatableCases')]
    #[Test]
    public function c5_c17_c24_values_that_do_not_arrive_as_generated_are_not_generatable(string $path, QuerySyntax $syntax, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        OpenApiEndpointExplorer::explore(self::SPEC, 'GET', $path, 3, seed: 7, querySyntax: $syntax);
    }

    #[Test]
    public function a_mismatch_diagnostic_redacts_sensitive_values(): void
    {
        try {
            OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/padded-key', 1, seed: 7);
            $this->fail('A trimmed header value must not be generatable.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('"<redacted>" is read back as "<redacted>"', $e->getMessage());
            $this->assertStringNotContainsString('secret-value', $e->getMessage());
        }
    }

    #[Test]
    public function a_value_read_back_in_another_shape_is_not_shown_when_it_held_a_secret(): void
    {
        $wire = OpenApiEndpointExplorer::wireCheck(self::SPEC, 'GET', '/header-eq', QuerySyntax::OpenApi);
        /** @var list<array<string, mixed>> $parameters */
        $parameters = OpenApiSpecLoader::load(self::SPEC)['paths']['/header-eq']['get']['parameters'];
        $case = new ExploredCase(null, [], ['X-Obj' => ['password' => 'sentinel,more']], [], HttpMethod::GET, '/header-eq', parameters: $parameters);

        $problems = $wire->arrival($case);

        $this->assertSame(["header parameter 'X-Obj' does not arrive as generated: {\"password\":\"<redacted>\"} is read back as \"<redacted>\""], $problems);
    }

    #[Test]
    public function a_lone_value_counts_as_a_list_only_where_the_validator_makes_it_one(): void
    {
        $case = OpenApiEndpointExplorer::exploreUriOnly(self::SPEC, 'GET', '/any-of', 1, seed: 7)->cases[0];
        $wire = OpenApiEndpointExplorer::wireCheck(self::SPEC, 'GET', '/any-of', QuerySyntax::OpenApi);

        // `t=a` stays the string "a" under `anyOf: [string, array]`.
        $this->assertSame(["query parameter 't' does not arrive as generated: [\"a\"] is read back as \"a\""], $wire->arrival($case->withQuery(['t' => ['a']])));
        $this->assertSame([], $wire->arrival($case->withQuery(['t' => ['a', 'b']])));
    }

    #[Test]
    public function an_omitted_parameter_must_not_arrive_through_another_ones_keys(): void
    {
        $case = OpenApiEndpointExplorer::exploreUriOnly(self::SPEC, 'GET', '/optional-open', 1, seed: 7)->cases[0]->withQuery(['b' => ['y' => '2']]);
        $wire = OpenApiEndpointExplorer::wireCheck(self::SPEC, 'GET', '/optional-open', QuerySyntax::OpenApi);

        $this->assertSame(["query parameter 'a' is not sent but is read back as {\"y\":\"2\"}"], $wire->arrival($case));
    }

    #[Test]
    public function the_check_reads_the_uri_the_case_itself_sends(): void
    {
        // A case built without declarations writes brackets, whatever the check's syntax.
        $case = new ExploredCase(null, ['copied' => 'x', 'tags' => ['a', 'a']], [], [], HttpMethod::GET, '/links/target');
        $wire = OpenApiEndpointExplorer::wireCheck(self::SPEC, 'GET', '/links/target', QuerySyntax::OpenApi);

        $this->assertSame(["query parameter 'tags' does not arrive as generated: [\"a\",\"a\"] is read back as null"], $wire->arrival($case));
    }

    #[Test]
    public function a_spec_path_that_starts_like_a_strip_prefix_is_not_stripped_again(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs', ['/api']);

        $this->assertSame('/api-keys/k1', OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/api/api-keys/k1', 1, seed: 7)->cases[0]->uri());
    }

    #[Test]
    public function c5_the_same_values_arrive_in_the_other_syntax(): void
    {
        $this->assertCount(1, OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/many', 1, seed: 7));
        $this->assertSame('/odd-key?f%5Ba%5Dtail%5D=v', OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/odd-key', 1, seed: 7)->cases[0]->uri());
        $this->assertSame('/literal-brackets?tags%5B%5D=a', OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/literal-brackets', 1, seed: 7)->cases[0]->uri());
    }

    #[Test]
    public function c5_an_untyped_deep_object_parent_is_not_generatable_in_openapi_syntax(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("query parameter 'filter' does not arrive as generated");

        OpenApiEndpointExplorer::explore('fuzz-string-parameters', 'GET', '/ids-untyped-parent', 1, seed: 7);
    }

    #[Test]
    public function c6_a_delimiter_inside_a_value_arrives_percent_encoded(): void
    {
        foreach (QuerySyntax::cases() as $syntax) {
            $this->assertSame('/comma?t=a%2Cb,c', OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/comma', 1, seed: 7, querySyntax: $syntax)->cases[0]->uri());
            $this->assertSame(['X-Obj' => 'k,a=b'], OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/header-eq', 1, seed: 7, querySyntax: $syntax)->cases[0]->wireHeaders());
            $this->assertSame(['X-Name' => 'café'], OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/cafe', 1, seed: 7, querySyntax: $syntax)->cases[0]->wireHeaders());
        }
    }

    #[DataProvider('provideC7_a_style_the_location_cannot_use_fails_loudlyCases')]
    #[Test]
    public function c7_a_style_the_location_cannot_use_fails_loudly(string $path, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        OpenApiEndpointExplorer::explore(self::SPEC, 'GET', $path, 1, seed: 7);
    }

    #[Test]
    public function c8_a_header_value_with_a_line_break_is_not_a_candidate(): void
    {
        $wire = OpenApiEndpointExplorer::wireCheck(self::SPEC, 'GET', '/required-text', QuerySyntax::OpenApi);
        $valid = OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/required-text', 1, seed: 7)->cases[0];

        $this->assertFalse($wire->rejects($valid, 'header', 'X-Text', new SchemaMutation("a\r\nb", 'maxLength', '')));
        $this->assertTrue($wire->rejects($valid, 'header', 'X-Text', new SchemaMutation(null, 'required', ''), remove: true));
    }

    #[Test]
    public function c9_curl_redacts_sensitive_names_inside_styled_values(): void
    {
        $nested = new stdClass();
        $nested->token = 'v-tok';
        $filter = new stdClass();
        $filter->password = 'v-pw';
        $filter->kind = 'x';
        $case = new ExploredCase(
            null,
            ['filter' => $filter, 'items' => [$nested], 'q' => 'visible'],
            ['X-Meta' => ['secret' => 'v-s1', 'k' => 'v']],
            ['token' => 'v-p1'],
            HttpMethod::GET,
            '/r/{token}',
            parameters: [
                ['name' => 'filter', 'in' => 'query', 'explode' => false, 'schema' => ['type' => 'object']],
                ['name' => 'items', 'in' => 'query', 'explode' => false, 'schema' => ['type' => 'array']],
                ['name' => 'X-Meta', 'in' => 'header', 'schema' => ['type' => 'object']],
                ['name' => 'token', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ],
        );

        $curl = $case->curlSnippet();
        foreach (['v-pw', 'v-tok', 'v-s1', 'v-p1'] as $secret) {
            $this->assertStringNotContainsString($secret, $curl);
        }
        $this->assertStringContainsString('/r/<redacted>?filter=password,<redacted>,kind,x', $curl);
        $this->assertStringContainsString('X-Meta: secret,<redacted>,k,v', $curl);
        $this->assertStringContainsString('q=visible', $curl);
        $this->assertStringContainsString('filter=password,v-pw', $case->curlSnippet(redactSensitiveHeaders: false));
        $this->assertSame('v-pw', $filter->password);
        $this->assertSame('v-tok', $nested->token);
    }

    #[Test]
    public function c10_ignored_auth_skips_a_probe_another_parameter_sends_the_credential_for(): void
    {
        $summary = OpenApiContractChecks::run(self::SPEC)
            ->checks([ContractCheck::IgnoredAuth])
            ->includePaths(['/secured'])
            ->dispatchUsing(static fn(): int => 401)
            ->report();

        $reasons = array_column(array_map(static fn(ContractCheckSkip $skip): array => ['reason' => $skip->reason], $summary->skips), 'reason');
        $this->assertContains(
            "Another parameter sends the query key 'api_key' of the credential, so the no-credential probe cannot control whether the credential is present; the probe was not dispatched.",
            $reasons,
        );
        $this->assertSame(0, $summary->dispatchedProbes);
    }

    #[Test]
    public function c11_uri_only_cases_check_the_path_alone_and_keep_the_syntax(): void
    {
        $case = OpenApiEndpointExplorer::exploreUriOnly(self::SPEC, 'GET', '/labels/{tags}', 1, seed: 7, querySyntax: QuerySyntax::Php)->cases[0];
        $this->assertStringStartsWith('/labels/.', $case->uri());
        $this->assertSame([], OpenApiEndpointExplorer::exploreUriOnly(self::SPEC, 'GET', '/required-text', 1, seed: 7)->cases[0]->query);

        $moved = $case->withMethod(HttpMethod::DELETE);
        $this->assertSame(HttpMethod::DELETE, $moved->method);
        $this->assertSame($case->uri(), $moved->uri());
        $this->assertStringContainsString('"syntax":"php"', (string) base64_decode($moved->replayToken(), true));
    }

    #[Test]
    public function c12_a_hand_built_case_keeps_the_previous_uri(): void
    {
        $case = new ExploredCase(null, ['filter' => ['x' => 1], 'active' => true, 'q' => 'a b', 'tags' => ['a', 'b']], [], ['id' => 'a b/c'], HttpMethod::GET, '/x/{id}');

        $this->assertSame('/x/a%20b%2Fc?filter%5Bx%5D=1&active=true&q=a+b&tags%5B0%5D=a&tags%5B1%5D=b', $case->uri());
        $this->assertSame(['X-Flag' => 'true'], $case->withHeaders(['X-Flag' => true])->wireHeaders());
    }

    #[Test]
    public function c13_c23_links_read_headers_as_sent_and_recheck_follow_ups(): void
    {
        $dispatched = [];
        $summary = OpenApiSpecExplorer::explore(self::SPEC, 1, 7)
            ->querySyntax(QuerySyntax::Php)
            ->includeOperations(['linkSource'])
            ->dispatchUsing(static function (ExploredCase $case) use (&$dispatched): ResponseInterface {
                $dispatched[] = $case;

                return new Response(200);
            })
            ->followLinksUsing(static fn(ResponseInterface $response): ResponseInterface => $response)
            ->assertResponses();

        $this->assertSame(1, $summary->followedLinks);
        $this->assertCount(2, $dispatched);
        [$parent, $child] = $dispatched;
        $this->assertSame($parent->wireHeaders()['X-Ids'], $child->query['copied']);
        // The follow-up is written in the plan's syntax.
        $this->assertStringContainsString('tags%5B0%5D=a', $child->uri());

        $pipes = array_map(static fn(ExplorationSkip $skip): string => $skip->reason, $summary->skips);
        $this->assertCount(1, $pipes);
        $this->assertStringContainsString("Link 'pipes' after GET /links/source: query parameter 't' does not arrive as generated", $pipes[0]);
        $this->assertStringContainsString('the follow-up request was not dispatched', $pipes[0]);
    }

    #[Test]
    public function c14_the_syntax_is_part_of_the_replay(): void
    {
        $openApi = OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/closed', 1, seed: 7)->cases[0];
        $php = OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/closed', 1, seed: 7, querySyntax: QuerySyntax::Php)->cases[0];

        $this->assertNotSame($openApi->replayToken(), $php->replayToken());
        $this->assertStringNotContainsString('querySyntax', $openApi->replaySnippet(self::SPEC));
        $this->assertStringEndsWith('seed: 7, querySyntax: QuerySyntax::Php)', $php->replaySnippet(self::SPEC));
    }

    #[Test]
    public function c18_an_optional_empty_value_is_left_out_of_the_case(): void
    {
        foreach (OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/optional-empty', 5, seed: 7) as $case) {
            $this->assertArrayNotHasKey('ids', $case->query);
            $this->assertFalse(str_contains($case->uri(), 'ids'), $case->uri());
        }
    }

    #[Test]
    public function c19_c21_required_parameters_are_removal_candidates_unless_the_transport_supplies_them(): void
    {
        $targets = self::targets('/required-text', QuerySyntax::OpenApi);
        $this->assertContains('query required', $targets);
        $this->assertContains('header required', $targets);

        $hostCases = OpenApiEndpointExplorer::exploreInvalid(self::SPEC, 'GET', '/host', [4], 12, seed: 7);
        foreach ($hostCases as $case) {
            $this->assertArrayHasKey('Host', $case->headers, 'Host is never removed');
            $this->assertSame(
                OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/host', 12, seed: 7)->cases[$case->caseIndex ?? 0]->headers['Host'],
                $case->headers['Host'],
                'Host is never mutated',
            );
        }
        $this->assertContains('header required', array_map(static fn(ExploredCase $case): string => $case->targetPointer . ' ' . $case->targetKeyword, $hostCases->cases));

        // Request::create() fills in a missing User-Agent, so in Php it cannot be removed.
        foreach (OpenApiEndpointExplorer::exploreInvalid(self::SPEC, 'GET', '/host', [4], 12, seed: 7, querySyntax: QuerySyntax::Php) as $case) {
            $this->assertArrayHasKey('User-Agent', $case->headers);
        }
    }

    #[Test]
    public function c20_a_composition_mutation_reported_under_another_keyword_is_not_offered(): void
    {
        foreach (self::targets('/matrix-allof/{p}', QuerySyntax::OpenApi) as $target) {
            $this->assertStringNotContainsString('allOf', $target);
        }
    }

    #[Test]
    public function c22_missing_required_header_skips_a_header_the_transport_supplies(): void
    {
        $summary = OpenApiContractChecks::run(self::SPEC)
            ->checks([ContractCheck::MissingRequiredHeader])
            ->includePaths(['/host'])
            ->dispatchUsing(static fn(): int => 200)
            ->report();

        $reasons = array_map(static fn(ContractCheckSkip $skip): string => $skip->reason, $summary->skips);
        $this->assertContains("Required header 'Host' is supplied by the HTTP transport, so it cannot be omitted.", $reasons);
        // The control and the User-Agent omission were dispatched.
        $this->assertSame(2, $summary->dispatchedProbes);

        $php = OpenApiContractChecks::run(self::SPEC)
            ->checks([ContractCheck::MissingRequiredHeader])
            ->includePaths(['/host', '/host-only'])
            ->querySyntax(QuerySyntax::Php)
            ->dispatchUsing(static fn(): int => 200)
            ->report();
        $reasons = array_map(static fn(ContractCheckSkip $skip): string => $skip->reason, $php->skips);
        $this->assertContains("Required header 'User-Agent' is supplied by the HTTP test client (Request::create()), so it cannot be omitted.", $reasons);
        // Nothing is left to omit, so not even the control request is sent.
        $this->assertSame(0, $php->dispatchedProbes);
    }

    /**
     * The request as PHP's `Request::create()` reads it: `parse_str` with
     * the raw query string beside it, as the framework adapters pass.
     */
    private static function sendAsPhp(string $spec, ExploredCase $case): OpenApiValidationResult
    {
        $uri = $case->uri();
        $queryString = (string) parse_url($uri, PHP_URL_QUERY);

        return (new OpenApiRequestValidator())->validate(
            $spec,
            'GET',
            (string) parse_url($uri, PHP_URL_PATH),
            ParameterWireCheck::readQuery($queryString, QuerySyntax::Php),
            $case->wireHeaders(),
            DecodedBody::absent(),
            rawQueryString: $queryString === '' ? null : $queryString,
        );
    }

    /** @return list<string> */
    private static function targets(string $path, QuerySyntax $syntax): array
    {
        $targets = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid(self::SPEC, 'GET', $path, [4], 12, seed: 7, querySyntax: $syntax) as $case) {
            $targets[] = $case->targetPointer . ' ' . $case->targetKeyword;
        }

        self::assertGreaterThan(0, count($targets));

        return $targets;
    }
}
