<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\PhpstanAliasesCommand;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;

use function clearstatcache;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function json_encode;
use function mkdir;
use function str_replace;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

final class PhpstanAliasesCommandTest extends TestCase
{
    use RemovesDirectories;
    private string $dir;

    protected function setUp(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSchemaConverter::resetWarningStateForTesting();
        $this->dir = sys_get_temp_dir() . '/gesso-phpstan-aliases-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSchemaConverter::resetWarningStateForTesting();
        $this->removeDir($this->dir);
    }

    /** @return iterable<string, array{string, array<string, mixed>|bool, string}> */
    public static function provideEach_mapping_row_produces_its_typeCases(): iterable
    {
        yield 'string' => ['3.1.0', ['type' => 'string'], 'string'];
        yield 'integer' => ['3.1.0', ['type' => 'integer'], 'int'];
        yield 'number' => ['3.1.0', ['type' => 'number'], 'int|float'];
        yield 'boolean' => ['3.1.0', ['type' => 'boolean'], 'bool'];
        yield 'null' => ['3.1.0', ['type' => 'null'], 'null'];
        yield 'type list (3.1 nullable)' => ['3.1.0', ['type' => ['string', 'null']], 'string|null'];
        yield '3.0 nullable' => ['3.0.3', ['type' => 'string', 'nullable' => true], 'string|null'];
        yield 'value constraints are not carried' => ['3.1.0', ['type' => 'string', 'format' => 'email', 'minLength' => 3, 'description' => 'd'], 'string'];
        yield 'string enum' => ['3.1.0', ['type' => 'string', 'enum' => ['a', 'b']], "'a'|'b'"];
        yield 'untyped enum' => ['3.1.0', ['enum' => [1, 1.5, true, null, 'x']], "1|1.5|true|null|'x'"];
        yield 'enum filtered by type' => ['3.1.0', ['type' => 'integer', 'enum' => [1, 'a', 2.0]], '1|2'];
        yield '3.0 nullable enum' => ['3.0.3', ['type' => 'string', 'enum' => ['a'], 'nullable' => true], "'a'|null"];
        yield 'const' => ['3.1.0', ['const' => 'x'], "'x'"];
        yield 'sealed object' => ['3.1.0', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'string']], 'required' => ['a'], 'additionalProperties' => false], 'array{a: int, b?: string}'];
        yield 'empty sealed object' => ['3.1.0', ['type' => 'object', 'additionalProperties' => false], 'array{}'];
        yield 'open object' => ['3.1.0', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'string']], 'required' => ['a']], 'array{a: int, b?: string, ...<string, mixed>}'];
        yield 'open object, additionalProperties true' => ['3.1.0', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => true], 'array{a?: int, ...<string, mixed>}'];
        yield 'properties and additionalProperties schema' => ['3.1.0', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a'], 'additionalProperties' => ['type' => 'string']], 'array{a: int, ...<string, string>}'];
        yield 'map' => ['3.1.0', ['type' => 'object', 'additionalProperties' => ['type' => 'integer']], 'array<string, int>'];
        yield 'bare object' => ['3.1.0', ['type' => 'object'], 'array<string, mixed>'];
        yield 'list' => ['3.1.0', ['type' => 'array', 'items' => ['type' => 'string']], 'list<string>'];
        yield 'list without items' => ['3.1.0', ['type' => 'array'], 'list<mixed>'];
        yield 'empty schema' => ['3.1.0', [], 'mixed'];
        yield 'true schema' => ['3.1.0', true, 'mixed'];
        yield 'single-branch allOf' => ['3.1.0', ['allOf' => [['type' => 'string']], 'description' => 'd'], 'string'];
        yield 'oneOf null idiom' => ['3.1.0', ['oneOf' => [['type' => 'string'], ['type' => 'null']]], 'string|null'];
        yield 'anyOf null idiom, null first' => ['3.1.0', ['anyOf' => [['type' => 'null'], ['type' => 'integer']]], 'int|null'];
        yield 'anyOf' => ['3.1.0', ['anyOf' => [['type' => 'string'], ['type' => 'integer', 'minimum' => 0], ['type' => 'array', 'items' => ['type' => 'string']]], 'description' => 'd'], 'string|int|list<string>'];
        yield 'anyOf with overlapping branches' => ['3.1.0', ['anyOf' => [['type' => 'string'], ['type' => 'string', 'maxLength' => 2], ['type' => ['string', 'null']]]], 'string|string|null'];
        yield '3.0 nullable anyOf' => ['3.0.3', ['anyOf' => [['type' => 'string'], ['type' => 'integer']], 'nullable' => true], 'string|int|null'];
        yield 'allOf of open objects' => ['3.1.0', ['allOf' => [
            ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'tag' => ['type' => 'string']], 'required' => ['id']],
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'tag' => ['type' => 'string']], 'required' => ['name', 'tag', 'extra'], 'additionalProperties' => true],
            ['type' => 'object'],
        ], 'description' => 'd'], 'array{id: int, tag: string, name: string, extra: mixed, ...<string, mixed>}'];
        yield 'allOf required names equal only as numbers' => ['3.1.0', ['allOf' => [['type' => 'object', 'required' => ['01']], ['type' => 'object', 'required' => ['1.0']]]], "array{'01': mixed, '1.0': mixed, ...<string, mixed>}"];
        yield 'allOf of objects without properties' => ['3.1.0', ['allOf' => [['type' => 'object'], ['type' => ['object']]]], 'array<string, mixed>'];
        yield '3.0 nullable allOf' => ['3.0.3', ['allOf' => [['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]], ['type' => 'object', 'required' => ['a']]], 'nullable' => true], 'array{a: int, ...<string, mixed>}|null'];
        yield 'required key missing from open properties' => ['3.1.0', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['b']], 'array{a?: int, b: mixed, ...<string, mixed>}'];
        yield 'required key typed by additionalProperties' => ['3.1.0', ['type' => 'object', 'required' => ['b'], 'additionalProperties' => ['type' => 'string']], 'array{b: string, ...<string, string>}'];
        yield 'writeOnly property is left out' => ['3.1.0', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'secret' => ['type' => 'string', 'writeOnly' => true]], 'required' => ['a', 'secret'], 'additionalProperties' => false], 'array{a: int}'];
        yield 'readOnly is an annotation' => ['3.0.3', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'readOnly' => true]], 'required' => ['id']], 'array{id: int, ...<string, mixed>}'];
        yield 'quote in enum value' => ['3.1.0', ['type' => 'string', 'enum' => ["it's", 'back\\slash']], "'it\\'s'|'back\\\\slash'"];
        yield 'quoted keys' => ['3.1.0', ['type' => 'object', 'properties' => ['a-b' => ['type' => 'integer'], '123' => ['type' => 'string']], 'additionalProperties' => false], "array{'a-b'?: int, '123'?: string}"];
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function provideA_schema_without_an_exact_type_is_listed_instead_of_widenedCases(): iterable
    {
        $object = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind']];

        yield 'two-branch oneOf' => ['3.1.0', ['T' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]], 'components.schemas.T: oneOf at #/components/schemas/T'];
        yield 'properties without type' => ['3.1.0', ['T' => ['properties' => ['a' => ['type' => 'string']]]], 'components.schemas.T: untyped-structure at #/components/schemas/T (add "type": "object" or "array")'];
        yield 'patternProperties' => ['3.1.0', ['T' => ['type' => 'object', 'patternProperties' => ['^x' => ['type' => 'string']]]], 'components.schemas.T: unsupported keyword "patternProperties" at #/components/schemas/T'];
        yield 'if/then' => ['3.1.0', ['T' => ['type' => 'object', 'properties' => ['a' => ['if' => ['type' => 'string'], 'then' => ['minLength' => 1]]]]], 'components.schemas.T: unsupported keyword "if" at #/components/schemas/T/properties/a'];
        yield 'discriminator with mapping' => ['3.1.0', [
            'Cat' => $object,
            'Dog' => $object,
            'T' => ['oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']], 'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']]],
        ], 'components.schemas.T: allOf at #/components/schemas/T'];
        yield 'tuple items' => ['3.0.3', ['T' => ['type' => 'array', 'items' => [['type' => 'string'], ['type' => 'integer']]]], 'components.schemas.T: tuple items at #/components/schemas/T/items'];
        yield 'object enum value' => ['3.1.0', ['T' => ['type' => 'object', 'enum' => [['a' => 1]]]], 'components.schemas.T: enum value that is an array or object at #/components/schemas/T'];
        yield 'closed object requiring an undeclared key' => ['3.1.0', ['T' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['b'], 'additionalProperties' => false]], 'components.schemas.T: required property "b" is not in properties of a closed object at #/components/schemas/T'];
        yield 'control character in a key' => ['3.1.0', ['T' => ['type' => 'object', 'properties' => ["a\nb" => ['type' => 'string']]]], 'components.schemas.T: property name with a control character at #/components/schemas/T/properties/a\nb'];
        yield 'oneOf null idiom whose other branch accepts null' => ['3.1.0', ['T' => ['oneOf' => [['type' => ['string', 'null']], ['type' => 'null']]]], 'components.schemas.T: oneOf at #/components/schemas/T'];
        yield 'allOf with a closed branch' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object', 'additionalProperties' => false], ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]]]], 'components.schemas.T: allOf branch that is not an open object at #/components/schemas/T/allOf/0'];
        yield 'allOf with an additionalProperties schema' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object'], ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]]], 'components.schemas.T: allOf branch that is not an open object at #/components/schemas/T/allOf/1'];
        yield 'allOf with a null additionalProperties' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object'], ['type' => 'object', 'additionalProperties' => null]]]], 'components.schemas.T: allOf branch that is not an open object at #/components/schemas/T/allOf/1'];
        yield 'allOf with a non-object branch' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object'], ['type' => 'string']]]], 'components.schemas.T: allOf branch that is not an open object at #/components/schemas/T/allOf/1'];
        yield 'allOf with an untyped branch' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object'], ['required' => ['a']]]]], 'components.schemas.T: allOf branch that is not an open object at #/components/schemas/T/allOf/1'];
        yield 'allOf branches typing one property differently' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string']]], ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'minLength' => 1]]]]]], 'components.schemas.T: allOf branches give property "a" different schemas at #/components/schemas/T/allOf/1/properties/a'];
        yield 'allOf branch with an unsupported keyword' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object'], ['type' => 'object', 'not' => ['required' => ['a']]]]]], 'components.schemas.T: unsupported keyword "not" at #/components/schemas/T/allOf/1'];
        yield 'allOf with structural siblings' => ['3.1.0', ['T' => ['type' => 'object', 'allOf' => [['type' => 'object'], ['type' => 'object']]]], 'components.schemas.T: allOf at #/components/schemas/T'];
        yield 'allOf branch forbidding a property' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object'], ['type' => 'object', 'properties' => ['s' => ['type' => 'string', 'writeOnly' => true]]]]]], 'components.schemas.T: forbidden property "s" on an open object at #/components/schemas/T/allOf/1/properties/s'];
        yield 'allOf property without an exact type' => ['3.1.0', ['T' => ['allOf' => [['type' => 'object'], ['type' => 'object', 'properties' => ['a' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]]]]]], 'components.schemas.T: oneOf at #/components/schemas/T/allOf/1/properties/a'];
        yield 'writeOnly property on an open object' => ['3.1.0', ['T' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'secret' => ['type' => 'string', 'writeOnly' => true]]]], 'components.schemas.T: forbidden property "secret" on an open object at #/components/schemas/T/properties/secret'];
        yield 'forbidden property required by a closed object' => ['3.1.0', ['T' => ['type' => 'object', 'properties' => ['a' => false], 'required' => ['a'], 'additionalProperties' => false]], 'components.schemas.T: forbidden property "a" is required at #/components/schemas/T/properties/a'];
        yield 'required that is not a list of names' => ['3.1.0', ['T' => ['type' => 'object', 'required' => [123]]], 'components.schemas.T: malformed required at #/components/schemas/T/required'];
        yield 'anyOf with a branch without an exact type' => ['3.1.0', ['T' => ['anyOf' => [['type' => 'string'], ['type' => 'object', 'patternProperties' => ['^x' => ['type' => 'string']]]]]], 'components.schemas.T: unsupported keyword "patternProperties" at #/components/schemas/T/anyOf/1'];
        yield 'anyOf with structural siblings' => ['3.1.0', ['T' => ['type' => 'string', 'anyOf' => [['minLength' => 1], ['maxLength' => 0]]]], 'components.schemas.T: anyOf at #/components/schemas/T'];
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function provideUsage_errors_exit_2Cases(): iterable
    {
        yield 'no spec' => [['--prefix=X'], '--spec is required.'];
        yield 'format' => [['--spec=s.json', '--format=json'], 'Unsupported --format=json.'];
        yield 'prefix' => [['--spec=s.json', '--prefix=1Api'], '--prefix must be a PHP identifier, got "1Api".'];
        yield 'empty prefix' => [['--spec=s.json', '--prefix='], '--prefix must be a PHP identifier, got "".'];
        yield 'check without output file' => [['--spec=s.json', '--check'], '--check needs --output-file.'];
        yield 'unknown argument' => [['--spec=s.json', '--bogus'], 'Unknown argument(s): --bogus'];
        yield 'unreadable spec' => [['--spec=/nonexistent/s.json'], '[GSO011] Spec is not a readable file: /nonexistent/s.json'];
    }

    /** @param array<string, mixed>|bool $schema */
    #[Test]
    #[DataProvider('provideEach_mapping_row_produces_its_typeCases')]
    public function each_mapping_row_produces_its_type(string $openapi, array|bool $schema, string $expected): void
    {
        $spec = ['openapi' => $openapi, 'info' => ['title' => 't', 'version' => '1'], 'paths' => [], 'components' => ['schemas' => ['T' => $schema]]];

        [$exit, $stdout] = $this->runCommand($spec);

        $this->assertSame(0, $exit);
        $this->assertSame(
            "# Generated by `gesso phpstan:aliases`. Do not edit; re-run the command.\n"
            . "parameters:\n"
            . "\ttypeAliases:\n"
            . "\t\tOpenApiT: '" . str_replace("'", "''", $expected) . "'\n",
            $stdout,
        );
    }

    /** @param array<string, mixed> $schemas */
    #[Test]
    #[DataProvider('provideA_schema_without_an_exact_type_is_listed_instead_of_widenedCases')]
    public function a_schema_without_an_exact_type_is_listed_instead_of_widened(string $openapi, array $schemas, string $line): void
    {
        $spec = ['openapi' => $openapi, 'info' => ['title' => 't', 'version' => '1'], 'paths' => [], 'components' => ['schemas' => $schemas]];

        [$exit, $stdout] = $this->runCommand($spec);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("\n#   " . $line . "\n", $stdout);
        $this->assertStringNotContainsString('OpenApiT:', $stdout);
    }

    #[Test]
    public function responses_are_listed_by_operation_when_they_cannot_be_typed(): void
    {
        $spec = self::spec([
            '/bad' => ['get' => ['responses' => ['200' => self::json(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Bad']])]]],
            '/text' => ['get' => ['responses' => ['200' => ['description' => 'd', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]]]]],
            '/two' => ['get' => ['responses' => ['200' => ['description' => 'd', 'content' => [
                'application/json' => ['schema' => ['type' => 'string']],
                'application/problem+json' => ['schema' => ['type' => 'integer']],
            ]]]]],
            '/same' => ['get' => ['responses' => ['200' => ['description' => 'd', 'content' => [
                'application/json' => ['schema' => ['type' => 'string']],
                'application/problem+json' => ['schema' => ['type' => 'string']],
            ]]]]],
            '/empty' => ['get' => ['responses' => ['204' => ['description' => 'd']]]],
        ], ['Bad' => ['type' => 'object', 'not' => ['required' => ['x']]]]);

        [$exit, $stdout, $stderr] = $this->runCommand($spec);

        $this->assertSame(0, $exit);
        $this->assertSame(
            "# Generated by `gesso phpstan:aliases`. Do not edit; re-run the command.\n"
            . "#\n"
            . "# Not generated (4):\n"
            . "#   components.schemas.Bad: unsupported keyword \"not\" at #/components/schemas/Bad\n"
            . "#   GET /bad 200 application/json: uses component Bad (not generated) at #/paths/~1bad/get/responses/200/content/application~1json/schema/items\n"
            . "#   GET /text 200: not-json (text/plain)\n"
            . "#   GET /two 200: multiple-json-schemas (application/json, application/problem+json)\n"
            . "parameters:\n"
            . "\ttypeAliases:\n"
            . "\t\t# GET /same 200 application/json\n"
            . "\t\tOpenApiGetSame200: 'string'\n",
            $stdout,
        );
        $this->assertSame("[Gesso] 1 aliases, 4 not generated.\n", $stderr);
    }

    #[Test]
    public function components_are_referenced_by_alias_name_and_builtins_stay_inline(): void
    {
        $spec = self::spec([
            '/pets' => ['get' => ['operationId' => 'listPets', 'responses' => ['200' => self::json(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Pet']])]]],
            '/pets/{petId}' => [
                'get' => ['responses' => [
                    '2XX' => self::json(['$ref' => '#/components/schemas/Pet']),
                    'default' => self::json(['type' => 'object', 'properties' => ['pet' => ['$ref' => '#/components/schemas/Pet', 'nullable' => true]]]),
                ]],
            ],
        ], [
            'Id' => ['type' => 'integer'],
            'Pet' => ['type' => 'object', 'properties' => ['id' => ['$ref' => '#/components/schemas/Id']], 'required' => ['id']],
            'pet_status' => ['type' => 'string', 'enum' => ['available']],
            'NullablePet' => ['allOf' => [['$ref' => '#/components/schemas/Pet']], 'nullable' => true],
        ], '3.0.3');

        [, $stdout] = $this->runCommand($spec);

        $this->assertSame(
            "# Generated by `gesso phpstan:aliases`. Do not edit; re-run the command.\n"
            . "parameters:\n"
            . "\ttypeAliases:\n"
            . "\t\tOpenApiId: 'int'\n"
            . "\t\tOpenApiPet: 'array{id: int, ...<string, mixed>}'\n"
            . "\t\tOpenApiPetStatus: '''available'''\n"
            . "\t\tOpenApiNullablePet: 'OpenApiPet|null'\n"
            . "\t\t# GET /pets 200 application/json\n"
            . "\t\tOpenApiListPets200: 'list<OpenApiPet>'\n"
            . "\t\t# GET /pets/{petId} 2XX application/json\n"
            . "\t\tOpenApiGetPetsPetId2XX: 'OpenApiPet'\n"
            . "\t\t# GET /pets/{petId} default application/json\n"
            . "\t\tOpenApiGetPetsPetIdDefault: 'array{pet?: OpenApiPet, ...<string, mixed>}'\n",
            $stdout,
        );
    }

    #[Test]
    public function colliding_alias_names_are_all_listed_and_their_users_inline_the_schema(): void
    {
        $spec = self::spec([
            '/pets' => ['get' => ['operationId' => 'listPets', 'responses' => ['200' => self::json(['type' => 'string'])]]],
            '/other' => ['get' => ['responses' => ['200' => self::json(['$ref' => '#/components/schemas/ListPets200'])]]],
        ], ['ListPets200' => ['type' => 'array', 'items' => ['type' => 'string']]]);

        [, $stdout] = $this->runCommand($spec, ['--prefix=Api']);

        $this->assertSame(
            "# Generated by `gesso phpstan:aliases`. Do not edit; re-run the command.\n"
            . "#\n"
            . "# Not generated (2):\n"
            . "#   components.schemas.ListPets200: alias name ApiListPets200 is also produced by GET /pets 200 application/json\n"
            . "#   GET /pets 200 application/json: alias name ApiListPets200 is also produced by components.schemas.ListPets200\n"
            . "parameters:\n"
            . "\ttypeAliases:\n"
            . "\t\t# GET /other 200 application/json\n"
            . "\t\tApiGetOther200: 'list<string>'\n",
            $stdout,
        );
    }

    #[Test]
    public function responses_of_every_declared_method_are_typed(): void
    {
        $spec = self::spec([
            '/x' => [
                'options' => ['responses' => ['200' => self::json(['type' => 'string'])]],
                'head' => ['responses' => ['200' => self::json(['type' => 'string'])]],
                'trace' => ['responses' => ['200' => self::json(['type' => 'string'])]],
            ],
        ], []);

        [, $stdout] = $this->runCommand($spec);

        $this->assertStringContainsString("\t\tOpenApiOptionsX200: 'string'\n", $stdout);
        $this->assertStringContainsString("\t\tOpenApiHeadX200: 'string'\n", $stdout);
        $this->assertStringContainsString("\t\tOpenApiTraceX200: 'string'\n", $stdout);
    }

    #[Test]
    public function percent_signs_are_escaped_from_neon_parameter_expansion(): void
    {
        $spec = self::spec(['/a%b%' => ['get' => ['responses' => ['200' => self::json(['type' => 'string', 'enum' => ['%unknown%']])]]]], []);

        [, $stdout] = $this->runCommand($spec);

        $this->assertStringContainsString("\t\t# GET /a%%b%% 200 application/json\n\t\tOpenApiGetAB200: '''%%unknown%%'''\n", $stdout);
    }

    #[Test]
    public function a_spec_without_aliases_writes_an_empty_map(): void
    {
        [$exit, $stdout] = $this->runCommand(self::spec([], []));

        $this->assertSame(0, $exit);
        $this->assertSame("# Generated by `gesso phpstan:aliases`. Do not edit; re-run the command.\nparameters:\n\ttypeAliases: []\n", $stdout);
    }

    #[Test]
    public function check_compares_the_output_file_without_touching_it(): void
    {
        $spec = self::spec([], ['T' => ['type' => 'string']]);
        $file = $this->dir . '/aliases.neon';
        [$exit] = $this->runCommand($spec, ['--output-file=' . $file]);
        $this->assertSame(0, $exit);
        $expected = (string) file_get_contents($file);
        touch($file, 1_000_000);
        clearstatcache();

        [$exit, $stdout, $stderr] = $this->runCommand($spec, ['--output-file=' . $file, '--check']);
        $this->assertSame([0, '', "[Gesso] 1 aliases, 0 not generated.\n"], [$exit, $stdout, $stderr]);

        file_put_contents($file, $expected . ' ');
        [$exit, , $stderr] = $this->runCommand($spec, ['--output-file=' . $file, '--check']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("[Gesso] [GSO631] {$file} ", $stderr);
        clearstatcache();
        $this->assertSame($expected . ' ', file_get_contents($file));

        [$exit, , $stderr] = $this->runCommand($spec, ['--output-file=' . $this->dir . '/missing.neon', '--check']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[GSO631]', $stderr);

        file_put_contents($file, $expected);
        touch($file, 1_000_000);
        clearstatcache();
        $this->runCommand($spec, ['--output-file=' . $file, '--check']);
        clearstatcache();
        $this->assertSame(1_000_000, filemtime($file));
    }

    #[Test]
    public function a_recursive_schema_is_listed_as_not_generated(): void
    {
        $spec = self::spec([], ['A' => ['type' => 'object', 'properties' => ['b' => ['$ref' => '#/components/schemas/B']]], 'B' => ['type' => 'object', 'properties' => ['a' => ['$ref' => '#/components/schemas/A']]]]);

        [$exit, $stdout, $stderr] = $this->runCommand($spec);

        $this->assertSame([0, "[Gesso] 0 aliases, 2 not generated.\n"], [$exit, $stderr]);
        $this->assertStringContainsString('components.schemas.A: recursive schema at spec.json#/components/schemas/A', $stdout);
    }

    /** @param list<string> $argv */
    #[Test]
    #[DataProvider('provideUsage_errors_exit_2Cases')]
    public function usage_errors_exit_2(array $argv, string $message): void
    {
        $stdout = '';
        $stderr = '';
        $command = new PhpstanAliasesCommand(
            static function (string $m) use (&$stdout): void {
                $stdout .= $m;
            },
            static function (string $m) use (&$stderr): void {
                $stderr .= $m;
            },
        );

        $this->assertSame(2, $command->run(PhpstanAliasesCommand::parseArgv($argv)));
        $this->assertSame('', $stdout);
        $this->assertStringStartsWith("[Gesso] {$message}\n", $stderr);
    }

    /**
     * @param array<string, mixed> $paths
     * @param array<string, mixed> $schemas
     *
     * @return array<string, mixed>
     */
    private static function spec(array $paths, array $schemas, string $openapi = '3.1.0'): array
    {
        return ['openapi' => $openapi, 'info' => ['title' => 't', 'version' => '1'], 'paths' => $paths, 'components' => ['schemas' => $schemas]];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function json(array $schema): array
    {
        return ['description' => 'd', 'content' => ['application/json' => ['schema' => $schema]]];
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<string> $argv
     *
     * @return array{int, string, string}
     */
    private function runCommand(array $spec, array $argv = []): array
    {
        // `{}` must reach the loader as an object, not `[]`.
        $json = (string) json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        file_put_contents($this->dir . '/spec.json', str_replace(['"T":[]', '"paths":[]', '"schemas":[]'], ['"T":{}', '"paths":{}', '"schemas":{}'], $json));
        $stdout = '';
        $stderr = '';
        $command = new PhpstanAliasesCommand(
            static function (string $m) use (&$stdout): void {
                $stdout .= $m;
            },
            static function (string $m) use (&$stderr): void {
                $stderr .= $m;
            },
        );
        $exit = $command->run(PhpstanAliasesCommand::parseArgv(['--spec=' . $this->dir . '/spec.json', ...$argv]));

        return [$exit, $stdout, $stderr];
    }
}
