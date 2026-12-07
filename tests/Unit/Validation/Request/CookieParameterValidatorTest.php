<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Request;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Request\CookieParameterValidator;
use Studio\Gesso\Validation\Support\NamedError;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

use function array_map;

class CookieParameterValidatorTest extends TestCase
{
    /**
     * Each case lists the cookie parameters, the cookies sent, and the
     * `[name, keyword]` pairs of the expected errors.
     *
     * @return iterable<string, array{list<array<string, mixed>>, array<string, mixed>, list<array{string, null|string}>}>
     */
    public static function provideValidates_cookie_parametersCases(): iterable
    {
        $int = ['name' => 'page', 'in' => 'cookie', 'schema' => ['type' => 'integer']];
        $tags = ['name' => 'tags', 'in' => 'cookie', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['enum' => ['a', 'b']]]];
        $color = ['type' => 'object', 'properties' => ['R' => ['type' => 'integer'], 'G' => ['type' => 'integer']], 'additionalProperties' => false];

        yield 'missing required cookie' => [[['required' => true] + $int], [], [['page', 'required']]];
        yield 'missing optional cookie' => [[$int], [], []];
        yield 'primitive coerced from the cookie string' => [[$int], ['page' => '42'], []];
        yield 'primitive violating its schema' => [[$int], ['page' => 'abc'], [['page', 'type']]];
        yield 'required parameter without a schema' => [[['name' => 'page', 'in' => 'cookie', 'required' => true]], ['page' => '1'], [['page', null]]];
        yield 'other locations are not read' => [[['in' => 'header'] + $int], ['page' => 'abc'], []];

        yield 'form explode false array' => [[$tags], ['tags' => 'a,b'], []];
        yield 'form explode false array violating items' => [[$tags], ['tags' => 'a,c'], [['tags', 'enum']]];
        // OAS 3.2 Style Examples: `cookie` + explode false object `color=R,100,G,200`.
        yield 'cookie style explode false object' => [[['name' => 'color', 'in' => 'cookie', 'style' => 'cookie', 'explode' => false, 'schema' => $color]], ['color' => 'R,100,G,200'], []];
        yield 'cookie style explode false object violating a property' => [[['name' => 'color', 'in' => 'cookie', 'style' => 'cookie', 'explode' => false, 'schema' => $color]], ['color' => 'R,x,G,200'], [['color', 'type']]];
        // `cookie` + explode true (the default) object: `R=100; G=200`. The
        // declared `page` cookie belongs to its own parameter.
        yield 'cookie style exploded object' => [[['name' => 'color', 'in' => 'cookie', 'style' => 'cookie', 'required' => true, 'schema' => $color], $int], ['R' => '100', 'G' => '200', 'page' => '1'], []];
        yield 'exploded object violating a property' => [[['name' => 'color', 'in' => 'cookie', 'required' => true, 'schema' => $color]], ['R' => 'x'], [['color', 'type']]];
        yield 'exploded object with no property sent' => [[['name' => 'color', 'in' => 'cookie', 'required' => true, 'schema' => $color]], ['unrelated' => '1'], [['color', 'required']]];
    }

    /**
     * OAS 3.2.1 §4.12.2.2: for `style: cookie`, "any apparent
     * percent-encoding MUST NOT be decoded". The raw value comes from the
     * `Cookie` header when it decodes to the value in the cookie map; 3.0 and
     * 3.1 documents, `style: form`, and a map value the header does not
     * account for (a decrypted Laravel cookie) are read as before.
     *
     * @return iterable<string, array{OpenApiVersion, null|string, array<string, mixed>, list<array{string, null|string}>}>
     */
    public static function provideReads_style_cookie_values_undecodedCases(): iterable
    {
        $decoded = ['greeting' => 'Hello, world!'];

        yield '3.2 cookie keeps the encoding' => [OpenApiVersion::V3_2, 'cookie', $decoded, []];
        yield '3.2 cookie exploded object keeps the encoding' => [OpenApiVersion::V3_2, 'object', $decoded + ['code' => '42'], []];
        yield '3.1 cookie is decoded as before' => [OpenApiVersion::V3_1, 'cookie', $decoded, [['greeting', 'const']]];
        yield '3.2 form is decoded' => [OpenApiVersion::V3_2, 'form', $decoded, [['greeting', 'const']]];
        yield '3.2 cookie with a map value the header does not decode to' => [OpenApiVersion::V3_2, 'cookie', ['greeting' => 'decrypted'], [['greeting', 'const']]];
    }

    /**
     * @param list<array<string, mixed>> $parameters
     * @param array<string, mixed> $cookies
     * @param list<array{string, null|string}> $expected
     */
    #[Test]
    #[DataProvider('provideValidates_cookie_parametersCases')]
    public function validates_cookie_parameters(array $parameters, array $cookies, array $expected): void
    {
        $errors = (new CookieParameterValidator(new SchemaValidatorRunner(20)))->validate('GET', '/pets', $parameters, $cookies, [], OpenApiVersion::V3_1);

        $this->assertSame($expected, array_map(static fn(NamedError $error): array => [(string) $error->name, $error->keyword], $errors));
    }

    /**
     * @param array<string, mixed> $cookies
     * @param list<array{string, null|string}> $expected
     */
    #[Test]
    #[DataProvider('provideReads_style_cookie_values_undecodedCases')]
    public function reads_style_cookie_values_undecoded(OpenApiVersion $version, ?string $style, array $cookies, array $expected): void
    {
        $encoded = ['type' => 'string', 'const' => 'Hello%2C%20world!'];
        $parameter = $style === 'object'
            ? ['name' => 'cookie', 'in' => 'cookie', 'style' => 'cookie', 'schema' => ['type' => 'object', 'properties' => ['greeting' => $encoded, 'code' => ['type' => 'integer']]]]
            : ['name' => 'greeting', 'in' => 'cookie', 'style' => $style, 'schema' => $encoded];
        $headers = ['Cookie' => ['greeting=Hello%2C%20world!; code=42']];

        $errors = (new CookieParameterValidator(new SchemaValidatorRunner(20)))->validate('GET', '/pets', [$parameter], $cookies, $headers, $version);

        $this->assertSame($expected, array_map(static fn(NamedError $error): array => [(string) $error->name, $error->keyword], $errors));
    }

    /** A repeated name is read from the occurrence the adapter put in the map: the last. */
    #[Test]
    public function reads_a_repeated_cookie_name_from_the_occurrence_the_map_holds(): void
    {
        $parameter = ['name' => 'id', 'in' => 'cookie', 'style' => 'cookie', 'schema' => ['const' => 'A']];

        $errors = (new CookieParameterValidator(new SchemaValidatorRunner(20)))->validate('GET', '/pets', [$parameter], ['id' => 'A'], ['Cookie' => 'id=%41; id=A'], OpenApiVersion::V3_2);

        $this->assertSame([], $errors);
    }
}
