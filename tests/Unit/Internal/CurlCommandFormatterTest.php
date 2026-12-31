<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;

use function array_fill;
use function str_contains;
use function str_repeat;
use function strlen;

final class CurlCommandFormatterTest extends TestCase
{
    #[Test]
    public function test_only_complete_reproduction_commands_fit_the_byte_budget(): void
    {
        $limit = CurlCommandFormatter::MAX_COMMAND_BYTES;
        $prefix = CurlCommandFormatter::format('POST', '/', [], '""', 'application/json');
        $body = '"' . str_repeat('x', $limit - strlen($prefix)) . '"';
        $this->assertSame($limit, strlen(CurlCommandFormatter::format('POST', '/', [], $body, 'application/json')));
        $this->assertSame(CurlCommandFormatter::OMITTED, CurlCommandFormatter::format('POST', '/', [], $body . ' ', 'application/json'));
        $this->assertSame(CurlCommandFormatter::OMITTED, CurlCommandFormatter::format('POST', '/', [], '"' . str_repeat("'", 2048) . '"', 'application/json'));
        $this->assertSame(CurlCommandFormatter::OMITTED, CurlCommandFormatter::format('POST', '/', [], '{"token":1}', 'application/json', maxBytes: 40));
        $this->assertSame(CurlCommandFormatter::OMITTED, CurlCommandFormatter::format('GET', '/' . $body, ['X-Large' => $body], null, null));
        $this->assertSame(CurlCommandFormatter::OMITTED, CurlCommandFormatter::format('GET', '/', ['X-Trace' => array_fill(0, 12, str_repeat('x', 512))], null, null));
    }

    #[Test]
    public function test_renders_method_and_quoted_uri_without_headers_or_body(): void
    {
        $command = CurlCommandFormatter::format('GET', '/v1/pets?limit=5', [], null, null);

        $this->assertSame("curl -X GET '/v1/pets?limit=5'", $command);
    }

    #[Test]
    public function test_renders_headers_including_list_values(): void
    {
        $command = CurlCommandFormatter::format(
            'GET',
            'https://api.example.test/v1/pets',
            [
                'Accept' => 'application/json',
                'X-Trace' => ['abc', 'def'],
            ],
            null,
            null,
        );

        $this->assertStringContainsString("-H 'Accept: application/json'", $command);
        $this->assertStringContainsString("-H 'X-Trace: abc'", $command);
        $this->assertStringContainsString("-H 'X-Trace: def'", $command);
    }

    #[Test]
    public function test_redact_names_replaces_the_default_list(): void
    {
        ValidationPolicyDefaults::configureRedactNames([]);

        try {
            $command = CurlCommandFormatter::format(
                'GET',
                'https://user:pw@api.example.test/v1?token=t-1',
                ['Authorization' => 'Bearer real-token', 'php-auth-pw' => 'hunter2'],
                null,
                null,
            );
        } finally {
            ValidationPolicyDefaults::reset();
        }

        $this->assertSame(
            "curl -X GET 'https://<redacted>@api.example.test/v1?token=t-1' -H 'Authorization: Bearer real-token' -H 'php-auth-pw: <redacted>'",
            $command,
        );
    }

    #[Test]
    public function test_redacts_sensitive_headers_by_default(): void
    {
        $command = CurlCommandFormatter::format(
            'GET',
            '/v1/pets',
            [
                'Authorization' => 'Bearer real-token',
                'cookie' => 'session=abc',
                'Proxy-Authorization' => 'Basic dXNlcg==',
                'X-Api-Key' => 'k-123',
                'X-Auth-Token' => 't-456',
                'Client-Secret' => 's-789',
                'php-auth-user' => 'svc',
                'php-auth-pw' => 'hunter2',
                'php-auth-digest' => 'Digest response="d-1"',
                'Accept' => 'application/json',
            ],
            null,
            null,
        );

        $this->assertStringContainsString("-H 'Authorization: <redacted>'", $command);
        $this->assertStringContainsString("-H 'cookie: <redacted>'", $command);
        $this->assertStringContainsString("-H 'Proxy-Authorization: <redacted>'", $command);
        $this->assertStringContainsString("-H 'X-Api-Key: <redacted>'", $command);
        $this->assertStringContainsString("-H 'X-Auth-Token: <redacted>'", $command);
        $this->assertStringContainsString("-H 'Client-Secret: <redacted>'", $command);
        $this->assertStringContainsString("-H 'php-auth-user: <redacted>'", $command);
        $this->assertStringContainsString("-H 'php-auth-pw: <redacted>'", $command);
        $this->assertStringContainsString("-H 'php-auth-digest: <redacted>'", $command);
        $this->assertStringContainsString("-H 'Accept: application/json'", $command);
        $this->assertFalse(str_contains($command, 'real-token'));
        $this->assertFalse(str_contains($command, 'session=abc'));
        $this->assertFalse(str_contains($command, 'hunter2'));
    }

