<?php

declare(strict_types=1);

namespace Examples\Core\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\JsonValidationResultRenderer;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;

final class PetContractTest extends TestCase
{
    #[Test]
    public function validates_a_response_without_a_framework_adapter(): void
    {
        // The validator records the coverage observation itself (issue #535),
        // so this assertion is the whole test — the coverage table appears
        // without a manual OpenApiCoverageTracker call.
        $result = (new OpenApiResponseValidator())->validate(
            'petstore',
            'GET',
            '/pets',
            200,
            DecodedBody::present([['id' => 1, 'name' => 'Fido']]),
            'application/json',
        );

        // isValid() also accepts a skip. This test requires an actual check.
        $diagnostic = $result->outcome() === OpenApiValidationOutcome::Success
            ? ''
            : JsonValidationResultRenderer::render($result);

        self::assertSame(OpenApiValidationOutcome::Success, $result->outcome(), $diagnostic);
    }
}
