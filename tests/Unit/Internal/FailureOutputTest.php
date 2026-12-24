<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\AgentEnvironment;
use Studio\Gesso\Internal\FailureOutput;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;
use Studio\Gesso\ValidationIssue;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use ValueError;

use function explode;
use function json_decode;
use function putenv;

class FailureOutputTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        LegacyIdentity::resetEnvForTesting('GESSO_VALIDATION_FORMAT');
        ValidationOutput::reset();
    }

    protected function tearDown(): void
    {
        LegacyIdentity::resetEnvForTesting('GESSO_VALIDATION_FORMAT');
        ValidationOutput::reset();
        ValidationPolicyDefaults::configure();
        AgentEnvironment::assume(false);

        parent::tearDown();
    }

    #[Test]
    public function text_mode_leads_each_issue_line_with_its_failure_code(): void
    {
        $message = FailureOutput::compose(
            'OpenAPI request validation failed for POST /v1/pets (spec: front)',
            self::failureResult(),
            static fn(): string => "curl -X POST 'http://localhost/v1/pets'",
        );

        $this->assertSame(
            "OpenAPI request validation failed for POST /v1/pets (spec: front):\n"
            . "[GSO112] [/name] The data (integer) must match the type: string\n"
            . "Reproduce: curl -X POST 'http://localhost/v1/pets'",
            $message,
        );
    }

    #[Test]
    public function json_mode_emits_the_header_line_followed_by_the_rendered_document(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);

        $message = FailureOutput::compose(
            'OpenAPI request validation failed for POST /v1/pets (spec: front)',
            self::failureResult(),
            static fn(): string => "curl -X POST 'http://localhost/v1/pets'",
        );

        [$header, $document] = explode("\n", $message, 2);

        $this->assertSame('OpenAPI request validation failed for POST /v1/pets (spec: front):', $header);
        $this->assertStringStartsWith('{', $document);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($document, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $decoded['schema_version']);
        $this->assertSame('failure', $decoded['outcome']);
        $this->assertSame("curl -X POST 'http://localhost/v1/pets'", $decoded['reproduce_command']);
        $this->assertSame('request.body', $decoded['issues'][0]['category']);
        $this->assertSame('/name', $decoded['issues'][0]['instance_path']);
    }

    #[Test]
    public function json_mode_follows_the_environment_variable(): void
    {
        putenv('GESSO_VALIDATION_FORMAT=json');

        $message = FailureOutput::compose(
            'OpenAPI request validation failed for POST /v1/pets (spec: front)',
            self::failureResult(),
            static fn(): string => 'curl',
        );

        $this->assertStringContainsString('"schema_version": 1', $message);
    }

    #[Test]
    public function agent_mode_leads_each_issue_line_with_code_location_and_reason(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Agent);

        $message = FailureOutput::compose(
            'OpenAPI response validation failed for GET /v1/pets (spec: front)',
            OpenApiValidationResult::failure(
                ["[/0/name] The data (integer)\nmust match the type: string"],
                '/v1/pets',
                issues: [
                    new ValidationIssue(
                        'response.body',
                        "[/0/name] The data (integer)\nmust match the type: string",
                        instancePath: '/0/name',
                        keyword: 'type',
                        method: 'GET',
                        path: '/v1/pets',
                        statusCode: '200',
                        contentType: 'application/json',
                        schemaPointer: '/items/properties/name/type',
                        actual: '1',
                        expected: '"string"',
                    ),
                ],
            ),
            static fn(): string => "curl -X GET 'http://localhost/v1/pets'",
        );

        $this->assertSame(
            '[GSO212] [/0/name] The data (integer) must match the type: string '
            . '| response GET /v1/pets 200 application/json schema=/items/properties/name/type actual=1 expected="string"' . "\n"
            . "Context: OpenAPI response validation failed for GET /v1/pets (spec: front)\n"
            . "Reproduce: curl -X GET 'http://localhost/v1/pets'\n"
            . 'Explain: vendor/bin/gesso explain GSO212',
            $message,
        );
    }

    #[Test]
    public function agent_mode_names_the_side_of_an_exchange_after_the_reason(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Agent);

        $message = FailureOutput::composeExchange(
            'OpenAPI PSR-7 exchange validation failed for POST /v1/pets (spec: front)',
            ['request' => self::failureResult(), 'response' => OpenApiValidationResult::success('/v1/pets')],
            static fn(): string => 'curl',
        );

        $this->assertSame(
            "[GSO112] [/name] The data (integer) must match the type: string | request POST /v1/pets application/json\n"
            . "Context: OpenAPI PSR-7 exchange validation failed for POST /v1/pets (spec: front)\n"
            . "Reproduce: curl\n"
            . 'Explain: vendor/bin/gesso explain GSO112',
            $message,
        );
    }

    #[Test]
    public function agent_mode_labels_the_omitted_lines_of_each_exchange_side(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Agent);
        ValidationPolicyDefaults::configure(maxErrors: 1);

        $message = FailureOutput::composeExchange(
            'Header',
            ['request' => self::manyIssues(3), 'response' => self::manyIssues(2, truncated: true)],
            static fn(): string => 'curl',
        );

        $this->assertSame(
            "[GSO112] [/a0] bad | request\n[request] ... 2 more\n"
            . "[GSO112] [/a0] bad | request\n[response] ... 1 more, possibly others (raise validation.max_errors to see all)\n"
            . "Context: Header\nReproduce: curl\nExplain: vendor/bin/gesso explain GSO112",
            $message,
        );
    }

    #[Test]
    public function agent_mode_explains_the_first_code_and_lists_the_others_once(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Agent);

        $issues = [
            new ValidationIssue('response.body', 'a', keyword: 'type'),
            new ValidationIssue('response.body', 'b', keyword: 'required'),
            new ValidationIssue('response.body', 'c', keyword: 'type'),
            new ValidationIssue('response.body', 'd', keyword: 'additionalProperties'),
        ];
        $message = FailureOutput::compose(
            'Header',
            OpenApiValidationResult::failure(['a', 'b', 'c', 'd'], '/v1/pets', issues: $issues),
            static fn(): string => 'curl',
        );

        $this->assertStringEndsWith("\nExplain: vendor/bin/gesso explain GSO212\nOther codes: GSO211, GSO213", $message);
    }

    #[Test]
    public function json_mode_is_one_line_under_an_agent_and_keeps_every_value(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);
        $compose = static fn(): string => FailureOutput::compose('Header', self::failureResult(), static fn(): string => "curl 'http://localhost/é'");

        $pretty = explode("\n", $compose(), 2)[1];
        AgentEnvironment::assume(true);
        $lines = explode("\n", $compose());

        $this->assertCount(3, $lines);
        $this->assertSame(['Header:', ''], [$lines[0], $lines[2]]);
        $this->assertSame(json_decode($pretty, true, flags: JSON_THROW_ON_ERROR), json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('http://localhost/é', $lines[1]);
    }

    #[Test]
    public function an_exchange_in_json_mode_is_one_line_per_failing_side_under_an_agent(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);
        AgentEnvironment::assume(true);

        $lines = explode("\n", FailureOutput::composeExchange(
            'Header',
            ['request' => self::manyIssues(1), 'response' => self::manyIssues(2)],
            static fn(): string => 'curl',
        ));

        $this->assertCount(6, $lines);
        $this->assertSame(['Header:', '[request]', '[response]', ''], [$lines[0], $lines[1], $lines[3], $lines[5]]);
        $this->assertCount(1, json_decode($lines[2], true, flags: JSON_THROW_ON_ERROR)['issues']);
        $this->assertCount(2, json_decode($lines[4], true, flags: JSON_THROW_ON_ERROR)['issues']);
    }

    #[Test]
    public function text_mode_renders_every_issue_the_validator_returned(): void
    {
        ValidationPolicyDefaults::configure(maxErrors: 2);

        $message = FailureOutput::compose('Header', self::manyIssues(3), static fn(): string => 'curl');

        $this->assertSame(
            "Header:\n[GSO112] [/a0] bad\n[GSO112] [/a1] bad\n[GSO112] [/a2] bad\nReproduce: curl",
            $message,
        );
    }

    #[Test]
    public function agent_mode_reports_how_many_issues_exceed_max_errors(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Agent);
        ValidationPolicyDefaults::configure(maxErrors: 1);

        $lines = explode("\n", FailureOutput::compose('Header', self::manyIssues(3), static fn(): string => 'curl'));

        $this->assertSame('... 2 more', $lines[1]);
        $this->assertCount(5, $lines);
    }

    #[Test]
    public function text_mode_marks_a_result_the_validator_may_have_cut(): void
    {
        $message = FailureOutput::compose('Header', self::manyIssues(2, truncated: true), static fn(): string => 'curl');

        $this->assertSame(
            "Header:\n[GSO112] [/a0] bad\n[GSO112] [/a1] bad\n... possibly more (raise validation.max_errors to see all)\nReproduce: curl",
            $message,
        );
    }

    #[Test]
    public function agent_mode_adds_the_possible_cut_to_the_hidden_lines(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Agent);
        ValidationPolicyDefaults::configure(maxErrors: 1);

        $lines = explode("\n", FailureOutput::compose('Header', self::manyIssues(3, truncated: true), static fn(): string => 'curl'));

        $this->assertSame('... 2 more, possibly others (raise validation.max_errors to see all)', $lines[1]);
    }

    #[Test]
    public function json_mode_carries_the_truncated_flag(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);

        $decode = static function (OpenApiValidationResult $result): mixed {
            /** @var array{truncated: bool} $document */
            $document = json_decode(explode("\n", FailureOutput::compose('Header', $result, static fn(): string => 'curl'), 2)[1], true, flags: JSON_THROW_ON_ERROR);

            return $document['truncated'];
        };

        $this->assertTrue($decode(self::manyIssues(2, truncated: true)));
        $this->assertFalse($decode(self::manyIssues(2)));
    }

    #[Test]
    public function a_failed_reproduction_preserves_the_issue_and_truncation_state(): void
    {
        $build = static fn(): string => throw new ValueError('cannot quote');
        $result = self::manyIssues(1, truncated: true);
        ValidationOutput::use(ValidationOutputFormat::Json);
        $message = FailureOutput::compose('Header', $result, $build);
        $document = json_decode(explode("\n", $message, 2)[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($document['truncated']);
        $this->assertSame('GSO112', $document['issues'][0]['code']);
        $this->assertNull($document['reproduce_command']);

        ValidationOutput::use(ValidationOutputFormat::Agent);
        $message = FailureOutput::composeExchange('Header', ['request' => $result], $build);
        $this->assertStringContainsString('[GSO112] [/a0] bad | request', $message);
        $this->assertStringContainsString('Reproduce: [omitted', $message);
        $this->assertStringContainsString('Explain: vendor/bin/gesso explain GSO112', $message);
    }

    #[Test]
    public function max_errors_zero_renders_every_issue(): void
    {
        ValidationPolicyDefaults::configure(maxErrors: 0);

        $message = FailureOutput::compose('Header', self::manyIssues(25), static fn(): string => 'curl');

        $this->assertCount(27, explode("\n", $message));
    }

    private static function manyIssues(int $count, bool $truncated = false): OpenApiValidationResult
    {
        $errors = [];
        $issues = [];
        for ($i = 0; $i < $count; $i++) {
            $errors[] = "[/a{$i}] bad";
            $issues[] = new ValidationIssue('request.body', "[/a{$i}] bad", instancePath: "/a{$i}", keyword: 'type');
        }

        return OpenApiValidationResult::failure($errors, '/v1/pets', issues: $issues, truncated: $truncated);
    }

    private static function failureResult(): OpenApiValidationResult
    {
        return OpenApiValidationResult::failure(
            ['[/name] The data (integer) must match the type: string'],
            '/v1/pets',
            matchedContentType: 'application/json',
            issues: [
                new ValidationIssue(
                    'request.body',
                    '[/name] The data (integer) must match the type: string',
                    instancePath: '/name',
                    keyword: 'type',
                    method: 'POST',
                    path: '/v1/pets',
                    contentType: 'application/json',
                ),
            ],
        );
    }
}
