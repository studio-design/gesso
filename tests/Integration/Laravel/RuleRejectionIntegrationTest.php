<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\PresenceVerifierInterface;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Unit\Schema\Fixture\PaymentStatus;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;

use function dirname;
use function explode;
use function fopen;
use function is_resource;
use function rewind;
use function stream_get_contents;
use function substr_count;

/**
 * Issue #743: a spec-valid request that a Laravel rule with a schema
 * equivalent rejects is reported under `laravel.rule_rejections`.
 */
class RuleRejectionIntegrationTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    use ValidatesOpenApiSchema;

    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__, 2) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        ValidationOutput::reset();
        config()->set('gesso.spec.default', 'petstore-3.0');
        config()->set('gesso.laravel.auto_assert', false);
        config()->set('gesso.laravel.auto_validate_request', true);
        $stderr = fopen('php://memory', 'w+');
        $this->assertNotFalse($stderr);
        $this->stderr = $stderr;
        Diagnostics::overrideStderrForTesting($this->stderr);
    }

    protected function tearDown(): void
    {
        Diagnostics::overrideStderrForTesting(null);
        ViolationBaselineCollector::resetCurrent();
        ValidationOutput::reset();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function a_spec_valid_body_rejected_by_a_max_rule_fails_with_the_field_and_rule(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        $this->validatingRoute(['name' => 'required|string|max:5']);

        $message = $this->failureOf(fn() => $this->postJson('/v1/pets', ['name' => 'Buddy the long']));

        $this->assertStringContainsString('POST /v1/pets is valid against the spec but was rejected by Laravel validation (spec: petstore-3.0)', $message);
        $this->assertStringContainsString('[GSO117]', $message);
        $this->assertStringContainsString('name: rejected by Laravel rule max:5', $message);
        $this->assertStringContainsString('maxLength', $message);
    }

    #[Test]
    public function a_422_caused_by_unique_is_not_reported(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        $this->takenNames();
        $this->validatingRoute(['name' => 'required|string|unique:pets,name']);

        $this->postJson('/v1/pets', ['name' => 'Buddy'])->assertStatus(422);

        $this->assertSame('', $this->stderrOutput());
    }

    #[Test]
    public function the_check_is_off_by_default(): void
    {
        $this->validatingRoute(['name' => 'max:5']);

        $this->postJson('/v1/pets', ['name' => 'Buddy the long'])->assertStatus(422);

        $this->assertSame('', $this->stderrOutput());
    }

    #[Test]
    public function warn_mode_prints_once_per_path_field_and_rule_and_passes(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'warn');
        $this->validatingRoute(['name' => 'max:5']);

        $this->postJson('/v1/pets', ['name' => 'Buddy the long'])->assertStatus(422);
        $this->postJson('/v1/pets', ['name' => 'Another long one'])->assertStatus(422);

        $output = $this->stderrOutput();
        $this->assertStringStartsWith('[Gesso] WARNING: [GSO117] POST /v1/pets (spec: petstore-3.0): name: rejected by Laravel rule max:5', $output);
        $this->assertSame(1, substr_count($output, '[GSO117]'));
    }

    #[Test]
    public function only_the_structural_rule_is_reported_in_the_json_document(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        ValidationOutput::use(ValidationOutputFormat::Json);
        $this->takenNames();
        $this->validatingRoute(['name' => 'max:5', 'tag' => 'unique:pets,tag']);

        $message = $this->failureOf(fn() => $this->postJson('/v1/pets', ['name' => 'Buddy the long', 'tag' => 'dog']));

        [, $document] = explode("\n", $message, 2);
        /** @var array{issues: list<array<string, mixed>>} $decoded */
        $decoded = self::assertMatchesPublishedSchema('validation', $document);
        $this->assertCount(1, $decoded['issues']);
        $this->assertSame('request.validation_rule', $decoded['issues'][0]['category']);
        $this->assertSame('max', $decoded['issues'][0]['keyword']);
        $this->assertSame('name', $decoded['issues'][0]['parameter']);
        $this->assertSame('GSO117', $decoded['issues'][0]['code']);
    }

    #[Test]
    public function a_request_the_spec_rejects_is_not_reported(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        config()->set('gesso.spec.default', 'request-validation-skip');
        Route::post('/exact-422', static function (Request $request): void {
            $request->validate(['name' => 'required']);
        });

        // Missing `name` violates the spec; the documented 422 skips request validation.
        $this->postJson('/exact-422', [])->assertStatus(422);

        $this->assertSame('', $this->stderrOutput());
    }

    #[Test]
    public function the_check_needs_auto_validate_request(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        config()->set('gesso.laravel.auto_validate_request', false);
        $this->validatingRoute(['name' => 'max:5']);

        $message = $this->failureOf(fn() => $this->postJson('/v1/pets', ['name' => 'Buddy the long']));

        $this->assertSame('gesso.laravel.rule_rejections needs gesso.laravel.auto_validate_request = true: the check reads the request verdict.', $message);
    }

    #[Test]
    public function a_call_without_request_validation_is_not_reported(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        $this->validatingRoute(['name' => 'max:5']);

        $this->withoutRequestValidation()->postJson('/v1/pets', ['name' => 'Buddy the long'])->assertStatus(422);

        $this->assertSame('', $this->stderrOutput());
    }

    #[Test]
    #[SkipOpenApi(reason: 'covered elsewhere')]
    public function a_call_skipped_by_the_attribute_is_not_reported(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        $this->validatingRoute(['name' => 'max:5']);

        $this->postJson('/v1/pets', ['name' => 'Buddy the long'])->assertStatus(422);

        $this->assertSame('', $this->stderrOutput());
    }

    #[Test]
    public function a_failed_validation_rethrown_as_an_http_response_is_not_seen(): void
    {
        // Known limit: a FormRequest::failedValidation() override throwing
        // HttpResponseException hides the validator.
        config()->set('gesso.laravel.rule_rejections', 'fail');
        Route::post('/v1/pets', static function (Request $request): void {
            $validator = Validator::make($request->all(), ['name' => 'max:5']);
            if ($validator->fails()) {
                throw new HttpResponseException(response()->json(['errors' => $validator->errors()], 422));
            }
        });

        $this->postJson('/v1/pets', ['name' => 'Buddy the long'])->assertStatus(422);

        $this->assertSame('', $this->stderrOutput());
    }

    #[Test]
    public function a_validation_exception_without_a_failed_rule_is_not_reported(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        Route::post('/v1/pets', static function (): void {
            throw ValidationException::withMessages(['name' => 'Already taken.']);
        });

        $this->postJson('/v1/pets', ['name' => 'Buddy'])->assertStatus(422);

        $this->assertSame('', $this->stderrOutput());
    }

    /** `Rule::requiredIf()` resolves to `required` before validation; an empty value is not a missing key. */
    #[Test]
    public function a_resolved_required_if_is_reported_with_the_keywords_for_an_empty_value(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        $this->validatingRoute(['tag' => Rule::requiredIf(static fn(): bool => true)]);

        $message = $this->failureOf(fn() => $this->postJson('/v1/pets', ['name' => 'Buddy', 'tag' => '']));

        $this->assertStringContainsString('tag: rejected by Laravel rule required, but the request is valid against the spec. Schema keywords that can express it: required, minLength, minItems, type.', $message);
    }

    #[Test]
    public function an_enum_rule_is_reported_as_enum(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        $this->validatingRoute(['tag' => Rule::enum(PaymentStatus::class)]);

        $message = $this->failureOf(fn() => $this->postJson('/v1/pets', ['name' => 'Buddy', 'tag' => 'refunded']));

        $this->assertStringContainsString('tag: rejected by Laravel rule enum, but the request is valid against the spec. Schema keywords that can express it: enum.', $message);
    }

    #[Test]
    public function an_uploaded_file_rule_is_not_reported(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        config()->set('gesso.spec.default', 'non-json-content-schema');
        Route::post('/multipart-required', static function (Request $request): void {
            $request->validate(['font_file' => 'max:1']);
        });

        $this->withHeaders(['Content-Type' => 'multipart/form-data', 'Accept' => 'application/json'])
            ->post('/multipart-required', ['font_file' => UploadedFile::fake()->create('font.ttf', 10)])
            ->assertStatus(422);

        $this->assertSame('', $this->stderrOutput());
    }

    #[Test]
    public function a_size_rule_on_a_list_of_files_is_reported(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        config()->set('gesso.spec.default', 'non-json-content-schema');
        Route::post('/multipart-file-list', static function (Request $request): void {
            $request->validate(['files' => 'array|max:1']);
        });

        $message = $this->failureOf(fn() => $this->withHeaders(['Content-Type' => 'multipart/form-data', 'Accept' => 'application/json'])
            ->post('/multipart-file-list', ['files' => [UploadedFile::fake()->create('a.txt', 1), UploadedFile::fake()->create('b.txt', 1)]]));

        $this->assertStringContainsString('files: rejected by Laravel rule max:1', $message);
    }

    #[Test]
    public function a_body_whose_decode_failure_the_baseline_demoted_is_not_checked(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        $collector = new ViolationBaselineCollector();
        ViolationBaselineCollector::setCurrent($collector);
        // The PATCH body is optional, so the demoted (absent) body passes.
        Route::patch('/v1/pets/{petId}', static function (Request $request): void {
            $request->validate(['name' => 'required']);
        });

        $this->jsonRaw('PATCH', '/v1/pets/1', '{"name":')->assertStatus(422);

        foreach ($collector->baseline()->sorted() as $entry) {
            $this->assertNotSame('request.validation_rule', $entry->category);
        }
    }

    #[Test]
    public function an_array_item_names_the_wildcard_field_and_the_real_attribute(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        ValidationOutput::use(ValidationOutputFormat::Json);
        $this->validatingRoute(['items.*.name' => 'max:3']);

        $message = $this->failureOf(fn() => $this->postJson('/v1/pets', ['name' => 'Buddy', 'items' => [['name' => 'ok'], ['name' => 'too long']]]));

        [, $document] = explode("\n", $message, 2);
        /** @var array{issues: list<array<string, mixed>>} $decoded */
        $decoded = self::assertMatchesPublishedSchema('validation', $document);
        $this->assertSame('items.*.name', $decoded['issues'][0]['parameter']);
        $this->assertStringStartsWith('items.1.name: rejected by Laravel rule max:3', (string) $decoded['issues'][0]['message']);
    }

    #[Test]
    public function a_baseline_generation_run_records_the_rejection(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        $collector = new ViolationBaselineCollector();
        ViolationBaselineCollector::setCurrent($collector);
        $this->validatingRoute(['name' => 'max:5']);

        $this->postJson('/v1/pets', ['name' => 'Buddy the long'])->assertStatus(422);

        $entries = $collector->baseline()->sorted();
        $this->assertCount(1, $entries);
        $this->assertSame('request.validation_rule', $entries[0]->category);
        $this->assertSame('/v1/pets', $entries[0]->path);
    }

    #[Test]
    public function a_streamed_response_without_an_exception_slot_passes(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'fail');
        Route::post('/v1/pets', static fn() => response()->stream(static function (): void {}, 201));

        $this->postJson('/v1/pets', ['name' => 'Buddy'])->assertStatus(201);
    }

    #[Test]
    public function an_unknown_mode_fails_loudly(): void
    {
        config()->set('gesso.laravel.rule_rejections', 'loud');
        $this->validatingRoute(['name' => 'max:5']);

        $message = $this->failureOf(fn() => $this->postJson('/v1/pets', ['name' => 'Buddy the long']));

        $this->assertSame("gesso.laravel.rule_rejections must be one of off, warn, fail, got 'loud'.", $message);
    }

    /** @param array<string, mixed> $rules */
    private function validatingRoute(array $rules): void
    {
        Route::post('/v1/pets', static function (Request $request) use ($rules) {
            $request->validate($rules);

            return response()->json(['data' => ['id' => 1, 'name' => 'Buddy']], 201);
        });
    }

    /** Every `unique` check finds a row. */
    private function takenNames(): void
    {
        $this->app['validator']->setPresenceVerifier(new class implements PresenceVerifierInterface {
            /** @param array<string, mixed> $extra */
            public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = []): int
            {
                return 1;
            }

            /**
             * @param list<mixed> $values
             * @param array<string, mixed> $extra
             */
            public function getMultiCount($collection, $column, array $values, array $extra = []): int
            {
                return 1;
            }
        });
    }

    /** @param callable(): mixed $call */
    private function failureOf(callable $call): string
    {
        try {
            $call();
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }
        $this->fail('Expected the call to fail.');
    }

    private function stderrOutput(): string
    {
        $this->assertTrue(is_resource($this->stderr));
        rewind($this->stderr);

        return (string) stream_get_contents($this->stderr);
    }
}
