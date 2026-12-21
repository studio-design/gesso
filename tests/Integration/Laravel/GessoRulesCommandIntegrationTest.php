<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;

use function array_map;
use function auth;
use function dirname;
use function request;

final class GessoRulesCommandIntegrationTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        config()->set('gesso.spec.default', 'rule-parity');
        config()->set('gesso.spec.base_path', dirname(__DIR__, 2) . '/fixtures/specs');
        config()->set('gesso.spec.strip_prefixes', ['/api']);
        config()->set('gesso.spec.names', []);
        config()->set('gesso.laravel.route_parity.excluded_route_names', []);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{class-string<FormRequest>, string, ?string}> */
    public static function provideRules_that_cannot_be_read_statically_are_refusedCases(): iterable
    {
        yield 'input' => [ReadsInputRequest::class, 'rules_depend_on_request', '$this->input()'];
        yield 'magic property' => [ReadsPropertyRequest::class, 'rules_depend_on_request', '$this->kind'];
        yield 'request helper' => [ReadsHelperRequest::class, 'rules_depend_on_request', 'request()'];
        yield 'injected request' => [InjectedRequest::class, 'rules_depend_on_request', 'rules($request)'];
        yield 'through a method' => [ReadsThroughMethodRequest::class, 'rules_read_route', '$this->route()'];
        yield 'framework method through the parent' => [ReadsParentInputRequest::class, 'rules_depend_on_request', 'parent::input()'];
        yield 'framework method through self' => [ReadsSelfRouteRequest::class, 'rules_read_route', 'self::route()'];
        yield 'through the parent' => [ReadsThroughParentRequest::class, 'rules_depend_on_request', '$this->input()'];
        yield 'user' => [ReadsUserRequest::class, 'rules_read_user', '$this->user()'];
        yield 'auth helper' => [ReadsAuthRequest::class, 'rules_read_user', 'auth()'];
        yield 'hook' => [HookRequest::class, 'has_validation_hook', 'prepareForValidation()'];
        yield 'after' => [AfterRequest::class, 'has_validation_hook', 'after()'];
        yield 'throws' => [ThrowingRequest::class, 'rules_threw', 'RuntimeException: no database'];
        yield 'constructor' => [ConstructorRequest::class, 'form_request_not_instantiable', null];
        yield 'no rules' => [NoRulesRequest::class, 'no_rules', null];
    }

    #[Test]
    public function matching_rules_pass(): void
    {
        Route::post('/api/match', static fn(MatchingRequest $request): string => 'ok');

        $document = $this->rulesJson(0);

        $this->assertSame(['operations' => 1, 'compared' => 1, 'mismatches' => 0, 'new' => 0, 'baselined' => 0, 'stale_baseline' => 0, 'unanalysed' => 0], $document['summary']);
    }

    #[Test]
    public function a_body_mismatch_names_the_operation_the_field_and_both_sides(): void
    {
        Route::post('/api/articles', [ArticleController::class, 'store']);

        $document = $this->rulesJson(1);

        $this->assertSame([
            ['body', 'title', 'max', 'max:255', 'maxLength: 100', 'different'],
            // The spec allows null, the rule rejects it.
            ['body', 'summary', 'nullable', 'not nullable', 'nullable', 'rule_stricter'],
            // Only the spec restricts the values.
            ['body', 'status', 'enum', null, 'enum: [draft, published]', 'spec_stricter'],
            ['body', 'views', 'presence', 'optional', 'required', 'spec_stricter'],
            ['body', 'views', 'min', null, 'minimum: 0', 'spec_stricter'],
            ['body', 'tags.*.name', 'max', 'max:30', 'maxLength: 20', 'different'],
            ['body', 'slug', 'field', 'slug', null, 'different'],
        ], self::rows($document));
        $this->assertSame('articles.create', $document['mismatches'][0]['operation_id']);
        $this->assertSame(StoreArticleRequest::class, $document['mismatches'][0]['form_request']);
        $this->assertSame([
            ['views', 'integer', 'coercing_type'],
            ['email', 'unique:users', 'database'],
            ['legacy', 'prohibited', 'not_compared'],
        ], array_map(static fn(array $u): array => [$u['field'], $u['rule'], $u['reason']], $document['unanalysed']));
    }

    #[Test]
    public function a_get_request_is_compared_with_its_query_parameters(): void
    {
        Route::get('/api/articles', static fn(ListArticlesRequest $request): string => 'ok');

        $this->assertSame([
            ['query', 'q', 'max', 'max:20', 'maxLength: 50', 'different'],
            ['query', 'filter.status', 'enum', 'in:draft', 'enum: [draft, published]', 'different'],
            ['query', 'per_page', 'field', 'per_page', null, 'different'],
        ], self::rows($this->rulesJson(1)));
    }

    #[Test]
    public function operations_that_cannot_be_compared_are_listed(): void
    {
        Route::put('/api/articles/{article}', static fn(MatchingRequest $request): string => 'ok');
        Route::patch('/api/articles/{article}', static fn(Request $request): string => 'ok');
        // Neither side describes any input.
        Route::delete('/api/articles/{article}', static fn(): string => 'ok');
        Route::post('/api/match', static fn(MatchingRequest $a, ListArticlesRequest $b): string => 'ok');
        Route::post('/api/articles', [ArticleController::class, 'absent']);

        $document = $this->rulesJson(0);

        $this->assertSame([
            ['PUT', 'no_comparable_request_schema'],
            ['PATCH', 'no_form_request'],
            ['POST', 'multiple_form_requests'],
            ['POST', 'action_not_reflectable'],
        ], array_map(static fn(array $u): array => [$u['method'], $u['reason']], $document['unanalysed']));
        $this->assertSame(5, $document['summary']['operations']);
        $this->assertSame(0, $document['summary']['compared']);
    }

    /** @param class-string<FormRequest> $formRequest */
    #[Test]
    #[DataProvider('provideRules_that_cannot_be_read_statically_are_refusedCases')]
    public function rules_that_cannot_be_read_statically_are_refused(string $formRequest, string $reason, ?string $detail): void
    {
        eval('namespace ' . __NAMESPACE__ . '; \Illuminate\Support\Facades\Route::post("/api/match", static fn(\\' . $formRequest . ' $request): string => "ok");');

        $document = $this->rulesJson(0);

        $this->assertCount(1, $document['unanalysed']);
        $entry = $document['unanalysed'][0];
        $this->assertSame([$formRequest, $reason, $detail], [$entry['form_request'], $entry['reason'], $entry['detail'] ?? null]);
    }

    #[Test]
    public function input_the_spec_does_not_describe_readably_is_not_called_undeclared(): void
    {
        config()->set('gesso.spec.default', 'rule-parity-unreadable');
        Route::post('/api/querystring', static fn(MatchingRequest $request): string => 'ok');
        Route::get('/api/malformed', static fn(MatchingRequest $request): string => 'ok');
        Route::post('/api/union', static fn(MatchingRequest $request): string => 'ok');

        $document = $this->rulesJson(0);

        $this->assertSame([
            ['/querystring', 'name', 'no_comparable_request_schema'],
            ['/malformed', null, 'malformed_parameter'],
            ['/malformed', 'name', 'no_comparable_request_schema'],
            ['/union', 'name', 'schema_disjunction'],
        ], array_map(static fn(array $u): array => [$u['openapi_path'], $u['field'] ?? null, $u['reason']], $document['unanalysed']));
        $this->assertStringContainsString('query.name', $document['unanalysed'][1]['detail']);
        $this->assertSame(0, $document['summary']['compared']);
    }

    #[Test]
    public function console_markup_in_a_rule_survives_both_formats(): void
    {
        Route::post('/api/match', static fn(MarkupRequest $request): string => 'ok');

        $this->assertSame('regex:/<info>a<\\/info>/', $this->rulesJson(0)['unanalysed'][0]['rule']);
        Artisan::call('gesso:rules');
        $this->assertStringContainsString('regex:/<info>a<\\/info>/', Artisan::output());
    }

    #[Test]
    public function text_output_and_filters(): void
    {
        Route::post('/api/articles', [ArticleController::class, 'store'])->name('articles.store');

        $this->assertSame(1, Artisan::call('gesso:rules'));
        $output = Artisan::output();
        $this->assertStringContainsString('POST /articles', $output);
        $this->assertStringContainsString('maxLength: 100', $output);
        $this->assertStringContainsString('coercing_type', $output);

        $this->assertSame(0, $this->rulesJson(0, ['--prefix' => 'other'])['summary']['operations']);
        $this->assertSame(0, $this->rulesJson(0, ['--exclude-route' => ['articles.*']])['summary']['operations']);
    }

    #[Test]
    public function an_unknown_format_and_a_missing_spec_fail(): void
    {
        $this->assertSame(2, Artisan::call('gesso:rules', ['--format' => 'xml']));
        $this->assertSame(1, Artisan::call('gesso:rules', ['--spec' => ['absent']]));
    }

    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<list<?string>>
     */
    private static function rows(array $document): array
    {
        return array_map(
            static fn(array $m): array => [$m['location'], $m['field'], $m['keyword'], $m['rule'], $m['schema'], $m['direction']],
            $document['mismatches'],
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function rulesJson(int $exit, array $options = []): array
    {
        $actual = Artisan::call('gesso:rules', $options + ['--format' => 'json']);
        $output = Artisan::output();
        $this->assertSame($exit, $actual, $output);

        return self::assertMatchesPublishedSchema('laravel-rules', $output);
    }
}

final class ArticleController
{
    public function store(StoreArticleRequest $request): string
    {
        return 'ok';
    }
}

final class MatchingRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:' . $this->limit()]];
    }

    private function limit(): int
    {
        return 10;
    }
}

