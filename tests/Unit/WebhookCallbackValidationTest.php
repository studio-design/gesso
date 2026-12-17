<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredSchemaWalker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_map;
use function implode;

class WebhookCallbackValidationTest extends TestCase
{
    private const SPEC = 'webhooks-callbacks-3.1';
    private const VALID_HEADERS = ['X-Signature' => 'sha256=abc', 'X-Api-Key' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function a_valid_webhook_request_passes_and_reports_the_address(): void
    {
        $result = $this->validateNewPet(self::VALID_HEADERS, ['id' => 1, 'name' => 'Rex']);

        $this->assertTrue($result->isValid(), implode("\n", $result->errors()));
        $this->assertSame('#/webhooks/newPet', $result->matchedPath());
    }

    #[Test]
    public function the_webhook_body_header_and_security_are_enforced(): void
    {
        $result = $this->validateNewPet(['X-Signature' => 'md5=abc'], ['id' => 'one']);

        $this->assertFalse($result->isValid());
        $categories = array_map(static fn($issue): string => $issue->category, $result->issues());
        $this->assertContains('request.body', $categories);
        $this->assertContains('request.parameter.header', $categories);
        $this->assertContains('request.security', $categories);
        foreach ($result->issues() as $issue) {
            $this->assertSame('#/webhooks/newPet', $issue->path);
        }
    }

    #[Test]
    public function a_webhook_named_like_an_opaque_keyword_resolves_its_ref(): void
    {
        $validator = new OpenApiRequestValidator();
        $target = OpenApiPathItem::webhook('default');

        $this->assertTrue($validator->validate(self::SPEC, 'POST', '/', [], [], DecodedBody::present(['id' => 1, 'name' => 'a']), 'application/json', target: $target)->isValid());
        $this->assertFalse($validator->validate(self::SPEC, 'POST', '/', [], [], DecodedBody::present(['id' => 1]), 'application/json', target: $target)->isValid());
    }

    #[Test]
    public function a_path_parameter_under_a_webhook_fails_at_runtime(): void
    {
        $result = (new OpenApiRequestValidator())->validate(self::SPEC, 'POST', '/x', [], [], DecodedBody::absent(), target: OpenApiPathItem::webhook('withPathParameter'));

        $this->assertFalse($result->isValid());
        $this->assertSame('request.parameter.path', $result->issues()[0]->category);
    }

    #[Test]
    public function a_callback_request_and_response_validate_against_the_callback_operation(): void
    {
        $target = OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');
        $request = new OpenApiRequestValidator();
        $response = new OpenApiResponseValidator(new StrictRequiredTracker());

        $this->assertTrue($request->validate(self::SPEC, 'POST', '/hook', [], [], DecodedBody::present(['value' => 1.5]), 'application/json', target: $target)->isValid());
        $this->assertFalse($request->validate(self::SPEC, 'POST', '/hook', [], [], DecodedBody::present(['value' => 'x']), 'application/json', target: $target)->isValid());
        $this->assertTrue($response->validate(self::SPEC, 'POST', '/hook', 200, DecodedBody::present(['ack' => true]), 'application/json', [], $target)->isValid());
        $failed = $response->validate(self::SPEC, 'POST', '/hook', 200, DecodedBody::present(['ack' => 'yes']), 'application/json', [], $target);
        $this->assertFalse($failed->isValid());
        $this->assertSame($target->address(), $failed->matchedPath());
    }

    #[Test]
    public function a_webhook_response_header_and_default_status_are_enforced(): void
    {
        $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
        $target = OpenApiPathItem::webhook('newPet');

        $this->assertFalse($validator->validate(self::SPEC, 'POST', '/', 200, DecodedBody::present(['received' => true]), 'application/json', [], $target)->isValid());
        $this->assertTrue($validator->validate(self::SPEC, 'POST', '/', 200, DecodedBody::present(['received' => true]), 'application/json', ['X-Ack' => '1'], $target)->isValid());
        $error = $validator->validate(self::SPEC, 'POST', '/', 400, DecodedBody::present(['nope' => 1]), 'application/json', [], $target);
        $this->assertFalse($error->isValid());
        $this->assertSame('default', $error->matchedStatusCode());
    }

    #[Test]
    public function without_a_target_a_webhook_is_not_reached_by_request_path(): void
    {
        $result = (new OpenApiRequestValidator())->validate(self::SPEC, 'POST', '/webhooks/newPet', [], [], DecodedBody::absent());

        $this->assertFalse($result->isValid());
        $this->assertNull($result->matchedPath());
        $this->assertSame('request.path_match', $result->issues()[0]->category);
    }

    #[Test]
    public function observations_are_recorded_under_the_address(): void
    {
        $this->validateNewPet(self::VALID_HEADERS, ['id' => 1, 'name' => 'Rex']);

        $this->assertTrue(OpenApiCoverageTracker::current()->hasAnyCoverageOn(self::SPEC));
    }

    #[Test]
    public function strict_required_resolves_a_webhook_response_schema(): void
    {
        $spec = OpenApiSpecLoader::load(self::SPEC);

        $schema = StrictRequiredSchemaWalker::resolveResponseSchema($spec, 'POST', '#/webhooks/newPet', '200', 'application/json');

        $this->assertNotNull($schema);
        $this->assertSame(['received'], $schema['required']);
        $this->assertNull(StrictRequiredSchemaWalker::resolveResponseSchema($spec, 'POST', '#/webhooks/nope', '200', 'application/json'));
    }

    /**
     * @param array<string, string> $headers
     */
    private function validateNewPet(array $headers, mixed $body): OpenApiValidationResult
    {
        return (new OpenApiRequestValidator())->validate(
            self::SPEC,
            'POST',
            '/my/receiver',
            [],
            $headers,
            DecodedBody::present($body),
            'application/json',
            target: OpenApiPathItem::webhook('newPet'),
        );
    }
}
