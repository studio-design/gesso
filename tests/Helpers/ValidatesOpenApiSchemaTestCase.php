<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Helpers;

use Orchestra\Testbench\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function dirname;

/**
 * A project's base test case: it uses the trait, and its subclasses override
 * the trait's hooks. Only a real subclass makes PHP check an override's
 * signature against the trait's, which a method declared in the using class
 * itself does not.
 */
abstract class ValidatesOpenApiSchemaTestCase extends TestCase
{
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        config()->set('gesso.spec.default', 'petstore-3.0');
        // Each test turns on the side whose hooks it observes.
        config()->set('gesso.laravel.auto_assert', false);
        config()->set('gesso.laravel.auto_validate_request', false);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        parent::tearDown();
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }
}
