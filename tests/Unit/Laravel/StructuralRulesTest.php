<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Laravel;

use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Laravel\StructuralRules;

use function class_exists;
use function method_exists;
use function str_contains;

final class StructuralRulesTest extends TestCase
{
    #[Test]
    public function every_key_is_a_name_validator_failed_can_report(): void
    {
        foreach (StructuralRules::KEYWORDS as $rule => $keywords) {
            $this->assertTrue(
                str_contains($rule, '\\') ? class_exists($rule) : method_exists(Validator::class, 'validate' . $rule),
                $rule . ' is not a Laravel rule',
            );
        }
    }
}
