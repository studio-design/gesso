<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Psr7\OpenApiPsr7Validator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\DeferredBodyPresence;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;

use function array_map;
use function array_unique;
use function array_values;
use function bin2hex;
use function count;
use function explode;
use function fclose;
use function file_get_contents;
use function fileperms;
use function fopen;
use function glob;
use function is_dir;
use function json_decode;
use function mkdir;
use function random_bytes;
use function rewind;
use function rmdir;
use function str_repeat;
use function stream_get_contents;
use function sys_get_temp_dir;
use function trim;
use function unlink;

final class TrafficRecorderTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        $this->dir = sys_get_temp_dir() . '/gesso-traffic-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700);
        TrafficRecorder::setCurrent(new TrafficRecorder($this->dir));
    }

    protected function tearDown(): void
    {
        TrafficRecorder::resetCurrent();
        ValidationPolicyDefaults::reset();
        Diagnostics::overrideStderrForTesting(null);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** The operation that declares `pin` as `format: password` cannot be read, so its name is unknown. */
    #[Test]
    public function a_document_with_a_broken_reference_is_not_recorded(): void
    {
        $result = (new OpenApiRequestValidator())->validate('refs-confined', 'POST', '/request', ['pin' => '4711'], [], DecodedBody::absent());

        $this->assertFalse($result->isValid());
        $this->assertSame([], glob($this->dir . '/*'));
    }

    #[Test]
    public function a_response_is_recorded_with_its_json_types_intact(): void
    {
        $this->respond(DecodedBody::fromJsonValue(json_decode('{"price":1.0,"meta":{},"tags":[]}', false)));
        $this->respond(DecodedBody::present([]));

        [$typed, $legacy] = $this->lines();
        $this->assertStringContainsString('"value":{"price":1.0,"meta":{},"tags":[]}', $typed['raw']);
        $this->assertSame(['v' => 1, 'kind' => 'response', 'spec' => 'traffic-recorder', 'method' => 'GET', 'path' => '/items', 'status' => 200, 'content_type' => 'application/json', 'headers' => ['x-trace' => ['t1']]], self::without($typed['record'], 'body'));
        $this->assertTrue($typed['record']['body']['json_types']);
        $this->assertFalse($legacy['record']['body']['json_types']);
        $this->assertSame(0o600, fileperms($this->files()[0]) & 0o777);
    }

    #[Test]
    public function the_same_exchange_is_recorded_once(): void
    {
        $this->respond(DecodedBody::fromJsonValue(json_decode('{"a":1}', false)));
        $this->respond(DecodedBody::fromJsonValue(json_decode('{"a":1}', false)));

        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function a_body_over_the_record_limit_is_left_out(): void
    {
        $this->respond(DecodedBody::fromJsonValue(str_repeat('x', TrafficRecorder::MAX_RECORD_BYTES)));

        [$line] = $this->lines();
        $this->assertSame(['present' => true, 'omitted' => 'too_large'], $line['record']['body']);
        $this->assertTrue($line['record']['truncated']);
    }

    #[Test]
    public function a_body_of_a_media_type_without_a_json_value_is_left_out(): void
    {
        $this->request(['content-type' => ['multipart/form-data; boundary=x']], [], DecodedBody::present(null), 'multipart/form-data; boundary=x');

        [$line] = $this->lines();
        $this->assertSame(['present' => true, 'omitted' => 'media_type'], $line['record']['body']);
    }

    #[Test]
    public function credentials_never_reach_the_file(): void
    {
        $this->request(
            ['authorization' => ['Bearer abcSECRET1'], 'cookie' => ['sid=cookieSECRET2'], 'x-api-key' => ['keySECRET3']],
            ['sid' => 'cookieSECRET2', 'theme' => 'darkSECRET4'],
            DecodedBody::fromJsonValue(json_decode('{"user":"alice","password":"pwSECRET5","nested":[{"token":"tokSECRET6"}],"passphrase":"ppSECRET7"}', false)),
            'application/json',
            query: ['q' => 'shoes', 'api_key' => 'qSECRET8', 'pin' => 'pinSECRET9'],
            rawQuery: 'q=shoes&api_key=qSECRET8&pin=pinSECRET9',
        );

        $raw = $this->raw();
        foreach (['abcSECRET1', 'cookieSECRET2', 'keySECRET3', 'darkSECRET4', 'pwSECRET5', 'tokSECRET6', 'ppSECRET7', 'qSECRET8', 'pinSECRET9'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, $secret);
        }
        [$line] = $this->lines();
        $record = $line['record'];
        $this->assertSame(['Bearer <redacted>'], $record['headers']['authorization']);
        $this->assertSame(['sid' => '<redacted>', 'theme' => '<redacted>'], $record['cookies']);
        $this->assertSame('alice', $record['body']['value']['user']);
        $this->assertSame('q=shoes&api_key=<redacted>&pin=<redacted>', $record['raw_query']);
        $this->assertSame('shoes', $record['query']['q']);
    }

    #[Test]
    public function an_empty_redact_list_does_not_turn_off_redaction_in_the_record(): void
    {
        ValidationPolicyDefaults::configureRedactNames([]);

        $this->request(
            ['authorization' => ['Basic dXNlcjpwwSECRET1']],
            [],
            DecodedBody::fromJsonValue(json_decode('{"password":"pwSECRET2"}', false)),
            'application/json',
        );

        $raw = $this->raw();
        $this->assertStringNotContainsString('SECRET1', $raw);
        $this->assertStringNotContainsString('pwSECRET2', $raw);
        $this->assertStringContainsString('"Basic <redacted>"', $raw);
    }

    #[Test]
    public function an_unwritable_directory_warns_once_and_validation_carries_on(): void
    {
        $stderr = fopen('php://memory', 'w+');
        $this->assertNotFalse($stderr);
        Diagnostics::overrideStderrForTesting($stderr);
        TrafficRecorder::setCurrent(new TrafficRecorder($this->dir . '/missing'));

        $first = $this->respond(DecodedBody::fromJsonValue(1));
        $second = $this->respond(DecodedBody::fromJsonValue(2));

        $this->assertTrue($first->isValid());
        $this->assertTrue($second->isValid());
        rewind($stderr);
        $output = (string) stream_get_contents($stderr);
        fclose($stderr);
        $this->assertSame(1, count(explode('traffic recording stopped', $output)) - 1, $output);
    }

    #[Test]
    public function webhooks_and_undecodable_bodies_are_not_recorded(): void
    {
        (new OpenApiResponseValidator())->validate('webhooks-callbacks-3.1', 'POST', '/', 200, DecodedBody::absent(), target: OpenApiPathItem::webhook('newPet'));
        (new OpenApiPsr7Validator('traffic-recorder'))->validateResponse(
            new Request('GET', '/items'),
            new Response(200, ['Content-Type' => 'application/json'], '{not json'),
        );
        $this->assertSame([], $this->files());

        (new OpenApiPsr7Validator('traffic-recorder'))->validateResponse(
            new Request('GET', '/items'),
            new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
        );
        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function credentials_in_a_raw_form_body_never_reach_the_file(): void
    {
        $psr7 = new OpenApiPsr7Validator('traffic-recorder');
        $form = ['Content-Type' => 'application/x-www-form-urlencoded'];
        $psr7->validateRequest(new Request('POST', '/login', $form, 'user=alice&password=pwSECRET1'));
        $psr7->validateResponse(new Request('GET', '/items'), new Response(200, $form, 'ok=1&access_token=tokSECRET2'));

        $raw = $this->raw();
        $this->assertStringNotContainsString('pwSECRET1', $raw);
        $this->assertStringNotContainsString('tokSECRET2', $raw);
        $this->assertStringContainsString('"value":"user=alice&password=<redacted>"', $raw);
        $this->assertStringContainsString('"value":"ok=1&access_token=<redacted>"', $raw);
    }

    #[Test]
    public function credentials_in_path_parameters_never_reach_the_file(): void
    {
        foreach (['/reset/tokSECRET1', '/vault/codeSECRET2/items/42'] as $path) {
            (new OpenApiRequestValidator())->validate('traffic-recorder', 'GET', $path, [], [], DecodedBody::absent());
            (new OpenApiResponseValidator())->validate('traffic-recorder', 'GET', $path, 200, DecodedBody::fromJsonValue(1), 'application/json');
        }

        $raw = $this->raw();
        $this->assertStringNotContainsString('tokSECRET1', $raw);
        $this->assertStringNotContainsString('codeSECRET2', $raw);
        $paths = array_map(static fn(array $line): string => $line['record']['path'], $this->lines());
        $this->assertSame(['/reset/<redacted>', '/vault/<redacted>/items/42'], array_values(array_unique($paths)));
    }

    #[Test]
    public function path_parameters_line_up_after_the_matcher_trims_trailing_slashes(): void
    {
        (new OpenApiRequestValidator())->validate('traffic-recorder', 'GET', '/reset/tokSECRET1//', [], [], DecodedBody::absent());
        (new OpenApiRequestValidator())->validate('traffic-recorder', 'GET', '/slash/tokSECRET2', [], [], DecodedBody::absent());

        $raw = $this->raw();
        $this->assertStringNotContainsString('tokSECRET1', $raw);
        $this->assertStringNotContainsString('tokSECRET2', $raw);
        $paths = array_map(static fn(array $line): string => $line['record']['path'], $this->lines());
        $this->assertSame(['/reset/<redacted>//', '/slash/<redacted>'], $paths);
    }

    #[Test]
    public function credentials_in_deep_object_query_parameters_never_reach_the_file(): void
    {
        (new OpenApiPsr7Validator('traffic-recorder'))->validateRequest(
            new Request('POST', '/login?user%5Bpin%5D=pinSECRET1&user[name]=bob&filter[api_key]=keySECRET2'),
        );

        $raw = $this->raw();
        $this->assertStringNotContainsString('pinSECRET1', $raw);
        $this->assertStringNotContainsString('keySECRET2', $raw);
        $this->assertStringContainsString('bob', $raw);
    }

    #[Test]
    public function an_opaque_body_is_recorded_as_present_or_unknown_not_absent(): void
    {
        $psr7 = new OpenApiPsr7Validator('traffic-recorder');
        $text = ['Content-Type' => 'text/plain'];
        $psr7->validateRequest(new Request('POST', '/login', $text, 'hello'));
        $psr7->validateResponse(new Request('GET', '/items'), new Response(200, $text, 'hi'));
        TrafficRecorder::current()?->request('traffic-recorder', 'POST', '/login', [], null, [], [], 'text/plain', null, DecodedBody::absent(), null, new DeferredBodyPresence(static fn(): bool => throw new RuntimeException('unreadable')));

        $bodies = array_map(static fn(array $line): mixed => $line['record']['body'], $this->lines());
        $this->assertSame([
            ['present' => true, 'omitted' => 'media_type'],
            ['present' => true, 'omitted' => 'media_type'],
            ['present' => null, 'omitted' => 'presence_unknown'],
        ], $bodies);
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private static function without(array $record, string $key): array
    {
        unset($record[$key]);

        return $record;
    }

    private function respond(DecodedBody $body): OpenApiValidationResult
    {
        return (new OpenApiResponseValidator())->validate('traffic-recorder', 'GET', '/items', 200, $body, 'application/json', ['x-trace' => ['t1']]);
    }

    /**
     * @param array<string, list<string>> $headers
     * @param array<string, string> $cookies
     * @param array<string, string> $query
     */
    private function request(array $headers, array $cookies, DecodedBody $body, string $contentType, array $query = [], ?string $rawQuery = null): void
    {
        (new OpenApiRequestValidator())->validate('traffic-recorder', 'POST', '/login', $query, $headers, $body, $contentType, $cookies, 200, $rawQuery);
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob($this->dir . '/traffic-*.jsonl') ?: [];
    }

    private function raw(): string
    {
        $files = $this->files();
        $this->assertCount(1, $files);

        return (string) file_get_contents($files[0]);
    }

    /** @return list<array{raw: string, record: array<string, mixed>}> */
    private function lines(): array
    {
        return array_map(
            static fn(string $line): array => ['raw' => $line, 'record' => json_decode($line, true, flags: JSON_THROW_ON_ERROR)],
            explode("\n", trim($this->raw())),
        );
    }
}