final class MarkupRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:10', 'regex:/<info>a<\\/info>/']];
    }
}

final class StoreArticleRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'summary' => 'string',
            'status' => ['string'],
            'views' => 'integer',
            'tags' => 'array',
            'tags.*.name' => 'string|max:30',
            'email' => 'string|unique:users',
            'slug' => 'string',
            'notify' => 'string',
            'legacy' => 'prohibited',
        ];
    }
}

final class ListArticlesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'q' => 'string|max:20',
            'filter.status' => 'in:draft',
            'ids' => 'array|max:10',
            'per_page' => 'integer',
        ];
    }
}

class ReadsInputRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => $this->input('kind') === 'a' ? 'required' : 'string'];
    }
}

final class ReadsPropertyRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        // @phpstan-ignore property.notFound (Request::__get() reads the input)
        return ['name' => $this->kind === 'a' ? 'required' : 'string'];
    }
}

final class ReadsHelperRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => request('kind') === 'a' ? 'required' : 'string'];
    }
}

final class InjectedRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(Request $request): array
    {
        return ['name' => 'string'];
    }
}

final class ReadsThroughMethodRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => $this->nameRules()];
    }

    private function nameRules(): string
    {
        return $this->route('article') === null ? 'required' : 'string';
    }
}

final class ReadsThroughParentRequest extends ReadsInputRequest
{
    public function rules(): array
    {
        return parent::rules();
    }
}

final class ReadsParentInputRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => parent::input('kind') === 'a' ? 'required' : 'string'];
    }
}

final class ReadsSelfRouteRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => self::route('article') === null ? 'required' : 'string'];
    }
}

final class ReadsUserRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => $this->user() === null ? 'required' : 'string'];
    }
}

final class ReadsAuthRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => auth()->guard()->check() ? 'required' : 'string'];
    }
}

final class HookRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => 'string'];
    }

    protected function prepareForValidation(): void {}
}

final class AfterRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => 'string'];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [];
    }
}

final class ThrowingRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        throw new RuntimeException('no database');
    }
}

final class ConstructorRequest extends FormRequest
{
    public function __construct(public readonly RuntimeException $dependency)
    {
        parent::__construct();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => 'string'];
    }
}

final class NoRulesRequest extends FormRequest {}
