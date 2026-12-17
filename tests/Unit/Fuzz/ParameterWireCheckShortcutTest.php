<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Fuzz;

use const JSON_THROW_ON_ERROR;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\ParameterWireCheck;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\Fuzz\SchemaMutation;
use Studio\Gesso\Fuzz\SchemaValueValidator;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Throwable;

use function array_fill;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function file_get_contents;
use function in_array;
use function ini_get;
use function json_decode;
use function json_encode;

/**
 * The wire check's shortcuts decide exactly what a full read-back decides:
 * every explored and invalid case, and every refusal, is the same with and
 * without them (#809).
 */
final class ParameterWireCheckShortcutTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/specs';
    private const SPECS = ['fuzz-parameter-styles', 'fuzz-string-parameters', 'fuzz-many-query-parameters', 'fuzz-cookie-parameters'];
    private const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace', 'query'];

    /** Parameters of every shortcut row, and of the rows that must not take one. */
    private const TARGETS = [
        ['fuzz-string-parameters', '/search/{scope}', 'path', 'scope'],
        ['fuzz-string-parameters', '/search/{scope}', 'query', 'search'],
        ['fuzz-string-parameters', '/search/{scope}', 'query', 'page'],
        ['fuzz-string-parameters', '/search/{scope}', 'query', 'filter'],
        ['fuzz-string-parameters', '/search/{scope}', 'header', 'X-Trace'],
        ['fuzz-string-parameters', '/form-object', 'query', 'filter'],
        ['fuzz-string-parameters', '/dotted', 'query', 'page.size'],
        ['fuzz-string-parameters', '/ids', 'query', 'ids'],
        ['fuzz-parameter-styles', '/many', 'query', 't'],
        ['fuzz-parameter-styles', '/comma', 'query', 't'],
        ['fuzz-parameter-styles', '/pipe-scalar', 'query', 't'],
        ['fuzz-parameter-styles', '/deep-scalar', 'query', 't'],
        ['fuzz-parameter-styles', '/literal-brackets', 'query', 'tags[]'],
        ['fuzz-parameter-styles', '/any-of', 'query', 't'],
        ['fuzz-parameter-styles', '/files/{name}.{ext}', 'path', 'name'],
        ['fuzz-parameter-styles', '/api-keys/{id}', 'path', 'id'],
        ['fuzz-parameter-styles', '/labels/{tags}', 'path', 'tags'],
        ['fuzz-parameter-styles', '/header-eq', 'header', 'X-Obj'],
        ['fuzz-cookie-parameters', '/c', 'cookie', 'n'],
        ['fuzz-cookie-parameters', '/sensitive', 'cookie', 'session_token'],
        ['fuzz-cookie-parameters', '/object', 'cookie', 'color'],
        ['fuzz-cookie-parameters', '/exploded-array', 'cookie', 'tags'],
        ['cookie-explode-matrix', '/cookie/scalar/true', 'cookie', 'color'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::configure(self::FIXTURES);
    }

    protected function tearDown(): void
    {
        ParameterWireCheck::forceFullReadBackForTesting(false);
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, string, QuerySyntax}>
     */
    public static function provideShortcuts_explore_what_a_full_read_back_exploresCases(): iterable
    {
        foreach (self::SPECS as $spec) {
            /** @var array{paths: array<string, array<string, mixed>>} $document */
            $document = json_decode((string) file_get_contents(self::FIXTURES . "/{$spec}.json"), true, flags: JSON_THROW_ON_ERROR);
            foreach ($document['paths'] as $path => $item) {
                foreach (array_keys($item) as $method) {
                    if (!in_array($method, self::METHODS, true)) {
                        continue;
                    }
                    foreach (QuerySyntax::cases() as $syntax) {
                        yield "{$spec} {$method} {$path} {$syntax->name}" => [$spec, $method, $path, $syntax];
                    }
                }
            }
        }
    }

    /**
     * Values on which a shortcut could go wrong: delimiters, encodings,
     * blanks, a fixed path segment, lone and empty items, odd keys, nested
     * and empty children, and more pairs than PHP's `max_input_vars`.
     *
     * @return list<mixed>
     */
    public static function awkwardValues(): array
    {
        $scalars = ['a,b', 'a|b', 'a b', '+', '%41', '&', '=', 'é', '', 'a/b', ' a ', "a\nb", "a\tb", '..', 'me', '[x]', 0, -1, 7, 1.5, 1.0, true, false];

        return [
            ...$scalars,
            ['a,b', '+'],
            ['é'],
            [''],
            ['a', 1, true],
            [1.5],
            [['x']],
            [null],
            [],
            array_fill(0, 1001, 'x'),
            ['name' => 'a,b', 'kind' => '&='],
            ['name' => 'x', 'kind' => 'y'],
            ['a]tail' => 'x'],
            ['name' => ['x']],
            ['name' => null, 'kind' => 'y'],
            ['name' => '', 'kind' => 'y'],
            ['name' => 1.5, 'kind' => 'y'],
            ['name' => true, 'kind' => 7],
            (object) ['name' => 'x', 'kind' => 'y'],
            (object) [],
            null,
        ];
    }

    #[Test]
    #[DataProvider('provideShortcuts_explore_what_a_full_read_back_exploresCases')]
    public function shortcuts_explore_what_a_full_read_back_explores(string $spec, string $method, string $path, QuerySyntax $syntax): void
    {
        $shortcut = self::explored($spec, $method, $path, $syntax);
        ParameterWireCheck::forceFullReadBackForTesting(true);
        $full = self::explored($spec, $method, $path, $syntax);

        $this->assertSame($full, $shortcut);
    }

    #[Test]
    public function valid_case_shortcuts_find_what_a_full_read_back_finds(): void
    {
        $mismatches = [];
        $checked = [];
        foreach (self::TARGETS as [$spec, $path, $in, $name]) {
            // errors() reads no cookies: CookieWireCheck::valid() checks a valid case's.
            if ($in === 'cookie') {
                continue;
            }
            foreach (QuerySyntax::cases() as $syntax) {
                $wire = OpenApiEndpointExplorer::wireCheck($spec, 'GET', $path, $syntax);
                /** @var list<array<string, mixed>> $parameters */
                $parameters = OpenApiSpecLoader::load($spec)['paths'][$path]['get']['parameters'];
                $pathParams = [];
                foreach ($parameters as $parameter) {
                    if ($parameter['in'] === 'path') {
                        $pathParams[$parameter['name']] = 'x';
                    }
                }
                $base = new ExploredCase(null, [], [], $pathParams, HttpMethod::GET, $path, parameters: $parameters, querySyntax: $syntax);
                $document = OpenApiSpecLoader::load($spec);
                $version = OpenApiVersion::fromSpec($document);
                $declared = array_values(array_filter($parameters, static fn(array $p): bool => $p['in'] === $in && $p['name'] === $name))[0];
                $schema = OpenApiSchemaConverter::convert($declared['schema'], $version, SchemaContext::Request, null, OpenApiSchemaDialect::fromSpec($document, $version));
                foreach (self::awkwardValues() as $value) {
                    // errors() is given generated values, which satisfy their schemas.
                    if (!SchemaValueValidator::isValid($value, $schema)) {
                        continue;
                    }
                    $checked[$in] = ($checked[$in] ?? 0) + 1;
                    $case = match ($in) {
                        'query' => $base->withQuery([...$base->query, $name => $value]),
                        'header' => $base->withHeaders([...$base->headers, $name => $value]),
                        default => $base->withPathParams([...$base->pathParams, $name => $value]),
                    };
                    $shortcut = $wire->errors($case);
                    ParameterWireCheck::forceFullReadBackForTesting(true);
                    $full = $wire->errors($case);
                    ParameterWireCheck::forceFullReadBackForTesting(false);
                    if ($shortcut !== $full) {
                        $mismatches[] = [$spec, $path, $in, $name, $syntax->name, json_encode($value), $shortcut, $full];
                    }
                }
            }
        }

        $this->assertSame([], $mismatches);
        foreach (['path', 'query', 'header'] as $in) {
            $this->assertGreaterThan(10, $checked[$in] ?? 0, "{$in} values checked");
        }
    }

    #[Test]
    public function mutation_shortcuts_reject_what_a_full_read_back_rejects(): void
    {
        $mismatches = [];
        $judged = 0;
        foreach (self::TARGETS as [$spec, $path, $in, $name]) {
            foreach (QuerySyntax::cases() as $syntax) {
                $wire = OpenApiEndpointExplorer::wireCheck($spec, 'GET', $path, $syntax);

                try {
                    $valid = OpenApiEndpointExplorer::explore($spec, 'GET', $path, 1, 7, $syntax)->cases[0];
                } catch (InvalidArgumentException) {
                    continue;
                }
                $mutations = [new SchemaMutation(null, 'required', '')];
                foreach (self::awkwardValues() as $value) {
                    foreach (['type', 'maxLength', 'minLength', 'pattern', 'enum', 'maxItems', 'required', 'additionalProperties'] as $keyword) {
                        foreach (['', '/name', '/0'] as $pointer) {
                            $mutations[] = new SchemaMutation($value, $keyword, $pointer);
                        }
                    }
                }
                foreach ($mutations as $i => $mutation) {
                    $judged += $wire->judged($valid, $in, $name, $mutation) === null ? 0 : 1;
                    $shortcut = $wire->rejects($valid, $in, $name, $mutation, remove: $i === 0);
                    ParameterWireCheck::forceFullReadBackForTesting(true);
                    $full = $wire->rejects($valid, $in, $name, $mutation, remove: $i === 0);
                    ParameterWireCheck::forceFullReadBackForTesting(false);
                    if ($shortcut !== $full) {
                        $mismatches[] = [$spec, $path, $in, $name, $syntax->name, json_encode($mutation), $shortcut];
                    }
                }
            }
        }

        $this->assertSame([], $mismatches);
        $this->assertGreaterThan(1000, $judged);
    }

    #[Test]
    public function a_list_past_max_input_vars_is_read_back(): void
    {
        $limit = (int) ini_get('max_input_vars');
        $mutation = new SchemaMutation([...array_fill(0, $limit, 1), 'x'], 'type', "/{$limit}");
        foreach (QuerySyntax::cases() as $syntax) {
            $wire = OpenApiEndpointExplorer::wireCheck('fuzz-many-query-parameters', 'GET', '/long', $syntax);
            $valid = OpenApiEndpointExplorer::explore('fuzz-many-query-parameters', 'GET', '/long', 1, 7, $syntax)->cases[0];

            // parse_str() drops the pairs past the limit, the bad item with them.
            $this->assertSame($syntax === QuerySyntax::OpenApi, $wire->rejects($valid, 'query', 'ids', $mutation), $syntax->name);
        }
    }

    #[Test]
    public function a_removed_parameter_another_one_restores_is_read_back(): void
    {
        foreach (QuerySyntax::cases() as $syntax) {
            /** @var list<array<string, mixed>> $parameters */
            $parameters = OpenApiSpecLoader::load('fuzz-parameter-styles')['paths']['/two-open']['get']['parameters'];
            $valid = new ExploredCase(null, ['a' => ['x' => '1'], 'b' => ['y' => '2']], [], [], HttpMethod::GET, '/two-open', parameters: $parameters, querySyntax: $syntax);
            $wire = OpenApiEndpointExplorer::wireCheck('fuzz-parameter-styles', 'GET', '/two-open', $syntax);

            // Without `a`, its exploded object takes `b`'s `y=2`: present, so not missing.
            $this->assertFalse($wire->rejects($valid, 'query', 'a', new SchemaMutation(null, 'required', ''), remove: true), $syntax->name);
        }
    }

    #[Test]
    public function an_operation_keeps_its_check_until_the_loader_forgets_the_spec(): void
    {
        $check = OpenApiEndpointExplorer::wireCheck('fuzz-string-parameters', 'GET', '/search/{scope}', QuerySyntax::Php);

        $this->assertSame($check, OpenApiEndpointExplorer::wireCheck('fuzz-string-parameters', 'GET', '/search/{scope}', QuerySyntax::Php));
        $this->assertNotSame($check, OpenApiEndpointExplorer::wireCheck('fuzz-string-parameters', 'GET', '/search/{scope}', QuerySyntax::OpenApi));

        OpenApiSpecLoader::clearCache();

        $this->assertNotSame($check, OpenApiEndpointExplorer::wireCheck('fuzz-string-parameters', 'GET', '/search/{scope}', QuerySyntax::Php));
    }

    #[Test]
    public function plain_parameters_are_judged_without_reading_back(): void
    {
        $before = ParameterWireCheck::readBacksForTesting();
        OpenApiEndpointExplorer::exploreInvalid('fuzz-many-query-parameters', 'GET', '/many', [4], 10, 7, QuerySyntax::Php);
        OpenApiEndpointExplorer::exploreInvalid('fuzz-string-parameters', 'GET', '/search/{scope}', [4], 10, 7);
        $this->assertSame($before, ParameterWireCheck::readBacksForTesting());

        // A non-exploded form list is not plain: it is read back.
        OpenApiEndpointExplorer::exploreInvalid('fuzz-parameter-styles', 'GET', '/comma', [4], 3, 7);
        $this->assertGreaterThan($before, ParameterWireCheck::readBacksForTesting());
    }

    /**
     * @return list<mixed>
     */
    private static function explored(string $spec, string $method, string $path, QuerySyntax $syntax): array
    {
        $runs = [];
        foreach ([1, 7, 42] as $seed) {
            $runs[] = self::outcome(static fn(): array => OpenApiEndpointExplorer::explore($spec, $method, $path, 10, $seed, $syntax)->cases);
            $runs[] = self::outcome(static fn(): array => OpenApiEndpointExplorer::exploreInvalid($spec, $method, $path, [4], 10, $seed, $syntax)->cases);
        }

        return $runs;
    }

    /**
     * @param callable(): list<ExploredCase> $explore
     *
     * @return list<array<string, mixed>>|string
     */
    private static function outcome(callable $explore): array|string
    {
        try {
            return array_map(static fn(ExploredCase $case): array => [
                'uri' => $case->uri(),
                'headers' => $case->wireHeaders(),
                'cookies' => json_encode($case->cookies),
                'body' => json_encode($case->body),
                'keyword' => $case->targetKeyword,
                'pointer' => $case->targetPointer,
            ], $explore());
        } catch (Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }
    }
}
