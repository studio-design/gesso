<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function file_put_contents;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * PHP decodes a map whose names are `0`, `1`, … to a list (issue #1213). The
 * keyword decides that it is a map; a list written in the document stays an error.
 */
final class IntegerNamedSchemaMapTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/gesso-integer-names-' . uniqid('', true);
        mkdir($this->directory);
        OpenApiSpecLoader::reset();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        @unlink($this->directory . '/spec.json');
        rmdir($this->directory);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function provideA_map_with_integer_names_validatesCases(): iterable
    {
        $string = '{"type":"string"}';
        foreach (['3.0.3', '3.1.0'] as $version) {
            yield "{$version} properties" => [$version, "{\"properties\":{\"0\":{$string},\"1\":{$string}}}", '{"0":"a"}', '{"0":1}'];
            yield "{$version} one property" => [$version, "{\"properties\":{\"0\":{$string}}}", '{"name":"x"}', '{"0":1}'];
            yield "{$version} names from 1" => [$version, "{\"properties\":{\"1\":{$string},\"2\":{$string}}}", '{"1":"a"}', '{"1":1}'];
            yield "{$version} an empty map" => [$version, '{"type":"object","properties":{}}', '{"0":1}', '[1]'];
            yield "{$version} nested" => [$version, "{\"properties\":{\"a\":{\"items\":{\"properties\":{\"0\":{$string}}}}}}", '{"a":[{"0":"b"}]}', '{"a":[{"0":1}]}'];
            yield "{$version} patternProperties" => [$version, "{\"patternProperties\":{\"0\":{$string}}}", '{"a0":"b"}', '{"a0":1}'];
            yield "{$version} a property named like a keyword" => [$version, "{\"properties\":{\"properties\":{\"properties\":{\"0\":{$string}}}}}", '{"properties":{"0":"b"}}', '{"properties":{"0":1}}'];
            yield "{$version} a component" => [$version, '{"$ref":"#/components/schemas/0"}', '"a"', '1'];
        }
        yield 'dependentRequired' => ['3.1.0', '{"dependentRequired":{"0":["a"]}}', '{"0":1,"a":1}', '{"0":1}'];
        yield 'dependentSchemas' => ['3.1.0', '{"dependentSchemas":{"0":{"required":["a"]}}}', '{"0":1,"a":1}', '{"0":1}'];
        yield 'dependentRequired of a name like a keyword' => ['3.1.0', '{"dependentRequired":{"properties":["a"]}}', '{"properties":1,"a":1}', '{"properties":1}'];
        yield 'dependencies of a name like a keyword' => ['3.0.3', '{"dependencies":{"properties":["a"]}}', '{"properties":1,"a":1}', '{"properties":1}'];
        yield 'data keeps its list' => ['3.1.0', '{"const":{"properties":["a"]}}', '{"properties":["a"]}', '{"properties":{"0":"a"}}'];
    }

    /** @return iterable<string, array{string}> */
    public static function provideA_list_in_place_of_a_map_is_an_errorCases(): iterable
    {
        yield 'properties' => ['{"type":"object","properties":[{"type":"string"}]}'];
        yield 'patternProperties' => ['{"type":"object","patternProperties":[{"type":"string"}]}'];
        yield 'dependentSchemas' => ['{"type":"object","dependentSchemas":[{"type":"object"}]}'];
        yield 'nested' => ['{"type":"object","properties":{"a":{"type":"object","properties":[{"type":"string"}]}}}'];
    }

    #[DataProvider('provideA_map_with_integer_names_validatesCases')]
    #[Test]
    public function a_map_with_integer_names_validates(string $version, string $schema, string $valid, string $invalid): void
    {
        $this->writeSpec($version, $schema);

        $this->assertSame([true, true], $this->validate($valid));
        $this->assertSame([false, false], $this->validate($invalid));
        $this->assertSame(DoctorCommand::EXIT_OK, $this->doctor());
    }

    #[DataProvider('provideA_list_in_place_of_a_map_is_an_errorCases')]
    #[Test]
    public function a_list_in_place_of_a_map_is_an_error(string $schema): void
    {
        $this->writeSpec('3.1.0', $schema);

        $this->assertSame([false, false], $this->validate('{"a":{}}'));
        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $this->doctor());
    }

    #[Test]
    public function a_read_only_property_with_an_integer_name_is_not_required_in_a_request(): void
    {
        $this->writeSpec('3.1.0', '{"type":"object","required":["0"],"properties":{"0":{"type":"string","readOnly":true},"1":{"type":"string"}}}');

        $this->assertSame([true, false], $this->validate('{"1":"a"}'));
        $this->assertSame([false, true], $this->validate('{"0":"a"}'));
    }

    /** @return array{bool, bool} whether the request and the response pass */
    private function validate(string $body): array
    {
        $body = DecodedBody::decodeJson($body);

        return [
            (new OpenApiRequestValidator())->validate('spec', 'POST', '/a', [], [], $body, 'application/json')->isValid(),
            (new OpenApiResponseValidator())->validate('spec', 'POST', '/a', 200, $body, 'application/json')->isValid(),
        ];
    }

    private function doctor(): int
    {
        return (new DoctorCommand(stdoutWriter: static function (): void {}))->run(['specs' => [$this->directory . '/spec.json'], 'format' => 'json']);
    }

    private function writeSpec(string $version, string $schema): void
    {
        $content = "{\"application/json\":{\"schema\":{$schema}}}";
        file_put_contents($this->directory . '/spec.json', <<<JSON
            {"openapi":"{$version}","info":{"title":"Integer names","version":"1"},
             "components":{"schemas":{"0":{"type":"string"},"1":{"type":"integer"}}},
             "paths":{"/a":{"post":{
                "requestBody":{"required":true,"content":{$content}},
                "responses":{"200":{"description":"ok","content":{$content}}}}}}}
            JSON);
        OpenApiSpecLoader::configure($this->directory);
    }
}
