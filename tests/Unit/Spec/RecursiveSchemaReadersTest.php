<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use const E_USER_WARNING;
use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\RuleParity\SchemaFieldLookup;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesInspector;
use Studio\Gesso\Validation\Strict\StrictRequiredSchemaWalker;

use function array_filter;
use function array_map;
use function array_values;
use function basename;
use function bin2hex;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function hrtime;
use function implode;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function restore_error_handler;
use function set_error_handler;
use function sort;
use function str_replace;
use function sys_get_temp_dir;

/**
 * `recursive-twin-cyclic` and `recursive-twin-acyclic` differ only in the back
 * references: the second writes them out for two more levels. Every reader of
 * a resolved schema must say the same about both, one level past the first.
 */
final class RecursiveSchemaReadersTest extends TestCase
{
    use RemovesDirectories;

    private const TWINS = ['recursive-twin-cyclic', 'recursive-twin-acyclic'];
    private string $dir;

    protected function setUp(): void
    {
        // The fixtures hold an unenforced `format` on purpose, for doctor.
        set_error_handler(static fn(): bool => true, E_USER_WARNING);
        $this->dir = sys_get_temp_dir() . '/gesso-twin-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        OpenApiSpecLoader::reset();
    }

    protected function tearDown(): void
    {
        TrafficRecorder::resetCurrent();
        OpenApiCoverageTracker::resetCurrent();
        SchemaBranchTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        $this->removeDir($this->dir);
        restore_error_handler();
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<string, mixed>, bool}> version, schema of `w`, components, whether `red` is valid */
    public static function provideA_field_that_is_an_array_of_itselfCases(): iterable
    {
        $words = ['$ref' => '#/components/schemas/Words'];
        yield 'a word or a list of the same' => ['3.1.0', $words, ['Words' => ['type' => ['array', 'string'], 'items' => $words]], true];
        yield 'the same list by turns' => ['3.1.0', $words, ['Words' => ['type' => ['array', 'string'], 'items' => ['$ref' => '#/components/schemas/Other']], 'Other' => ['type' => ['array', 'string'], 'items' => $words]], true];
        yield 'the same items said twice' => ['3.1.0', $words, ['Words' => ['type' => ['array', 'string'], 'items' => $words, 'allOf' => [['items' => $words]]]], true];
        yield 'nothing but lists' => ['3.0.3', $words, ['Words' => ['type' => 'array', 'items' => $words]], false];
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>, array<string, string>}> components, valid fields, invalid fields */
    public static function provideA_form_reads_a_recursive_field_as_it_reads_any_otherCases(): iterable
    {
        $category = static fn(array $beside): array => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'parent' => ['$ref' => '#/components/schemas/Category'] + $beside]];
        foreach (['required' => ['name'], 'minProperties' => 1, 'readOnly' => false, 'default' => null, 'properties' => ['name' => ['maxLength' => 9]], 'allOf' => [['required' => ['id']]]] as $keyword => $value) {
            yield $keyword . ' beside the reference' => [['Form' => ['$ref' => '#/components/schemas/Category'], 'Category' => $category([$keyword => $value])], ['id' => '1', 'parent' => '{"id":2,"name":"b"}'], ['id' => '1', 'parent' => '{"id":"x","name":"b"}']];
        }
        yield 'a closed form that includes it' => [
            ['Form' => ['type' => 'object', 'allOf' => [['$ref' => '#/components/schemas/Category']], 'properties' => ['notify' => ['type' => 'boolean']], 'unevaluatedProperties' => false], 'Category' => $category([])],
            ['id' => '1', 'notify' => 'true'],
            ['id' => 'x', 'notify' => 'true'],
        ];
    }

    /** @return iterable<string, array{array<string, mixed>}> how `parent` refers to `Node` */
    public static function provideStrict_required_reads_as_deep_as_the_body_goesCases(): iterable
    {
        $node = ['$ref' => '#/components/schemas/Node'];
        yield 'plain' => [$node];
        yield 'nullable' => [['nullable' => true, 'allOf' => [$node]]];
        yield 'described' => [['description' => 'The node above.', 'allOf' => [$node]]];
        yield 'one branch' => [['nullable' => true, 'oneOf' => [$node]]];
        yield 'null or itself' => [['anyOf' => [$node, ['type' => 'null']]]];
        yield 'itself or null' => [['oneOf' => [$node, ['type' => 'null']]]];
        yield 'keywords beside the reference' => [$node + ['minProperties' => 1]];
        yield 'another name' => [['$ref' => '#/components/schemas/Above']];
    }

    #[Test]
    public function parameters_and_form_bodies_are_read_alike(): void
    {
        $probes = [
            // type coercion of a query parameter
            'deepObject valid' => [['filter' => ['next' => ['age' => '5']]], null, null],
            'deepObject invalid' => [['filter' => ['next' => ['age' => 'x']]], null, null],
            // which keys an exploded object claims
            'exploded object' => [['size' => '1', 'unknown' => 'x'], null, null],
            'exploded object invalid' => [['size' => 'x'], null, null],
        ];
        $bodies = [
            // a part that is an object is JSON
            'multipart valid' => [[], ['next' => '{"age":5}'], 'multipart/form-data'],
            'multipart invalid' => [[], ['next' => '{"age":"x"}'], 'multipart/form-data'],
        ];

        $verdicts = [];
        foreach (self::TWINS as $twin) {
            $this->load($twin);
            foreach ($probes as $name => [$query]) {
                $verdicts[$twin][$name] = self::verdict((new OpenApiRequestValidator())->validate('api', 'GET', '/nodes', $query, [], DecodedBody::absent(), null));
            }
            foreach ($bodies as $name => [$query, $body, $type]) {
                $verdicts[$twin][$name] = self::verdict((new OpenApiRequestValidator())->validate('api', 'POST', '/nodes', $query, [], DecodedBody::present($body), $type));
            }
        }

        $this->assertSame($verdicts['recursive-twin-acyclic'], $verdicts['recursive-twin-cyclic']);
        $this->assertSame('', $verdicts['recursive-twin-cyclic']['deepObject valid']);
        $this->assertSame('', $verdicts['recursive-twin-cyclic']['multipart valid']);
        $this->assertNotSame('', $verdicts['recursive-twin-cyclic']['deepObject invalid']);
        $this->assertNotSame('', $verdicts['recursive-twin-cyclic']['multipart invalid']);
        $this->assertNotSame('', $verdicts['recursive-twin-cyclic']['exploded object invalid']);
    }

    #[Test]
    public function a_reference_to_another_name_of_a_recursive_schema_is_read_as_that_schema(): void
    {
        file_put_contents($this->dir . '/api.json', json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/nodes' => ['get' => [
                'parameters' => [['name' => 'filter', 'in' => 'query', 'style' => 'deepObject', 'explode' => true, 'schema' => ['$ref' => '#/components/schemas/Filter']]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => [
                'Filter' => ['type' => 'object', 'properties' => ['age' => ['type' => 'integer'], 'next' => ['$ref' => '#/components/schemas/Another']]],
                'Another' => ['$ref' => '#/components/schemas/Filter'],
            ]],
        ], JSON_THROW_ON_ERROR));
        OpenApiSpecLoader::configure($this->dir);
        $verdict = static fn(string $age): string => self::verdict((new OpenApiRequestValidator())->validate('api', 'GET', '/nodes', ['filter' => ['next' => ['next' => ['age' => $age]]]], [], DecodedBody::absent(), null));

        $this->assertSame('', $verdict('5'));
        $this->assertNotSame('', $verdict('x'));
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $components
     */
    #[Test]
    #[DataProvider('provideA_field_that_is_an_array_of_itselfCases')]
    public function a_field_that_is_an_array_of_itself(string $version, array $schema, array $components, bool $valid): void
    {
        $form = ['schema' => ['type' => 'object', 'properties' => ['w' => $schema]]];
        $this->write($version, [
            'parameters' => [['name' => 'w', 'in' => 'query', 'schema' => $schema]],
            'requestBody' => ['content' => ['multipart/form-data' => $form, 'application/x-www-form-urlencoded' => $form]],
        ], $components);
        $validate = static fn(array $query, DecodedBody $body, ?string $type): bool => (new OpenApiRequestValidator())->validate('api', 'POST', '/nodes', $query, [], $body, $type)->isValid();

        $this->assertSame($valid, $validate(['w' => 'red'], DecodedBody::absent(), null));
        $this->assertSame($valid, $validate([], DecodedBody::present(['w' => 'red']), 'multipart/form-data'));
        $this->assertSame($valid, $validate([], DecodedBody::present(['w' => 'red']), 'application/x-www-form-urlencoded'));
    }

    /**
     * @param array<string, mixed> $components
     * @param array<string, string> $valid
     * @param array<string, string> $invalid
     */
    #[Test]
    #[DataProvider('provideA_form_reads_a_recursive_field_as_it_reads_any_otherCases')]
    public function a_form_reads_a_recursive_field_as_it_reads_any_other(array $components, array $valid, array $invalid): void
    {
        $form = ['schema' => ['$ref' => '#/components/schemas/Form']];
        $this->write('3.1.0', ['requestBody' => ['content' => ['multipart/form-data' => $form, 'application/x-www-form-urlencoded' => $form]]], $components);

        foreach (['multipart/form-data', 'application/x-www-form-urlencoded'] as $type) {
            $result = (new OpenApiRequestValidator())->validate('api', 'POST', '/nodes', [], [], DecodedBody::present($valid), $type);
            $this->assertSame([OpenApiValidationOutcome::Success, ''], [$result->outcome(), $result->isValid() ? '' : $result->errorMessage()], $type);
            $this->assertFalse((new OpenApiRequestValidator())->validate('api', 'POST', '/nodes', [], [], DecodedBody::present($invalid), $type)->isValid(), $type);
        }
    }

    #[Test]
    public function the_strict_and_parity_checks_read_past_the_first_level(): void
    {
        $body = json_decode('{"next":{"next":{"extra":1}}}', false, 512, JSON_THROW_ON_ERROR);
        $found = [];
        foreach (self::TWINS as $twin) {
            $this->load($twin);
            $schema = OpenApiSpecLoader::load('api')['paths']['/nodes']['get']['responses']['200']['content']['application/json']['schema'];
            $lookup = SchemaFieldLookup::find($schema, 'next.next.age');
            $found[$twin] = [
                'extra' => json_encode(StrictAdditionalPropertiesInspector::inspect($body, $schema)),
                'rule' => [$lookup['stop'], $lookup['schema']['type'] ?? null, $lookup['schema']['maximum'] ?? null],
            ];
            $found[$twin]['required'] = StrictRequiredSchemaWalker::analyse($schema)->lookup('/next/next');
        }

        $this->assertSame($found['recursive-twin-acyclic'], $found['recursive-twin-cyclic']);
        $this->assertStringContainsString('extra', $found['recursive-twin-cyclic']['extra']);
        $this->assertSame([null, 'integer', 200], $found['recursive-twin-cyclic']['rule']);
    }

    /** @param array<string, mixed> $parent */
    #[Test]
    #[DataProvider('provideStrict_required_reads_as_deep_as_the_body_goesCases')]
    public function strict_required_reads_as_deep_as_the_body_goes(array $parent): void
    {
        $list = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']]]];
        $response = static fn(array $schema): array => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema]]]]]];
        file_put_contents($this->dir . '/api.json', json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/inline' => $response($list), '/page' => $response(['$ref' => '#/components/schemas/Page'])],
            'components' => ['schemas' => [
                'Page' => $list,
                'Above' => ['$ref' => '#/components/schemas/Node'],
                'Node' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer'], 'parent' => $parent, 'labels' => ['type' => 'object', 'additionalProperties' => true], 'owner' => ['anyOf' => [['type' => 'object'], ['type' => 'array']]]]],
            ]],
        ], JSON_THROW_ON_ERROR));
        OpenApiSpecLoader::configure($this->dir);

        foreach (['/inline', '/page'] as $path) {
            $analysis = StrictRequiredSchemaWalker::analyse(OpenApiSpecLoader::load('api')['paths'][$path]['get']['responses']['200']['content']['application/json']['schema']);

            $this->assertSame(['kind' => 'required', 'required' => ['data']], $analysis->lookup('/'));
            foreach (['/data[*]', '/data[*]/parent', '/data[*]/parent/parent/parent'] as $pointer) {
                $this->assertSame(['kind' => 'required', 'required' => ['id']], $analysis->lookup($pointer), $path . $pointer);
                $this->assertSame(['kind' => 'map', 'coveringPointer' => $pointer . '/labels'], $analysis->lookup($pointer . '/labels/a'), $path . $pointer);
                $this->assertSame(['kind' => 'disjunction', 'coveringPointer' => $pointer . '/owner', 'reason' => 'anyOf'], $analysis->lookup($pointer . '/owner'), $path . $pointer);
            }
        }
    }

    #[Test]
    public function schema_branches_are_recorded_down_to_the_first_reference_back(): void
    {
        $node = ['$ref' => '#/components/schemas/Node'];
        $object = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];
        $list = $object(['data' => ['type' => 'array', 'items' => $node]]);
        $response = static fn(array $schema): array => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema]]]]]];
        $schemas = [
            'Page' => $list,
            'Above' => $node,
            'Node' => $object(['kind' => ['enum' => ['a', 'b']], 'parent' => ['$ref' => '#/components/schemas/Above'], 'owner' => ['$ref' => '#/components/schemas/User']]),
            'User' => $object(['email' => ['type' => ['string', 'null']], 'id' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]], 'nodes' => ['type' => 'array', 'items' => $node]]),
        ];
        // The same without the way back.
        $written = $schemas;
        $written['User']['properties']['nodes']['items'] = $written['Node']['properties']['parent'] = ['type' => 'object'];
        $bodies = [
            '{"data":[{"kind":"a","parent":{"parent":{"kind":"b"}},"owner":{"email":null,"id":1,"nodes":[{"kind":"b"}]}}]}',
            '{"data":[{}]}',
        ];
        $rows = [];
        foreach (['recursive' => $schemas, 'written' => $written] as $name => $components) {
            file_put_contents($this->dir . '/' . $name . '.json', json_encode([
                'openapi' => '3.1.0',
                'info' => ['title' => 't', 'version' => '1'],
                'paths' => ['/inline' => $response($list), '/page' => $response(['$ref' => '#/components/schemas/Page'])],
                'components' => ['schemas' => $components],
            ], JSON_THROW_ON_ERROR));
            OpenApiSpecLoader::reset();
            OpenApiSpecLoader::configure($this->dir);
            foreach (['/inline', '/page'] as $path) {
                foreach ($bodies as $body) {
                    $tracker = new SchemaBranchTracker();
                    $tracker->setRecording(true);
                    SchemaBranchTracker::setCurrent($tracker);
                    $result = (new OpenApiResponseValidator())->validate($name, 'GET', $path, 200, DecodedBody::fromJsonValue(json_decode($body)), 'application/json');
                    $this->assertTrue($result->isValid(), $result->errorMessage());
                    $rows[$name . $path][] = $tracker->rowsOn($name, 'GET', $path, '200', 'application/json');
                }
            }
        }

        $item = '/properties/data/items/properties/';
        $this->assertSame(['non_null' => false, 'null' => true], $rows['written/page'][0][$item . 'owner/properties/email/type']['outcomes']);
        $this->assertSame([1 => true, 0 => false], $rows['written/page'][0][$item . 'owner/properties/id/oneOf']['outcomes']);
        $this->assertSame(['absent' => true, 'present' => false], $rows['written/page'][1][$item . 'owner']['outcomes']);
        $this->assertSame($rows['written/page'], $rows['recursive/page']);
        $this->assertSame($rows['written/page'], $rows['recursive/inline']);
    }

    #[Test]
    public function a_marker_the_document_brought_along_is_no_reference(): void
    {
        $plain = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => ['integer', 'null']]]];
        $found = [];
        foreach (['plain' => $plain, 'marked' => $plain + [OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION => true]] as $name => $schema) {
            file_put_contents($this->dir . "/{$name}.json", json_encode([
                'openapi' => '3.1.0',
                'info' => ['title' => 't', 'version' => '1'],
                'paths' => ['/a' => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema]]]]]]],
            ], JSON_THROW_ON_ERROR));
            OpenApiSpecLoader::reset();
            OpenApiSpecLoader::configure($this->dir);
            $tracker = new SchemaBranchTracker();
            $tracker->setRecording(true);
            SchemaBranchTracker::setCurrent($tracker);
            $result = (new OpenApiResponseValidator())->validate($name, 'GET', '/a', 200, DecodedBody::fromJsonValue(json_decode('{"id":1}')), 'application/json');
            $found[$name] = [
                $result->isValid(),
                $tracker->rowsOn($name, 'GET', '/a', '200', 'application/json'),
                StrictRequiredSchemaWalker::analyse(OpenApiSpecLoader::load($name)['paths']['/a']['get']['responses']['200']['content']['application/json']['schema'])->lookup('/'),
            ];
        }

        $this->assertSame(['kind' => 'required', 'required' => ['id']], $found['plain'][2]);
        $this->assertSame($found['plain'], $found['marked']);
    }

    #[Test]
    public function recorded_traffic_redacts_a_password_named_below_a_recursive_reference(): void
    {
        foreach (self::TWINS as $twin) {
            $this->load($twin);
            mkdir($this->dir . '/' . $twin);
            TrafficRecorder::setCurrent(new TrafficRecorder($this->dir . '/' . $twin));

            (new OpenApiRequestValidator())->validate('api', 'POST', '/nodes', [], [], DecodedBody::fromJsonValue(json_decode('{"next":{"next":{"pin":"SECRET"}}}')), 'application/json');

            $recorded = implode('', array_map(static fn(string $file): string => (string) file_get_contents($file), glob($this->dir . '/' . $twin . '/*') ?: []));
            $this->assertStringContainsString('pin', $recorded, $twin);
            $this->assertStringNotContainsString('SECRET', $recorded, $twin);
        }
    }

    #[Test]
    public function recorded_traffic_redacts_a_password_behind_a_union_with_a_recursive_reference(): void
    {
        file_put_contents($this->dir . '/form.json', '{"Form":{"type":"object","properties":{"pin":{"anyOf":[{"$ref":"#/Code"},{"type":"null"}]}}},"Code":{"type":["string","object"],"format":"password","properties":{"former":{"$ref":"#/Code"}}}}');
        $this->write('3.1.0', ['requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => 'form.json#/Form']]]]], []);
        mkdir($this->dir . '/traffic');
        TrafficRecorder::setCurrent(new TrafficRecorder($this->dir . '/traffic'));

        (new OpenApiRequestValidator())->validate('api', 'POST', '/nodes', [], [], DecodedBody::fromJsonValue(json_decode('{"pin":"SECRET"}')), 'application/json');

        $recorded = implode('', array_map(static fn(string $file): string => (string) file_get_contents($file), glob($this->dir . '/traffic/*') ?: []));
        $this->assertStringContainsString('pin', $recorded);
        $this->assertStringNotContainsString('SECRET', $recorded);
    }

    #[Test]
    public function doctor_finds_the_same_problems(): void
    {
        $messages = [];
        foreach (self::TWINS as $twin) {
            $found = [];
            $issues = $this->doctorIssues(__DIR__ . '/../../fixtures/specs/' . $twin . '/api.json');
            foreach ($issues as $issue) {
                // Which keyword or format, not how often the levels repeat it.
                $found[$issue['code'] . ' ' . ($issue['category'] ?? '')] = true;
            }
            $messages[$twin] = $found;
            $this->assertStringContainsString('x-sku', json_encode($issues, JSON_THROW_ON_ERROR), $twin);
        }

        $this->assertSame($messages['recursive-twin-acyclic'], $messages['recursive-twin-cyclic']);
    }

    #[Test]
    public function doctor_reports_a_broken_schema_only_a_recursive_reference_leads_to(): void
    {
        file_put_contents($this->dir . '/nodes.json', '{"Outer":{"type":"object","properties":{"inner":{"$ref":"#/Inner"}}},"Inner":{"type":"object","properties":{"outer":{"oneOf":[{"$ref":"#/Outer"},{"$ref":"#/Inner"}]},"age":{"type":"integer","minimum":"1"}}}}');
        file_put_contents($this->dir . '/api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{"/a":{"get":{"responses":{"200":{"description":"ok","content":{"application/json":{"schema":{"$ref":"nodes.json#/Outer"}}}}}}}}}');

        $issues = array_values(array_filter($this->doctorIssues(), static fn(array $issue): bool => $issue['category'] === 'structure'));

        $this->assertCount(1, $issues);
        $this->assertStringContainsString('minimum', $issues[0]['message']);
        $this->assertSame('/paths/~1a/get/responses/200/content/application~1json/schema/properties/inner', $issues[0]['pointer']);
    }

    #[Test]
    public function doctor_reads_each_schema_of_a_large_cycle_once(): void
    {
        $schemas = $paths = [];
        for ($i = 0; $i < 300; $i++) {
            $properties = ['next' => ['$ref' => '#/components/schemas/S' . (($i + 1) % 300)]];
            for ($j = 0; $j < 10; $j++) {
                $properties['p' . $j] = ['type' => 'string', 'pattern' => '^[a-z]{' . $j . '}$', 'maxLength' => $i];
            }
            $schemas['S' . $i] = ['type' => 'object', 'properties' => $properties];
            $paths['/s' . $i] = ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/S' . $i]]]]]]];
        }
        file_put_contents($this->dir . '/api.json', json_encode(['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => $paths, 'components' => ['schemas' => $schemas]], JSON_THROW_ON_ERROR));
        $started = hrtime(true);

        $this->assertSame([], $this->doctorIssues());

        // Under 0.1 s; reading the whole cycle from every place took over 4 s.
        $this->assertLessThan(2.0, (hrtime(true) - $started) / 1e9);
    }

    #[Test]
    public function the_coverage_gate_sees_a_change_below_a_recursive_reference(): void
    {
        foreach (['base', 'head'] as $side) {
            mkdir($this->dir . '/' . $side);
            foreach (glob(__DIR__ . '/../../fixtures/specs/recursive-twin-cyclic/*.json') ?: [] as $file) {
                copy($file, $this->dir . '/' . $side . '/' . basename($file));
            }
        }
        file_put_contents($this->dir . '/coverage.json', '{"schema_version":3,"specs":{"api":{"endpoints":[]}}}');
        $gate = function (): string {
            OpenApiSpecLoader::reset();
            $output = '';
            $write = static function (string $message) use (&$output): void {
                $output .= $message;
            };
            (new CoverageGateCommand($write, $write))->run(['base_spec' => $this->dir . '/base/api.json', 'spec' => $this->dir . '/head/api.json', 'coverage' => $this->dir . '/coverage.json', 'format' => 'text', 'invalid_options' => []]);

            return $output;
        };

        $this->assertStringContainsString('No operation changed', $gate());
        // Only `closed.json` below its own back reference changes.
        $closed = $this->dir . '/head/closed.json';
        file_put_contents($closed, str_replace('"integer"', '"number"', (string) file_get_contents($closed)));

        $this->assertStringContainsString('GET /closed', $gate());
    }

    private static function verdict(OpenApiValidationResult $result): string
    {
        $issues = array_map(static fn($issue): string => $issue->instancePath . ' ' . $issue->keyword, $result->issues());
        sort($issues);

        return $result->isValid() ? '' : implode(', ', $issues);
    }

    /**
     * @param array<string, mixed> $operation of `POST /nodes`
     * @param array<string, mixed> $schemas
     */
    private function write(string $version, array $operation, array $schemas): void
    {
        file_put_contents($this->dir . '/api.json', json_encode([
            'openapi' => $version,
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/nodes' => ['post' => $operation + ['responses' => ['200' => ['description' => 'ok']]]]],
            'components' => ['schemas' => $schemas],
        ], JSON_THROW_ON_ERROR));
        OpenApiSpecLoader::configure($this->dir);
    }

    /** @return list<array<string, mixed>> */
    private function doctorIssues(?string $spec = null): array
    {
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });
        $command->run(['specs' => [$spec ?? $this->dir . '/api.json'], 'format' => 'json']);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR)['issues'];
    }

    private function load(string $twin): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs/' . $twin);
    }
}