    #[Test]
    public function test_quotes_methods_containing_shell_metacharacters(): void
    {
        $injected = CurlCommandFormatter::format('GET; id', '/v1/pets', [], null, null);
        $custom = CurlCommandFormatter::format('X-CUSTOM', '/v1/pets', [], null, null);

        $this->assertStringContainsString("curl -X 'GET; id' ", $injected);
        $this->assertFalse(str_contains($injected, 'curl -X GET; id'));
        $this->assertStringContainsString('curl -X X-CUSTOM ', $custom);
    }

    #[Test]
    public function test_redacts_sensitive_query_parameter_values(): void
    {
        $command = CurlCommandFormatter::format(
            'GET',
            'https://api.example.test/v1/pets?api_key=real-secret&access_token=tok-1&limit=5',
            [],
            null,
            null,
        );

        $this->assertStringContainsString('api_key=<redacted>', $command);
        $this->assertStringContainsString('access_token=<redacted>', $command);
        $this->assertStringContainsString('limit=5', $command);
        $this->assertFalse(str_contains($command, 'real-secret'));
        $this->assertFalse(str_contains($command, 'tok-1'));
    }

    #[Test]
    public function test_query_redaction_handles_encoded_names_and_valueless_pairs(): void
    {
        $command = CurlCommandFormatter::format(
            'GET',
            '/v1/pets?client%5Fsecret=s-1&flag&x=1',
            [],
            null,
            null,
        );

        $this->assertStringContainsString('client%5Fsecret=<redacted>', $command);
        $this->assertStringContainsString('flag', $command);
        $this->assertStringContainsString('x=1', $command);
        $this->assertFalse(str_contains($command, 's-1'));
    }

    #[Test]
    public function test_redacts_url_userinfo_including_raw_at_signs_in_the_password(): void
    {
        $plain = CurlCommandFormatter::format('GET', 'https://user:pass@host/path?x=1', [], null, null);
        $rawAt = CurlCommandFormatter::format('GET', 'https://svc:p@ss@api.example.test/v1?api_key=k-1', [], null, null);
        $networkPath = CurlCommandFormatter::format('GET', '//token@host/path', [], null, null);
        $disabled = CurlCommandFormatter::format('GET', 'https://user:pass@host/path', [], null, null, redact: false);

        $this->assertSame("curl -X GET 'https://<redacted>@host/path?x=1'", $plain);
        $this->assertSame("curl -X GET 'https://<redacted>@api.example.test/v1?api_key=<redacted>'", $rawAt);
        $this->assertSame("curl -X GET '//<redacted>@host/path'", $networkPath);
        $this->assertSame("curl -X GET 'https://user:pass@host/path'", $disabled);
    }

    #[Test]
    public function test_userinfo_redaction_leaves_at_signs_outside_the_authority_alone(): void
    {
        $command = CurlCommandFormatter::format('GET', 'https://host/users/a@b?email=c@d', [], null, null);

        $this->assertSame("curl -X GET 'https://host/users/a@b?email=c@d'", $command);
    }

    #[Test]
    public function test_redaction_can_be_disabled(): void
    {
        $command = CurlCommandFormatter::format(
            'GET',
            '/v1/pets',
            ['Authorization' => 'Bearer real-token'],
            null,
            null,
            redact: false,
        );

        $this->assertStringContainsString("-H 'Authorization: Bearer real-token'", $command);
        $this->assertFalse(str_contains($command, '<redacted>'));
    }

