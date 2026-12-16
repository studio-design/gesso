<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const E_USER_DEPRECATED;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function restore_error_handler;
use function set_error_handler;

/**
 * 3.0 types the body parameter of both validators as `DecodedBody` (#877).
 */
final class BareBodyDeprecationTest extends TestCase
{
    private const REQUEST_ID = 'validator.request.bare_body';
    private const RESPONSE_ID = 'validator.response.bare_body';

    /** @var list<string> */
    private array $captured = [];

    protected function setUp(): void
    {
        parent::setUp();
        Deprecations::resetForTesting();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        $this->captured = [];
        set_error_handler(function (int $errno, string $message): bool {
            $this->captured[] = $message;

            return true;
        }, E_USER_DEPRECATED);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        Deprecations::resetForTesting();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function provideA_bare_body_raises_one_notice_per_validator_and_keeps_its_verdictCases(): iterable
    {
        yield 'array' => [['key' => 'value'], true];
        yield 'empty array' => [[], true];
        yield 'scalar' => ['not an object', false];
        yield 'null' => [null, false];
    }

    #[Test]
    #[DataProvider('provideA_bare_body_raises_one_notice_per_validator_and_keeps_its_verdictCases')]
    public function a_bare_body_raises_one_notice_per_validator_and_keeps_its_verdict(mixed $body, bool $valid): void
    {
        foreach ([1, 2] as $calls) {
            $request = self::validateRequest($body);
            $response = self::validateResponse($body);

            $this->assertCount(2, $this->captured);
            $this->assertSame([self::REQUEST_ID => $calls, self::RESPONSE_ID => $calls], Deprecations::counts());
            $this->assertSame($valid, $request->isValid(), $request->errorMessage());
            $this->assertSame($valid, $response->isValid(), $response->errorMessage());
        }

        $this->assertStringContainsString('OpenApiRequestValidator::validate()', $this->captured[0]);
        $this->assertStringContainsString('OpenApiResponseValidator::validate()', $this->captured[1]);

        // The replacement the notice names is verdict-preserving.
        $envelope = DecodedBody::fromLegacy($body);
        $this->assertSame($request->errors(), self::validateRequest($envelope)->errors());
        $this->assertSame($response->errors(), self::validateResponse($envelope)->errors());
        $this->assertSame([self::REQUEST_ID => 2, self::RESPONSE_ID => 2], Deprecations::counts());
    }

    #[Test]
    public function an_envelope_raises_no_notice(): void
    {
        foreach ([DecodedBody::absent(), DecodedBody::present(null), DecodedBody::present([]), DecodedBody::fromJsonValue([])] as $body) {
            self::validateRequest($body);
            self::validateResponse($body);
        }

        $this->assertSame([], Deprecations::counts());
    }

    #[Test]
    public function exploring_an_endpoint_raises_no_notice(): void
    {
        OpenApiEndpointExplorer::explore('contract-checks', 'POST', '/oauth/token', cases: 5, seed: 1);

        $this->assertSame([], Deprecations::counts());
    }

    private static function validateRequest(mixed $body): OpenApiValidationResult
    {
        return (new OpenApiRequestValidator())
            ->validate('body-boundaries', 'POST', '/object', [], [], $body, 'application/json');
    }

    private static function validateResponse(mixed $body): OpenApiValidationResult
    {
        return (new OpenApiResponseValidator(new StrictRequiredTracker()))
            ->validate('body-boundaries', 'POST', '/object', 200, $body, 'application/json');
    }
}
