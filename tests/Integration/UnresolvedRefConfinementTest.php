<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const E_USER_WARNING;
use const JSON_THROW_ON_ERROR;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\CoverageBaselineEntry;
use Studio\Gesso\Baseline\CoverageBaselineEvaluator;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\HtmlCoverageRenderer;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\JUnitCoverageRenderer;
use Studio\Gesso\Coverage\MarkdownCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageReportBuilder;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Internal\DummyCredentials;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\UnresolvedRef;
use Studio\Gesso\Spec\UnresolvedRefConfinement;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;

use function array_column;
use function array_filter;
use function array_unique;
use function array_walk_recursive;
use function count;
use function file_put_contents;
use function is_array;
use function json_decode;
use function json_encode;
use function mkdir;
use function restore_error_handler;
use function rmdir;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * A broken `$ref` fails the operations that reach it and no other (issue #1210).
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 */
final class UnresolvedRefConfinementTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const SPEC = 'refs-confined';
    private const SPECS = __DIR__ . '/../fixtures/specs';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(self::SPECS);
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideAn_operation_that_reaches_no_broken_reference_validatesCases(): iterable
    {
        yield 'another operation of the document' => ['GET', '/a'];
        yield 'another method of the same path' => ['POST', '/shared-two'];
        yield 'a recursive schema' => ['GET', '/recursive-fine'];
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideAn_operation_that_reaches_a_broken_reference_failsCases(): iterable
    {
        $missing = 'Unresolvable $ref: target not found for #/components/schemas/Missing';
        yield 'a response' => ['GET', '/b', 'Unresolvable $ref: target not found for #/components/responses/Nope'];
        yield 'a request body' => ['POST', '/request', $missing];
        yield 'a shared component' => ['GET', '/shared-one', $missing];
        yield 'a shared component in a list' => ['GET', '/shared-two', $missing];
        yield 'parameters of the path' => ['GET', '/path-level', '#/components/parameters/Nope'];
        yield 'parameters of the path, another method' => ['POST', '/path-level', '#/components/parameters/Nope'];
        yield 'the path item itself' => ['GET', '/path-item', '#/components/pathItems/Nope'];
        yield 'a recursive schema' => ['GET', '/recursive', $missing];
        yield 'a recursive schema entered at another member' => ['GET', '/recursive-other', $missing];
        yield 'a chain of aliases' => ['GET', '/alias', $missing];
        yield 'a reference with siblings' => ['GET', '/sibling', $missing];
        yield 'a file that does not exist' => ['GET', '/file', 'not-there.json'];
        yield 'a circle of Reference Objects' => ['GET', '/circle', 'Circular $ref detected'];
        yield 'a callback' => ['POST', '/callback', $missing];
    }

    /** @return iterable<string, array{Closure(): mixed}> */
    public static function provideCode_that_reads_the_whole_document_stopsCases(): iterable
    {
        yield 'the public loader' => [static fn(): mixed => OpenApiSpecLoader::load(self::SPEC)];
        yield 'exploring the broken operation' => [static fn(): mixed => OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/b', 1)];
        yield 'exploring a broken path' => [static fn(): mixed => OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/path-item', 1)];
    }

    /** @return iterable<string, array{string, InvalidOpenApiSpecReason}> */
    public static function provideA_failure_that_is_no_defect_of_the_document_refuses_all_of_itCases(): iterable
    {
        yield 'remote references are off' => ['https://example.test/pet.json', InvalidOpenApiSpecReason::RemoteRefDisallowed];
        yield 'a file outside the allowed root' => ['../../Unit/Spec/RecursiveSchemaTest.php', InvalidOpenApiSpecReason::LocalRefOutsideAllowedRoot];
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function provideA_broken_reference_at_a_root_field_counts_when_operations_read_itCases(): iterable
    {
        $broken = ['$ref' => './not-there.json'];
        yield 'components' => [['components' => $broken], true];
        yield 'servers' => [['servers' => [$broken]], true];
        yield 'security' => [['security' => [$broken]], true];
        yield 'a section of components' => [['components' => ['schemas' => $broken]], false];
        yield 'tags' => [['tags' => $broken], false];
        yield 'one tag' => [['tags' => [$broken]], false];
        yield 'info' => [['info' => $broken], false];
        yield 'data of the document under the name of the list' => [[UnresolvedRef::LIST_KEY => []], false];
        yield 'custom methods of another path' => [['paths' => [
            '/a' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]],
            '/z' => ['additionalOperations' => $broken],
        ]], false];
    }

    #[DataProvider('provideAn_operation_that_reaches_no_broken_reference_validatesCases')]
    #[Test]
    public function an_operation_that_reaches_no_broken_reference_validates(string $method, string $path): void
    {
        $this->assertTrue($this->request($method, $path)->isValid());
        $this->assertTrue($this->response($method, $path, '{"id":1}')->isValid());
        $this->assertFalse($this->response($method, $path, '{"id":"x"}')->isValid());
    }

    #[DataProvider('provideAn_operation_that_reaches_a_broken_reference_failsCases')]
    #[Test]
    public function an_operation_that_reaches_a_broken_reference_fails(string $method, string $path, string $message): void
    {
        foreach ([[$this->request($method, $path), 'request.spec'], [$this->response($method, $path, '{"id":1}'), 'response.spec']] as [$result, $category]) {
            $this->assertFalse($result->isValid());
            $this->assertStringContainsString($message, $result->errorMessage());
            $this->assertSame([$category], array_column($result->issues(), 'category'));
        }
    }

    #[Test]
    public function a_skipped_status_code_does_not_hide_a_broken_reference(): void
    {
        $result = (new OpenApiResponseValidator(skipResponseCodes: ['200']))->validate(self::SPEC, 'GET', '/b', 200, DecodedBody::absent());

        $this->assertFalse($result->isValid());
        $this->assertFalse($result->isSkipped());
    }

    #[Test]
    public function a_webhook_is_confined_like_a_path(): void
    {
        $validate = static fn(string $name): OpenApiValidationResult => (new OpenApiResponseValidator())
            ->validate(self::SPEC, 'POST', '/', 200, DecodedBody::decodeJson('{"id":1}'), 'application/json', target: OpenApiPathItem::webhook($name));

        $this->assertTrue($validate('fine')->isValid());
        $this->assertStringContainsString('#/components/schemas/Missing', $validate('broken')->errorMessage());
    }

    #[Test]
    public function a_schema_that_only_a_discriminator_names_fails_the_body(): void
    {
        $result = (new OpenApiRequestValidator())->validate(self::SPEC, 'POST', '/mapping', [], [], DecodedBody::decodeJson('{"kind":"cat"}'), 'application/json');

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('#/components/schemas/Missing', $result->errorMessage());
    }

    #[Test]
    public function a_broken_security_scheme_fails_the_operations_that_require_it(): void
    {
        $result = $this->request('GET', '/scheme');

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('#/components/securitySchemes/Nope', $result->errorMessage());
    }

    /** What keeps a broken reference from being read as a schema that accepts everything. */
    #[Test]
    public function a_broken_reference_elsewhere_leaves_the_dummy_credentials_working(): void
    {
        $operation = static fn(string $schema): array => ['get' => ['security' => [['token' => []]], 'responses' => ['200' => [
            'description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]],
        ]]]];
        $dir = sys_get_temp_dir() . '/gesso-dummy-credentials-' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/api.json', json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/fine' => $operation('Ok'), '/broken' => $operation('Missing')],
            'components' => ['schemas' => ['Ok' => ['type' => 'object']], 'securitySchemes' => ['token' => ['type' => 'http', 'scheme' => 'bearer']]],
        ]));
        OpenApiSpecLoader::configure($dir);

        try {
            $this->assertSame([['kind' => 'bearer']], DummyCredentials::missing(true, 'api', 'GET', '/fine', [], [], []));
            $this->assertSame([], DummyCredentials::missing(true, 'api', 'GET', '/broken', [], [], []));
        } finally {
            unlink($dir . '/api.json');
            rmdir($dir);
        }
    }

    #[Test]
    public function no_readable_operation_holds_an_unresolved_reference(): void
    {
        $spec = OpenApiSpecLoader::loadConfined(self::SPEC);
        $unresolved = 0;
        foreach (['paths', 'webhooks'] as $section) {
            $this->assertIsArray($spec[$section]);
            foreach ($spec[$section] as $pathItem) {
                foreach (is_array($pathItem) ? OpenApiOperationResolver::declaredOperations($pathItem) : [] as $declared) {
                    if (!is_array($declared['operation'])) {
                        $this->assertInstanceOf(UnresolvedRef::class, $declared['operation']);
                        $unresolved++;

                        continue;
                    }
                    array_walk_recursive($declared['operation'], static function (mixed $value): void {
                        self::assertNotInstanceOf(UnresolvedRef::class, $value);
                    });
                }
            }
        }
        $this->assertSame(14, $unresolved);
        $this->assertSame([], self::marks($spec));
    }

    #[DataProvider('provideCode_that_reads_the_whole_document_stopsCases')]
    #[Test]
    public function code_that_reads_the_whole_document_stops(Closure $read): void
    {
        $this->expectException(InvalidOpenApiSpecException::class);

        $read();
    }

    #[Test]
    public function a_single_operation_can_still_be_explored(): void
    {
        $this->assertCount(1, OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/a', 1)->cases);
        $this->expectException(InvalidArgumentException::class);

        OpenApiEndpointExplorer::explore(self::SPEC, 'GET', '/unknown', 1);
    }

    #[Test]
    public function every_coverage_report_names_the_operations_that_cannot_be_validated(): void
    {
        $this->response('GET', '/a', '{"id":1}');
        $this->response('GET', '/b', '{"id":1}');
        $results = [self::SPEC => $this->coverage()];
        $rows = array_column($results[self::SPEC]['endpoints'], null, 'endpoint');
        $error = 'Unresolvable $ref: target not found for #/components/responses/Nope';

        $this->assertSame($error, $rows['GET /b']['specError'] ?? null);
        $this->assertNotSame(EndpointCoverageState::AllCovered, $rows['GET /b']['state']);
        $this->assertSame([], $rows['GET /b']['unexpectedObservations']);
        $this->assertArrayNotHasKey('specError', $rows['GET /a']);
        $this->assertArrayHasKey('POST #/webhooks/broken', $rows);

        $this->assertStringContainsString('14 cannot be validated', ConsoleCoverageRenderer::render($results));
        $this->assertStringContainsString('GET /b  (cannot be validated: ' . $error . ')', ConsoleCoverageRenderer::render($results));
        $this->assertStringContainsString('14 cannot be validated', ConsoleCoverageRenderer::render($results, ConsoleOutput::SUMMARY));
        $this->assertStringContainsString('Cannot be validated: `' . $error . '`', MarkdownCoverageRenderer::render($results));
        $this->assertStringContainsString('Cannot be validated: <code>' . $error . '</code>', HtmlCoverageRenderer::render($results));
        $this->assertStringContainsString('<failure type="UnvalidatableOperation" message="GET /b cannot be validated: ' . $error . '"/>', JUnitCoverageRenderer::render($results));

        $json = self::assertMatchesPublishedSchema('coverage', JsonCoverageRenderer::render($results));
        $endpoints = array_column($json['specs'][self::SPEC]['endpoints'], null, 'endpoint');
        $this->assertSame($error, $endpoints['GET /b']['spec_error']);
        $this->assertArrayNotHasKey('spec_error', $endpoints['GET /a']);
    }

    /** Removing the entry would fail the run once the reference is fixed. */
    #[Test]
    public function a_coverage_baseline_keeps_the_entries_of_an_operation_that_cannot_be_validated(): void
    {
        $results = [self::SPEC => $this->coverage()];
        $baseline = CoverageBaselineEvaluator::collect($results);
        $baseline->add(CoverageBaselineEntry::create(self::SPEC, 'GET', '/b', '200', 'application/json'));
        $baseline->add($gone = CoverageBaselineEntry::create(self::SPEC, 'GET', '/gone', '200', 'application/json'));

        $verdict = CoverageBaselineEvaluator::evaluate($baseline, $results);

        $this->assertSame([], $verdict['regressions']);
        $this->assertSame([$gone], $verdict['stale']);
    }

    #[Test]
    public function the_sdk_report_counts_only_the_operations_it_can_read(): void
    {
        $endpoints = array_unique(array_column(SdkExerciseCoverageReportBuilder::build(self::SPEC, new SdkExerciseCoverageTracker())['responses'], 'endpoint'));

        $this->assertContains('GET /a', $endpoints);
        $this->assertContains('POST /shared-two', $endpoints);
        $this->assertNotContains('GET /shared-two', $endpoints);
        $this->assertNotContains('GET /path-item', $endpoints);
    }

    #[Test]
    public function doctor_names_every_broken_reference(): void
    {
        $output = '';
        $exit = (new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        }))->run(['specs' => [self::SPECS . '/refs-confined.json'], 'format' => 'json']);
        $report = json_decode($output, true);
        $this->assertIsArray($report);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $messages = array_column(array_filter($report['issues'], static fn(array $issue): bool => $issue['category'] === 'references'), 'message');
        $this->assertCount(count(UnresolvedRef::in(OpenApiSpecLoader::loadConfined(self::SPEC))), $messages);
        $this->assertContains('Unresolvable $ref: target not found for #/components/schemas/OnlyUnused', $messages);
        $this->assertContains('Unresolvable $ref: target not found for #/components/schemas/OnlySibling', $messages);
        $this->assertContains('Unresolvable $ref: target not found for #/components/schemas/OnlyAliasSibling', $messages);
        $this->assertContains('Unresolvable $ref: target not found for #/components/responses/Nope', $messages);
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('provideA_broken_reference_at_a_root_field_counts_when_operations_read_itCases')]
    #[Test]
    public function a_broken_reference_at_a_root_field_counts_when_operations_read_it(array $fields, bool $refused): void
    {
        $directory = sys_get_temp_dir() . '/gesso-confined-' . uniqid('', true);
        mkdir($directory);
        file_put_contents($directory . '/spec.json', json_encode($fields + [
            'openapi' => '3.2.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/a' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]],
        ], JSON_THROW_ON_ERROR));

        try {
            OpenApiSpecLoader::configure($directory);
            $result = (new OpenApiResponseValidator())->validate('spec', 'GET', '/a', 200, DecodedBody::absent());
            $this->assertFalse($refused);
            $this->assertTrue($result->isValid());
            $this->assertSame([], self::marks(OpenApiSpecLoader::loadConfined('spec')));
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertTrue($refused);
            $this->assertSame(InvalidOpenApiSpecReason::LocalRefNotFound, $e->reason);
        } finally {
            unlink($directory . '/spec.json');
            rmdir($directory);
        }
    }

    #[DataProvider('provideA_failure_that_is_no_defect_of_the_document_refuses_all_of_itCases')]
    #[Test]
    public function a_failure_that_is_no_defect_of_the_document_refuses_all_of_it(string $ref, InvalidOpenApiSpecReason $reason): void
    {
        $directory = sys_get_temp_dir() . '/gesso-confined-' . uniqid('', true);
        mkdir($directory);
        file_put_contents($directory . '/spec.json', sprintf('{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{"/a":{"get":{"responses":{"200":{"$ref":"%s"}}}}}}', $ref));

        try {
            OpenApiSpecLoader::configure($directory);
            OpenApiSpecLoader::loadConfined('spec');
            $this->fail('Expected the document to be refused.');
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertSame($reason, $e->reason);
        } finally {
            unlink($directory . '/spec.json');
            rmdir($directory);
        }
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return list<array-key>
     */
    private static function marks(array $node): array
    {
        $marks = [];
        foreach ($node as $key => $child) {
            if ($key === UnresolvedRefConfinement::MARK) {
                $marks[] = $key;
            }
            if (is_array($child)) {
                $marks = [...$marks, ...self::marks($child)];
            }
        }

        return $marks;
    }

    /** @return CoverageResult */
    private function coverage(): array
    {
        // The Path Item that is itself broken has no row, and a warning.
        set_error_handler(static fn(int $severity, string $message): bool => str_contains($message, '/path-item'), E_USER_WARNING);

        try {
            return OpenApiCoverageTracker::current()->computeCoverageOn(self::SPEC);
        } finally {
            restore_error_handler();
        }
    }

    private function request(string $method, string $path): OpenApiValidationResult
    {
        return (new OpenApiRequestValidator())->validate(self::SPEC, $method, $path, [], [], DecodedBody::absent());
    }

    private function response(string $method, string $path, string $body): OpenApiValidationResult
    {
        return (new OpenApiResponseValidator())->validate(self::SPEC, $method, $path, 200, DecodedBody::decodeJson($body), 'application/json');
    }
}
