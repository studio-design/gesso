<?php

declare(strict_types=1);

use Examples\Pest\Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Pest configuration
|--------------------------------------------------------------------------
|
| Gives every `it(...)` block under tests/Feature the Testbench harness in
| TestCase.php. In your Laravel project, add the trait to your own TestCase:
|
|     pest()->extend(Tests\TestCase::class)
|         ->use(Studio\Gesso\Laravel\ValidatesOpenApiSchema::class)
|         ->in('Feature');
*/

pest()->extend(TestCase::class)->in('Feature');
