<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

use function array_map;
use function get_object_vars;

/**
 * Issue #1037: `validation.schema_cache_kb` trades parsing time for memory and
 * must not change what validation reports.
 */
class SharedSchemaBudgetParityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        StrictAdditionalPropertiesTracker::resetCurrent();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
    }

    protected function tearDown(): void
    {
        SchemaValidatorRunner::configureSharedBudget(null);
        StrictAdditionalPropertiesTracker::resetCurrent();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function a_zero_budget_reports_what_the_default_reports(): void
    {
        $default = $this->runCalls();

        SchemaValidatorRunner::configureSharedBudget(0);
        $this->assertSame([], (new ReflectionProperty(SchemaValidatorRunner::class, 'shared'))->getValue());
        $zero = $this->runCalls();

        $this->assertSame($default['results'], $zero['results']);
        $this->assertSame($default['coverage'], $zero['coverage']);
        $this->assertContains('Failure', $default['outcomes']);
        $this->assertContains('Success', $default['outcomes']);
    }

    /**
     * @return array{results: list<mixed>, outcomes: list<string>, coverage: array<string, mixed>}
     */
    private function runCalls(): array
    {
        OpenApiCoverageTracker::current()->resetOn();
        $responses = [new OpenApiResponseValidator(new StrictRequiredTracker(), maxErrors: 1), new OpenApiResponseValidator(new StrictRequiredTracker(), maxErrors: 20)];
        $requests = [new OpenApiRequestValidator(maxErrors: 1), new OpenApiRequestValidator(maxErrors: 20)];
        $bodies = [
            ['data' => [['id' => 1, 'name' => 'Fido']]],
            ['data' => [['id' => 'x'], ['name' => 2]]],
            ['data' => 'nope'],
        ];
        $requestBodies = [['name' => 'Rex'], ['name' => 3, 'tag' => 4], []];

        $results = [];
        // Each schema comes back after the others, so a zero budget parses it again.
        for ($round = 0; $round < 2; $round++) {
            foreach ([0, 1] as $validator) {
                foreach ($bodies as $body) {
                    $results[] = $responses[$validator]->validate('petstore-3.0', 'GET', '/v1/pets', 200, DecodedBody::present($body));
                }
                foreach ($requestBodies as $body) {
                    $results[] = $requests[$validator]->validate('petstore-3.0', 'POST', '/v1/pets', [], ['Content-Type' => 'application/json'], DecodedBody::present($body), 'application/json');
                }
            }
        }

        return [
            'results' => array_map(static fn($result): array => [$result->outcome(), $result->errors(), array_map(get_object_vars(...), $result->issues()), $result->isTruncated()], $results),
            'outcomes' => array_map(static fn($result): string => $result->outcome()->name, $results),
            'coverage' => OpenApiCoverageTracker::current()->exportStateOn(),
        ];
    }
}