    #[Test]
    public function test_appends_data_for_json_content_types(): void
    {
        $plain = CurlCommandFormatter::format(
            'POST',
            '/v1/pets',
            [],
            '{"name":"Snowy"}',
            'application/json; charset=utf-8',
        );
        $vendor = CurlCommandFormatter::format(
            'POST',
            '/v1/pets',
            [],
            '{"name":"Snowy"}',
            'application/vnd.example+json',
        );

        $this->assertStringContainsString('--data \'{"name":"Snowy"}\'', $plain);
        $this->assertStringContainsString('--data \'{"name":"Snowy"}\'', $vendor);
    }

    #[Test]
    public function test_redacts_json_members_inside_lists_and_preserves_other_values(): void
    {
        $body = '[{"Password":"first","api_key":2,"token":{"items":[{"name":"inside"}]},"keep":{}},'
            . '{"pass\u0077ord":"second","amount":1.00,"id":123456789012345678901,"list":[]}]';
        $command = CurlCommandFormatter::format('POST', '/', ['content-length' => strlen($body)], $body, 'application/vnd.example+json; charset=utf-8');

        $this->assertSame(
            'curl -X POST \'/\' --data \'[{"Password":"<redacted>","api_key":"<redacted>","token":"<redacted>","keep":{}},'
                . '{"pass\u0077ord":"<redacted>","amount":1.00,"id":123456789012345678901,"list":[]}]\'',
            $command,
        );
    }

    #[Test]
    public function test_redacts_each_occurrence_of_a_configured_json_name_and_honours_opt_out(): void
    {
        $body = '{"pin":"first", "pin" : [1, 2], "note":"\"pin\":true","token":"visible"}';
        ValidationPolicyDefaults::configureRedactNames(['PIN']);

        try {
            $this->assertSame(
                'curl -X POST \'/\' --data \'{"pin":"<redacted>", "pin" : "<redacted>", "note":"\"pin\":true","token":"visible"}\'',
                CurlCommandFormatter::format('POST', '/', [], $body, 'application/json'),
            );
            $this->assertSame(
                "curl -X POST '/' --data '{$body}'",
                CurlCommandFormatter::format('POST', '/', [], $body, 'application/json', redact: false),
            );
        } finally {
            ValidationPolicyDefaults::reset();
        }
    }

    #[Test]
    public function test_omits_only_the_body_when_json_cannot_be_parsed(): void
    {
        $tooDeep = str_repeat('[', 512) . '{"password":"value"}' . str_repeat(']', 512);
        foreach (['{"password":"partial"', '{"token":"bad' . "\xff" . '"}', 'not JSON', $tooDeep] as $body) {
            $this->assertSame(
                "curl -X POST '/login' -H 'Accept: application/json'",
                CurlCommandFormatter::format('POST', '/login', ['Accept' => 'application/json', 'Content-Length' => strlen($body)], $body, 'application/json'),
            );
        }
    }

    #[Test]
    public function test_omits_data_for_non_json_body_null_body_and_empty_body(): void
    {
        $multipart = CurlCommandFormatter::format('POST', '/v1/pets', [], 'raw-bytes', 'multipart/form-data');
        $nullBody = CurlCommandFormatter::format('POST', '/v1/pets', [], null, 'application/json');
        $emptyBody = CurlCommandFormatter::format('POST', '/v1/pets', [], '', 'application/json');

        $this->assertFalse(str_contains($multipart, '--data'));
        $this->assertFalse(str_contains($nullBody, '--data'));
        $this->assertFalse(str_contains($emptyBody, '--data'));
    }

    #[Test]
    public function test_output_is_a_single_line_even_with_multiline_body(): void
    {
        $command = CurlCommandFormatter::format(
            'POST',
            '/v1/pets',
            ['X-Note' => "line1\nline2"],
            "{\n  \"name\": \"Snowy\"\n}",
            'application/json',
        );

        $this->assertFalse(str_contains($command, "\n"));
    }

    #[Test]
    public function test_scalar_header_values_are_stringified(): void
    {
        $command = CurlCommandFormatter::format(
            'GET',
            '/v1/pets',
            ['X-Count' => 3, 'X-Flag' => true, 'X-Null' => null],
            null,
            null,
        );

        $this->assertStringContainsString("-H 'X-Count: 3'", $command);
        $this->assertStringContainsString("-H 'X-Flag: 1'", $command);
        $this->assertStringContainsString("-H 'X-Null: '", $command);
    }
}
