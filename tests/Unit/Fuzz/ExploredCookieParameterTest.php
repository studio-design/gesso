<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;
use const PHP_URL_QUERY;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\ParameterWireCheck;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\ParameterStyleDeserializer;

use function array_keys;
use function array_map;
use function file_get_contents;
use function in_array;
use function json_decode;
use function parse_url;
use function rawurlencode;
use function sort;
use function sprintf;
use function str_starts_with;
use function strtoupper;

/**
 * #929: explored cases put cookie parameters on the wire, and every cookie
 * mutation is one the validator rejects.
 */
class ExploredCookieParameterTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/specs';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(self::FIXTURES);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /**
     * Every operation of the cookie fixtures, in each query syntax.
     *
     * @return iterable<string, array{string, string, string, QuerySyntax}>
     */
    public static function provideValid_cases_are_accepted_and_invalid_cases_rejected_through_the_cookie_map_and_the_headerCases(): iterable
    {
        foreach (['fuzz-cookie-parameters', 'cookie-parameter-styles', 'cookie-explode-matrix'] as $spec) {
            /** @var array{paths: array<string, array<string, mixed>>} $document */
            $document = json_decode((string) file_get_contents(self::FIXTURES . "/{$spec}.json"), true, flags: JSON_THROW_ON_ERROR);
            foreach ($document['paths'] as $path => $item) {
                foreach ($item as $method => $operation) {
                    // #889: OpenAPI 3.2 forbids `explode: false` on an array
                    // or object cookie, so every request to it fails.
                    if (self::forbiddenIn32($document, $operation)) {
                        continue;
                    }
                    foreach (QuerySyntax::cases() as $syntax) {
                        yield "{$spec} {$method} {$path} {$syntax->name}" => [$spec, strtoupper($method), $path, $syntax];
                    }
                }
            }
        }
    }

    #[Test]
    public function every_cookie_mutation_is_sent_and_rejected(): void
    {
        $validator = new OpenApiRequestValidator();
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-cookie-parameters', 'GET', '/c', [4], 3, seed: 7) as $case) {
            $this->assertStringStartsWith('cookie', (string) $case->targetPointer, (string) $case->targetPointer);
            $this->assertArrayHasKey('n', $case->cookies);
            $result = $validator->validate('fuzz-cookie-parameters', 'GET', $case->uri(), [], [], DecodedBody::absent(), cookies: $case->cookies);
            $this->assertFalse($result->isValid(), "{$case->targetPointer} {$case->targetKeyword}");
        }
    }

    #[Test]
    #[DataProvider('provideValid_cases_are_accepted_and_invalid_cases_rejected_through_the_cookie_map_and_the_headerCases')]
    public function valid_cases_are_accepted_and_invalid_cases_rejected_through_the_cookie_map_and_the_header(string $spec, string $method, string $path, QuerySyntax $syntax): void
    {
        foreach ([1, 7, 42] as $seed) {
            try {
                $cases = OpenApiEndpointExplorer::explore($spec, $method, $path, 5, $seed, $syntax);
            } catch (InvalidArgumentException) {
                continue;
            }
            foreach ($cases as $case) {
                foreach ([false, true] as $viaHeader) {
                    $result = self::validate($spec, $case, $syntax, $viaHeader);
                    $this->assertTrue($result->isValid(), sprintf('seed %d %s: %s', $seed, $viaHeader ? 'header' : 'map', $result->errorMessage()));
                }
            }
            foreach (self::invalid($spec, $method, $path, $seed, $syntax) as $case) {
                foreach ([false, true] as $viaHeader) {
                    $this->assertFalse(self::validate($spec, $case, $syntax, $viaHeader)->isValid(), sprintf('seed %d %s %s %s', $seed, $viaHeader ? 'header' : 'map', $case->targetPointer, $case->targetKeyword));
                }
            }
        }
        // An operation the explorer refuses has nothing to check.
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function the_cookie_fixtures_produce_cookie_mutations(): void
    {
        $targets = [];
        foreach (['/c', '/required', '/object', '/flat-array', '/exploded-array', '/sensitive'] as $path) {
            foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-cookie-parameters', 'GET', $path, [4], 12, seed: 7) as $case) {
                $targets[$path . ' ' . $case->targetPointer . ' ' . $case->targetKeyword] = true;
            }
        }

        foreach (['/c cookie maximum', '/c cookie type', '/required cookie required', '/object cookie/R maximum', '/flat-array cookie maxItems', '/exploded-array cookie required', '/sensitive cookie maxLength'] as $expected) {
            $this->assertArrayHasKey($expected, $targets);
        }
    }

    #[Test]
    public function valid_cases_send_their_required_cookies(): void
    {
        foreach (OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'GET', '/sensitive', 5, seed: 7) as $case) {
            $this->assertSame(['n', 'session_token'], self::sorted(array_keys($case->cookies)));
        }
        foreach (OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'GET', '/object', 5, seed: 7) as $case) {
            // An exploded object is one cookie per property.
            $this->assertSame(['G', 'R'], self::sorted(array_keys($case->cookies)));
        }
        foreach (OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'GET', '/flat-array', 5, seed: 7) as $case) {
            $this->assertMatchesRegularExpression('/^-?\d+(,-?\d+)*$/', (string) $case->cookies['ids']);
        }
    }

    #[Test]
    public function an_exploded_array_of_two_or_more_items_is_left_out(): void
    {
        // A cookie map cannot repeat `tags`; the optional parameter is not sent.
        foreach (OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'GET', '/exploded-array', 5, seed: 7) as $case) {
            $this->assertSame(['n'], array_keys($case->cookies));
        }
    }

    #[Test]
    public function a_style_cookie_value_with_reserved_characters_is_not_sent(): void
    {
        foreach (OpenApiEndpointExplorer::explore('fuzz-cookie-parameters-3.2', 'GET', '/reserved-optional', 3, seed: 7) as $case) {
            $this->assertSame(['n'], array_keys($case->cookies));
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("cookie parameter 'k' cannot be sent as a cookie");
        OpenApiEndpointExplorer::explore('fuzz-cookie-parameters-3.2', 'GET', '/reserved-required', 1, seed: 7);
    }

    #[Test]
    public function a_cookie_style_the_explorer_cannot_write_fails_loudly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("declares 'style: simple', which OpenAPI 3.2 does not allow for an 'in: cookie' parameter");
        OpenApiEndpointExplorer::explore('fuzz-cookie-parameters-3.2', 'GET', '/bad-style', 1, seed: 7);
    }

    #[Test]
    public function a_cookie_parameter_leaves_the_other_values_of_a_seed_as_they_were(): void
    {
        foreach ([1, 7, 42] as $seed) {
            $with = OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'POST', '/mixed/1', 5, $seed);
            $without = OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'POST', '/mixed-without-cookie/1', 5, $seed);
            foreach ($with as $i => $case) {
                $other = $without->cases[$i];
                $this->assertSame([$other->body, $other->query, $other->headers, $other->pathParams], [$case->body, $case->query, $case->headers, $case->pathParams], "seed {$seed} case {$i}");
                $this->assertArrayHasKey('n', $case->cookies);
            }
        }
    }

    #[Test]
    public function cookies_survive_a_mutation_elsewhere(): void
    {
        $locations = [];
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-cookie-parameters', 'POST', '/mixed/1', [4], 20, seed: 7) as $case) {
            $location = (string) $case->targetPointer;
            $locations[$location] = true;
            if (!str_starts_with($location, 'cookie')) {
                $this->assertArrayHasKey('n', $case->cookies, $location);
            }
        }

        $this->assertArrayHasKey('cookie', $locations);
        $this->assertArrayHasKey('body', $locations);
    }

    #[Test]
    public function the_curl_snippet_shows_only_generated_cookies(): void
    {
        $case = OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'GET', '/sensitive', 1, seed: 7)->cases[0];
        $n = (string) $case->cookies['n'];

        // A sensitive name is redacted even with its generated value.
        $this->assertStringEndsWith("-b 'session_token=<redacted>; n={$n}'", $case->curlSnippet());
        // A value a hook sets or adds is redacted, whatever its name.
        $hooked = $case->withCookies(['n' => 'a;b', 'other' => 'x'] + $case->cookies);
        $this->assertStringEndsWith("-b 'n=<redacted>; other=<redacted>; session_token=<redacted>'", $hooked->curlSnippet());
        $header = 'n=a%3Bb; other=x; session_token=' . rawurlencode((string) $case->cookies['session_token']);
        $this->assertSame($header, $hooked->cookieHeader());
        $this->assertStringEndsWith("-b '{$header}'", $hooked->curlSnippet(redactSensitiveHeaders: false));
        $this->assertNull($case->withCookies([])->cookieHeader());
        $this->assertStringNotContainsString(' -b ', $case->withCookies([])->curlSnippet());
    }

    #[Test]
    public function a_session_cookie_a_hook_injects_is_redacted(): void
    {
        // `PHPSESSID` is not a sensitive name, but a value the generator did not produce may be a credential.
        $case = OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'GET', '/php-session', 1, seed: 7)->cases[0];
        $this->assertStringEndsWith("-b 'PHPSESSID={$case->cookies['PHPSESSID']}'", $case->curlSnippet());

        $hooked = $case->withCookies(['PHPSESSID' => 'REAL-SESSION-SECRET'] + $case->cookies);
        $this->assertStringNotContainsString('REAL-SESSION-SECRET', $hooked->curlSnippet('https://x'));
        $this->assertStringEndsWith("-b 'PHPSESSID=<redacted>'", $hooked->curlSnippet('https://x'));
    }

    #[Test]
    public function a_sensitive_property_of_a_non_exploded_object_is_redacted(): void
    {
        $case = OpenApiEndpointExplorer::explore('fuzz-cookie-parameters', 'GET', '/flat-credentials', 1, seed: 7)->cases[0];
        $user = ParameterStyleDeserializer::deserialize((string) $case->cookies['creds'], ['in' => 'cookie', 'name' => 'creds', 'explode' => false], ['type' => 'object'])['user'];

        $this->assertStringEndsWith("-b 'creds=password%2C<redacted>%2Cuser%2C{$user}'", $case->curlSnippet());
        $this->assertStringEndsWith("-b '{$case->cookieHeader()}'", $case->curlSnippet(redactSensitiveHeaders: false));
    }

    #[Test]
    public function an_exploded_object_mutation_is_shown(): void
    {
        $shown = 0;
        foreach (OpenApiEndpointExplorer::exploreInvalid('fuzz-cookie-parameters', 'GET', '/object', [4], 12, seed: 7) as $case) {
            if ($case->targetPointer === 'cookie/R' && $case->targetKeyword === 'maximum') {
                $this->assertStringContainsString("R={$case->cookies['R']}", $case->curlSnippet());
                $shown++;
            }
        }

        $this->assertGreaterThan(0, $shown);
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $operation
     */
    private static function forbiddenIn32(array $document, array $operation): bool
    {
        foreach ($operation['parameters'] ?? [] as $parameter) {
            if (str_starts_with((string) $document['openapi'], '3.2') && ($parameter['explode'] ?? null) === false && in_array($parameter['schema']['type'] ?? null, ['array', 'object'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cases exploreInvalid() returns, `[]` when it finds no target.
     *
     * @return list<ExploredCase>
     */
    private static function invalid(string $spec, string $method, string $path, int $seed, QuerySyntax $syntax): array
    {
        try {
            return OpenApiEndpointExplorer::exploreInvalid($spec, $method, $path, [4], 12, $seed, $syntax)->cases;
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /**
     * The case as its receiver gets it: the cookie map as a test client's
     * cookie bag holds it, or the `Cookie` header parsed as the PSR-7 adapter
     * parses it (and passed along for `style: cookie`).
     */
    private static function validate(string $spec, ExploredCase $case, QuerySyntax $syntax, bool $viaHeader): OpenApiValidationResult
    {
        $uri = $case->uri();
        $queryString = (string) parse_url($uri, PHP_URL_QUERY);
        $headers = $case->wireHeaders();
        $cookies = $case->cookies;
        $header = $case->cookieHeader();
        if ($viaHeader && $header !== null) {
            $cookies = ParameterStyleDeserializer::parseCookieHeader([$header]);
            $headers['Cookie'] = $header;
        }
        $body = $case->body === null ? null : DecodedBody::present(json_decode($case->bodyAsJson(), true, flags: JSON_THROW_ON_ERROR));

        return (new OpenApiRequestValidator())->validate(
            $spec,
            $case->method->value,
            (string) parse_url($uri, PHP_URL_PATH),
            ParameterWireCheck::readQuery($queryString, $syntax),
            $headers,
            DecodedBody::fromLegacy($body),
            $case->body === null ? null : $case->contentType,
            cookies: $cookies,
            rawQueryString: $queryString === '' ? null : $queryString,
        );
    }

    /**
     * @param list<array-key> $keys
     *
     * @return list<string>
     */
    private static function sorted(array $keys): array
    {
        $keys = array_map(strval(...), $keys);
        sort($keys);

        return $keys;
    }
}
