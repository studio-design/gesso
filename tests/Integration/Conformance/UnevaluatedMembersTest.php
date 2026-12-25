<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Conformance;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function file_get_contents;
use function file_put_contents;
use function is_file;
use function json_decode;
use function json_encode;
use function mkdir;
use function rmdir;
use function str_contains;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class UnevaluatedMembersTest extends TestCase
{
    private string $directory;
    private OpenApiCoverageTracker $coverage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/gesso-unevaluated-' . uniqid('', true);
        mkdir($this->directory);
        OpenApiSpecLoader::reset();
        $this->coverage = new OpenApiCoverageTracker();
        OpenApiCoverageTracker::setCurrent($this->coverage);
    }

    protected function tearDown(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        if (is_file($this->directory . '/spec.json')) {
            unlink($this->directory . '/spec.json');
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    #[Test]
    public function both_body_validators_agree_with_the_official_unevaluated_verdicts(): void
    {
        // The conversion delta misses errors shared by bare and converted schemas.
        $paths = $cases = $components = [];
        foreach (['unevaluatedItems', 'unevaluatedProperties'] as $name) {
            $source = file_get_contents(__DIR__ . '/../../../vendor/json-schema-org/json-schema-test-suite/tests/draft2020-12/' . $name . '.json');
            $this->assertIsString($source);
            foreach (json_decode($source, false, 512, JSON_THROW_ON_ERROR) as $index => $group) {
                $schema = $group->schema;
                $sourceSchema = json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                if (str_contains($sourceSchema, '"$dynamicRef"')) {
                    // The two dynamic groups excluded by the converter check.
                    continue;
                }
                if (str_contains($sourceSchema, '#/$defs/') || str_contains($sourceSchema, '"$ref":"#"')) {
                    // Rebase the suite's local references, the recursive `#`
                    // included, to their new root inside the OpenAPI document.
                    $key = $name . $index;
                    $root = '#/components/schemas/' . $key;
                    $components[$key] = json_decode(str_replace(['#/$defs/', '"$ref":"#"'], [$root . '/$defs/', '"$ref":"' . $root . '"'], $sourceSchema), false, 512, JSON_THROW_ON_ERROR);
                    $schema = ['$ref' => $root];
                }
                $path = '/' . $name . '/' . $index;
                $paths[$path] = self::operation($schema);
                foreach ($group->tests as $test) {
                    $cases[] = [$path, $test];
                }
            }
        }
        $this->assertCount(196, $cases);

        $differences = [];
        foreach (['3.1.2', '3.2.1'] as $version) {
            $this->configure($paths, $version, $components);
            $request = new OpenApiRequestValidator();
            $response = new OpenApiResponseValidator(strictRequiredTracker: new StrictRequiredTracker());
            foreach ($cases as [$path, $test]) {
                $body = DecodedBody::fromJsonValue($test->data);
                $results = [
                    'request' => $request->validateWithoutRecording('spec', 'POST', $path, [], [], $body, 'application/json'),
                    'response' => $response->validateWithoutRecording('spec', 'POST', $path, 200, $body, 'application/json'),
                ];
                $expected = $test->valid ? OpenApiValidationOutcome::Success : OpenApiValidationOutcome::Failure;
                foreach ($results as $side => $result) {
                    if ($result->outcome() !== $expected || (!$test->valid && $result->issues()[0]->keyword === null)) {
                        $differences[] = "{$version} {$side} {$path} {$test->description} expected {$expected->name}, got " . $result->outcome()->name . ' ' . $result->errorMessage();
                    }
                }
            }
        }
        $this->assertSame([], $differences);
    }

    #[Test]
    public function a_reference_target_cannot_see_its_callers_annotations(): void
    {
        $this->configure([
            '/object' => self::operation(['$ref' => '#/components/schemas/ObjectBase', 'properties' => ['bar' => true]]),
            '/nested' => self::operation(['$ref' => '#/components/schemas/Outer', 'properties' => [
                'child' => ['properties' => ['bar' => true], 'unevaluatedProperties' => false],
            ]]),
            '/array' => self::operation(['$ref' => '#/components/schemas/ArrayBase', 'contains' => ['type' => 'string']]),
        ], components: [
            'ObjectBase' => ['properties' => ['foo' => true], 'unevaluatedProperties' => false],
            'Outer' => ['properties' => ['child' => ['properties' => ['foo' => true]]]],
            'ArrayBase' => ['prefixItems' => [true], 'unevaluatedItems' => false],
        ]);

        $validator = new OpenApiResponseValidator(strictRequiredTracker: new StrictRequiredTracker());
        foreach ([
            ['/object', (object) ['foo' => 1], (object) ['foo' => 1, 'bar' => 2], 'unevaluatedProperties'],
            ['/nested', (object) ['child' => (object) ['bar' => 1]], (object) ['child' => (object) ['foo' => 1]], 'unevaluatedProperties'],
            ['/array', ['a'], ['a', 'b'], 'unevaluatedItems'],
        ] as [$path, $valid, $invalid, $keyword]) {
            $allowed = $validator->validateWithoutRecording('spec', 'POST', $path, 200, DecodedBody::fromJsonValue($valid), 'application/json');
            $this->assertSame(OpenApiValidationOutcome::Success, $allowed->outcome(), $allowed->errorMessage());
            $rejected = $validator->validateWithoutRecording('spec', 'POST', $path, 200, DecodedBody::fromJsonValue($invalid), 'application/json');
            $this->assertSame(OpenApiValidationOutcome::Failure, $rejected->outcome(), $path);
            $this->assertSame($keyword, $rejected->issues()[0]->keyword);
        }
    }

    #[Test]
    public function adjacent_keywords_do_not_reach_across_a_reference(): void
    {
        $this->configure([
            '/if' => self::operation(['$ref' => '#/components/schemas/Predicate', 'then' => ['properties' => ['bar' => true]], 'unevaluatedProperties' => false]),
            '/min' => self::operation(['$ref' => '#/components/schemas/Strings', 'minContains' => 0]),
            '/max' => self::operation(['$ref' => '#/components/schemas/Strings', 'maxContains' => 0]),
            '/items' => self::operation(['$ref' => '#/components/schemas/Ints', 'prefixItems' => [true], 'unevaluatedItems' => false]),
            '/prefix' => self::operation(['$ref' => '#/components/schemas/Head', 'items' => ['type' => 'integer'], 'unevaluatedItems' => false]),
        ], components: [
            'Predicate' => ['if' => true],
            'Strings' => ['contains' => ['type' => 'string'], 'unevaluatedItems' => false],
            'Ints' => ['items' => ['type' => 'integer']],
            'Head' => ['prefixItems' => [true]],
        ]);
        $validator = new OpenApiResponseValidator(strictRequiredTracker: new StrictRequiredTracker());
        $differences = [];
        foreach ([
            ['/if', (object) ['bar' => 1], false],
            ['/min', [], false],
            ['/max', ['x'], true],
            ['/items', ['bad'], false],
            ['/prefix', ['bad'], false],
        ] as [$path, $value, $valid]) {
            $result = $validator->validateWithoutRecording('spec', 'POST', $path, 200, DecodedBody::fromJsonValue($value), 'application/json');
            $expected = $valid ? OpenApiValidationOutcome::Success : OpenApiValidationOutcome::Failure;
            if ($result->outcome() !== $expected || (!$valid && $result->issues()[0]->keyword === null)) {
                $differences[] = $path . ' ' . $result->errorMessage();
            }
        }
        $this->assertSame([], $differences);
    }

    #[Test]
    public function form_fields_keep_their_object_type_when_the_referrer_adds_a_bound(): void
    {
        $type = 'application/x-www-form-urlencoded';
        $schema = ['$ref' => '#/components/schemas/Base', 'properties' => ['field' => ['minProperties' => 1], 'new' => true]];
        $this->configure(['/form' => self::operation($schema, $type)], components: [
            'Base' => ['properties' => ['field' => ['type' => 'object']], 'unevaluatedProperties' => false],
        ]);
        $request = new OpenApiRequestValidator();
        $valid = $request->validateWithoutRecording('spec', 'POST', '/form', [], [], DecodedBody::present('field=%7B%22x%22%3A1%7D'), $type);
        $this->assertSame(OpenApiValidationOutcome::Success, $valid->outcome(), $valid->errorMessage());
        $empty = $request->validateWithoutRecording('spec', 'POST', '/form', [], [], DecodedBody::present('field=%7B%7D'), $type);
        $this->assertSame(OpenApiValidationOutcome::Failure, $empty->outcome());
        $this->assertSame('minProperties', $empty->issues()[0]->keyword);
    }

    #[Test]
    public function a_separate_target_still_drives_form_and_querystring_coercion(): void
    {
        $type = 'application/x-www-form-urlencoded';
        $schema = ['$ref' => '#/components/schemas/Base', 'properties' => ['new' => true]];
        $operation = self::operation($schema, $type);
        $operation['post']['parameters'] = [[
            'in' => 'querystring', 'name' => 'filters', 'content' => [$type => ['schema' => $schema]],
        ]];
        $this->configure(['/form' => $operation], '3.2.1', [
            'Base' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'unevaluatedProperties' => false],
        ]);

        $request = new OpenApiRequestValidator();
        foreach ([
            [['id' => '5'], 'id=5', OpenApiValidationOutcome::Success],
            [['id' => '5', 'new' => '2'], 'id=5', OpenApiValidationOutcome::Failure],
            [['id' => '5'], 'id=5&new=2', OpenApiValidationOutcome::Failure],
        ] as [$query, $form, $outcome]) {
            $result = $request->validateWithoutRecording('spec', 'POST', '/form', $query, [], DecodedBody::fromLegacy($form), $type);
            $this->assertSame($outcome, $result->outcome(), $result->errorMessage());
            if ($outcome === OpenApiValidationOutcome::Failure) {
                $this->assertSame('unevaluatedProperties', $result->issues()[0]->keyword);
            }
        }
    }

    #[Test]
    public function failing_and_successful_checks_record_coverage_and_a_skip_stays_distinct(): void
    {
        $schema = ['properties' => ['rows' => [
            'prefixItems' => [true],
            'contains' => ['type' => 'string'],
            'unevaluatedItems' => false,
        ]]];
        $this->configure([
            '/invalid' => self::operation($schema),
            '/valid' => self::operation($schema),
            '/skipped' => self::operation($schema, 'text/plain'),
        ]);
        $request = new OpenApiRequestValidator();
        $response = new OpenApiResponseValidator(strictRequiredTracker: new StrictRequiredTracker());
        foreach ([
            ['/invalid', [1, 2, 's'], OpenApiValidationOutcome::Failure],
            ['/valid', [1, 's'], OpenApiValidationOutcome::Success],
            ['/skipped', [1, 2, 's'], OpenApiValidationOutcome::Skipped],
        ] as [$path, $rows, $expected]) {
            $type = $path === '/skipped' ? 'text/plain' : 'application/json';
            $body = DecodedBody::fromJsonValue((object) ['rows' => $rows]);
            foreach ([
                $request->validate('spec', 'POST', $path, [], [], $body, $type),
                $response->validate('spec', 'POST', $path, 200, $body, $type),
            ] as $result) {
                $this->assertSame($expected, $result->outcome(), $path . ' ' . $result->errorMessage());
                if ($expected === OpenApiValidationOutcome::Failure) {
                    $this->assertSame('unevaluatedItems', $result->issues()[0]->keyword);
                    $this->assertSame('/rows', $result->issues()[0]->instancePath);
                }
            }
        }
        $report = $this->coverage->computeCoverageOn('spec');
        $this->assertSame(1, $report['responseCovered']);
        $this->assertSame(1, $report['responseViolated']);
        $this->assertSame(1, $report['responseSkipped']);
        foreach ($report['endpoints'] as $endpoint) {
            $this->assertTrue($endpoint['requestReached']);
            $this->assertSame(1, $endpoint['responses'][0]['hits']);
            $this->assertSame((int) ($endpoint['path'] === '/skipped'), $endpoint['skippedResponseCount']);
        }
    }

    /** @return array<string, mixed> */
    private static function operation(mixed $schema, string $type = 'application/json'): array
    {
        $content = [$type => ['schema' => $schema]];

        return ['post' => [
            'requestBody' => ['required' => true, 'content' => $content],
            'responses' => ['200' => ['description' => 'ok', 'content' => $content]],
        ]];
    }

    /**
     * @param array<string, mixed> $paths
     * @param array<string, mixed> $components
     */
    private function configure(array $paths, string $version = '3.1.2', array $components = []): void
    {
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'Unevaluated members', 'version' => '1'],
            'paths' => $paths,
        ];
        if ($components !== []) {
            $spec['components']['schemas'] = $components;
        }
        file_put_contents($this->directory . '/spec.json', json_encode($spec, JSON_THROW_ON_ERROR));
        OpenApiSpecLoader::configure($this->directory);
    }
}
