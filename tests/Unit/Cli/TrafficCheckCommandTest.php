<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\TrafficCheckCommand;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\DiscriminatorEnforcement;

use function array_column;
use function array_map;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * @phpstan-type Options array{base_spec?: string, traffic_dir?: string, spec_name?: string, format?: string, invalid_options?: list<string>}
 */
final class TrafficCheckCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const FIXTURE = __DIR__ . '/../../fixtures/specs/traffic/pets.json';
    private const PET = '{"id": 1, "name": "Tama", "status": "available"}';
    private string $workDir;
    private string $stdout = '';
    private string $stderr = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/gesso-traffic-check-' . uniqid('', true);
        mkdir($this->workDir . '/base', 0o700, true);
        mkdir($this->workDir . '/head', 0o700);
        mkdir($this->workDir . '/traffic', 0o700);
        file_put_contents($this->workDir . '/base/pets.json', (string) file_get_contents(self::FIXTURE));
        $this->head(static function (array $spec): array {
            return $spec;
        });
    }

    protected function tearDown(): void
    {
        TrafficRecorder::resetCurrent();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SchemaBranchTracker::resetCurrent();
        DiscriminatorEnforcement::reset();
        foreach (['base', 'head', 'traffic'] as $directory) {
            foreach (glob("{$this->workDir}/{$directory}/*") ?: [] as $file) {
                unlink($file);
            }
            if (is_dir("{$this->workDir}/{$directory}")) {
                rmdir("{$this->workDir}/{$directory}");
            }
        }
        rmdir($this->workDir);
        parent::tearDown();
    }

    /** @return iterable<string, array{Options, string, null|string}> */
    public static function provideUnusable_input_exits_twoCases(): iterable
    {
        yield 'missing traffic dir' => [['traffic_dir' => '/nonexistent/gesso-traffic'], 'Traffic directory does not exist', null];
        yield 'no spec name match' => [['spec_name' => 'front'], 'No recorded exchange for spec "front"', null];
        yield 'other record version' => [[], 'recorded in another format (v 2', '{"v": 2, "kind": "response"}'];
        yield 'broken line' => [[], 'is not valid JSON', '{"v": 1, '];
        yield 'not an exchange' => [[], 'is not a recorded exchange', '{"v": 1, "kind": "response", "spec": "pets"}'];
        yield 'unreadable base spec' => [['base_spec' => '/nonexistent/pets.json'], 'Spec is not a readable file', null];
        yield 'unknown flag' => [['invalid_options' => ['--nope']], 'Unknown argument(s): --nope', null];
    }

    #[Test]
    public function the_same_spec_on_both_sides_passes_and_leaves_the_run_state_alone(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);
        $this->recordRequest('POST', '/pets', '{"name": "Tama"}', 201);
        $tracker = StrictAdditionalPropertiesTracker::current();
        $branches = SchemaBranchTracker::current();
        DiscriminatorEnforcement::configure(false);

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['findings']);
        $this->assertSame(2, $report['summary']['records']);
        $this->assertSame(2, $report['summary']['checked']);
        $this->assertSame($tracker, StrictAdditionalPropertiesTracker::current());
        $this->assertSame($branches, SchemaBranchTracker::current());
        $this->assertFalse(DiscriminatorEnforcement::isEnabled());
    }

    #[Test]
    public function removing_a_recorded_response_property_fails_and_names_the_operation(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);
        $this->head(static function (array $spec): array {
            unset($spec['components']['schemas']['Pet']['properties']['name']);
            $spec['components']['schemas']['Pet']['required'] = ['id'];

            return $spec;
        });

        $exit = $this->check();

        $this->assertSame(TrafficCheckCommand::EXIT_FAILURE, $exit, $this->stderr);
        $this->assertStringContainsString('FAIL [GSO418]  GET /pets/{id}  response 200 application/json: /name is no longer declared (1 exchange)', $this->stdout);
    }

    #[Test]
    public function json_report_lists_each_changed_exchange(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);
        $this->recordResponse('GET', '/pets/2', 200, '{"id": 2, "name": "Pochi"}');
        $this->head(static function (array $spec): array {
            unset($spec['components']['schemas']['Pet']['properties']['name']);
            $spec['components']['schemas']['Pet']['required'] = ['id'];

            return $spec;
        });

        $this->assertSame(TrafficCheckCommand::EXIT_FAILURE, $this->check(['format' => 'json']));
        $report = self::assertMatchesPublishedSchema('traffic-check', $this->stdout);

        $this->assertSame('pets', $report['spec']);
        $this->assertSame(
            ['records' => 2, 'checked' => 2, 'findings' => 1, 'failing' => 1, 'skipped_redacted' => 0, 'not_checked' => ['body_not_recorded' => 0, 'added_in_head' => 0]],
            $report['summary'],
        );
        $this->assertSame([[
            'endpoint' => 'GET /pets/{id}',
            'kind' => 'response',
            'status' => '200',
            'content_type' => 'application/json',
            'change' => 'undeclared_in_head',
            'fails' => true,
            'exchanges' => 2,
            'pointer' => '/name',
            'messages' => [],
            'code' => 'GSO418',
            'docs_url' => 'https://studio-design.github.io/gesso/3.x/failure-codes#gso418',
        ]], $report['findings']);
    }

    #[Test]
    public function declaring_an_object_the_base_spec_left_undeclared_is_no_finding(): void
    {
        // The base spec reports `/meta`; this one reports `/meta/x`, which neither declares.
        $this->head(static function (array $spec): array {
            $spec['components']['schemas']['Pet']['properties']['meta'] = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];

            return $spec;
        });
        $this->recordResponse('GET', '/pets/1', 200, '{"id": 1, "name": "Tama", "meta": {"x": 1}}');

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['findings']);
    }

    #[Test]
    public function removing_a_nested_declared_property_fails(): void
    {
        $this->spec('base', static function (array $spec): array {
            $spec['components']['schemas']['Pet']['properties']['meta'] = ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]];

            return $spec;
        });
        $this->head(static function (array $spec): array {
            $spec['components']['schemas']['Pet']['properties']['meta'] = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];

            return $spec;
        });
        $this->recordResponse('GET', '/pets/1', 200, '{"id": 1, "name": "Tama", "meta": {"x": 1}}');

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_FAILURE, $exit);
        $this->assertSame(['/meta/x'], array_column($report['findings'], 'pointer'));
    }

    #[Test]
    public function removing_a_property_from_a_closed_schema_is_rejected_by_the_head_spec(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);
        $this->head(static function (array $spec): array {
            unset($spec['components']['schemas']['Pet']['properties']['name']);
            $spec['components']['schemas']['Pet']['required'] = ['id'];
            $spec['components']['schemas']['Pet']['additionalProperties'] = false;

            return $spec;
        });

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_FAILURE, $exit);
        $this->assertSame(['rejected_by_head'], array_column($report['findings'], 'change'));
        $this->assertSame('GSO418', $report['findings'][0]['code']);
        $this->assertSame('GET /pets/{id}', $report['findings'][0]['endpoint']);
        $this->assertNotSame([], $report['findings'][0]['messages']);
    }

    #[Test]
    public function tightening_a_request_schema_fails_and_names_the_operation(): void
    {
        $this->recordRequest('POST', '/pets', '{"name": "x"}', 201);
        $this->head(static function (array $spec): array {
            $spec['components']['schemas']['NewPet']['required'] = ['name', 'tag'];

            return $spec;
        });

        $exit = $this->check();

        $this->assertSame(TrafficCheckCommand::EXIT_FAILURE, $exit);
        $this->assertStringContainsString('FAIL [GSO418]  POST /pets  request 201 application/json: the base spec accepts it, this spec rejects it (1 exchange)', $this->stdout);
        $this->assertStringContainsString('tag', $this->stdout);
    }

    #[Test]
    public function an_operation_only_the_head_spec_declares_is_counted_not_failed(): void
    {
        $this->head(static function (array $spec): array {
            $spec['paths']['/owners'] = ['get' => ['responses' => ['200' => ['description' => 'Owners', 'content' => ['application/json' => ['schema' => ['type' => 'array']]]]]]];

            return $spec;
        });
        $this->recordResponse('GET', '/owners', 200, '[]', 'head');
        $this->recordResponse('GET', '/pets/1', 200, self::PET, 'head');

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['findings']);
        $this->assertSame(1, $report['summary']['not_checked']['added_in_head']);
        $this->assertSame(1, $report['summary']['checked']);
    }

    #[Test]
    public function a_widened_request_enum_is_reported_without_failing(): void
    {
        $this->recordRequest('POST', '/pets', '{"name": "x", "kind": "bird"}', 201);
        $this->head(static function (array $spec): array {
            $spec['components']['schemas']['NewPet']['properties']['kind']['enum'][] = 'bird';

            return $spec;
        });

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit);
        $this->assertSame([['rejected_by_base', false]], array_map(null, array_column($report['findings'], 'change'), array_column($report['findings'], 'fails')));
        $this->assertSame(0, $report['summary']['failing']);
        $this->assertSame([null, null], [$report['findings'][0]['code'], $report['findings'][0]['docs_url']]);
    }

    #[Test]
    public function an_invalid_request_answered_with_a_documented_4xx_is_no_finding(): void
    {
        $this->recordRequest('POST', '/pets', '{"tag": "no name"}', 422);
        $this->head(static function (array $spec): array {
            $spec['components']['schemas']['NewPet']['required'] = ['name', 'tag'];

            return $spec;
        });

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['findings']);
    }

    #[Test]
    public function a_widened_response_enum_fails(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, '{"id": 1, "name": "Tama", "status": "adopted"}', 'head', static function (array $spec): array {
            $spec['components']['schemas']['Pet']['properties']['status']['enum'][] = 'adopted';

            return $spec;
        });

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_FAILURE, $exit);
        $this->assertSame([['rejected_by_base', true]], array_map(null, array_column($report['findings'], 'change'), array_column($report['findings'], 'fails')));
        $this->assertSame('GSO419', $report['findings'][0]['code']);
    }

    #[Test]
    public function removing_an_operation_fails(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);
        $this->head(static function (array $spec): array {
            unset($spec['paths']['/pets/{id}']);

            return $spec;
        });

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_FAILURE, $exit);
        $this->assertSame('GET /pets/{id}', $report['findings'][0]['endpoint']);
        $this->assertSame('rejected_by_head', $report['findings'][0]['change']);
    }

    #[Test]
    public function a_failure_at_a_redacted_value_is_counted_and_does_not_hide_other_changes(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, '{"id": 1, "name": "Tama", "access_token": "6f1c0e8e-1f0a-4c5e-9a43-0c1d6a3f9b21"}');
        $this->assertStringNotContainsString('6f1c0e8e', $this->traffic());
        $this->head(static function (array $spec): array {
            unset($spec['components']['schemas']['Pet']['properties']['name']);
            $spec['components']['schemas']['Pet']['required'] = ['id'];

            return $spec;
        });

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_FAILURE, $exit);
        $this->assertSame(1, $report['summary']['skipped_redacted']);
        $this->assertSame([['undeclared_in_head', '/name']], array_map(null, array_column($report['findings'], 'change'), array_column($report['findings'], 'pointer')));
    }

    #[Test]
    public function a_pattern_added_to_a_redacted_value_finds_nothing(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, '{"id": 1, "name": "Tama", "access_token": "abc"}', 'base', static function (array $spec): array {
            unset($spec['components']['schemas']['Pet']['properties']['access_token']['format']);

            return $spec;
        });
        $this->head(static function (array $spec): array {
            $spec['components']['schemas']['Pet']['properties']['access_token']['pattern'] = '^[a-f0-9-]{36}$';

            return $spec;
        });

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['findings']);
        $this->assertSame(1, $report['summary']['skipped_redacted']);
    }

    #[Test]
    public function a_redacted_path_parameter_still_matches_its_operation(): void
    {
        $withTokens = static function (array $spec): array {
            $spec['paths']['/tokens/{token}'] = ['delete' => [
                'parameters' => [['name' => 'token', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']]],
                'responses' => ['204' => ['description' => 'Revoked']],
            ]];

            return $spec;
        };
        $this->spec('base', $withTokens);
        $this->head($withTokens);
        $this->record('base', static function (): void {
            (new OpenApiRequestValidator())->validate('pets', 'DELETE', '/tokens/6f1c0e8e-1f0a-4c5e-9a43-0c1d6a3f9b21', [], [], DecodedBody::absent(), null, [], 204);
        });
        $this->assertStringContainsString('"/tokens/<redacted>"', $this->traffic());

        [$exit, $report] = $this->checkJson();

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['findings']);
        $this->assertSame(1, $report['summary']['checked']);
        $this->assertSame(1, $report['summary']['skipped_redacted']);
    }

    #[Test]
    public function an_exchange_without_a_recorded_body_is_counted_as_not_checked(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);
        $this->recordResponse('GET', '/pets/1', 200, 'not json', contentType: 'text/plain');

        $exit = $this->check();

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit);
        $this->assertStringContainsString('1 exchange not checked: the body was not recorded', $this->stdout);
    }

    #[Test]
    public function the_traffic_dir_defaults_to_the_configured_one(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);
        file_put_contents($this->workDir . '/base/gesso.php', "<?php return ['coverage' => ['traffic_dir' => '../traffic']];\n");

        $exit = $this->command()->run([
            'base_spec' => $this->workDir . '/base/pets.json',
            'spec' => $this->workDir . '/head/pets.json',
            'config' => $this->workDir . '/base/gesso.php',
        ]);

        $this->assertSame(TrafficCheckCommand::EXIT_OK, $exit, $this->stderr);
        $this->assertStringContainsString('1 exchange recorded for spec "pets"', $this->stdout);
    }

    /** @param Options $options */
    #[Test]
    #[DataProvider('provideUnusable_input_exits_twoCases')]
    public function unusable_input_exits_two(array $options, string $message, ?string $line): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);
        if ($line !== null) {
            file_put_contents($this->workDir . '/traffic/traffic-1-0000000000000000.jsonl', $line . "\n");
        }

        $exit = $this->check($options);

        $this->assertSame(TrafficCheckCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString($message, $this->stderr);
    }

    #[Test]
    public function an_empty_traffic_dir_exits_two(): void
    {
        $this->assertSame(TrafficCheckCommand::EXIT_USAGE, $this->check());
        $this->assertStringContainsString('holds no recorded exchange', $this->stderr);
    }

    #[Test]
    public function the_no_match_message_lists_the_recorded_spec_names(): void
    {
        $this->recordResponse('GET', '/pets/1', 200, self::PET);

        $this->assertSame(TrafficCheckCommand::EXIT_USAGE, $this->check(['spec_name' => 'front']));
        $this->assertStringContainsString('Recorded specs: pets.', $this->stderr);
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $mutate */
    private function head(Closure $mutate): void
    {
        $this->spec('head', $mutate);
    }

    /**
     * @param 'base'|'head' $side
     * @param Closure(array<string, mixed>): array<string, mixed> $mutate
     */
    private function spec(string $side, Closure $mutate): void
    {
        $spec = json_decode((string) file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents("{$this->workDir}/{$side}/pets.json", json_encode($mutate($spec), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Record through the validators, as a suite with `coverage.traffic_dir` does.
     *
     * @param 'base'|'head' $side the spec the suite validated against
     * @param null|Closure(array<string, mixed>): array<string, mixed> $mutate rewrites that spec first
     */
    private function recordResponse(string $method, string $path, int $status, string $body, string $side = 'base', ?Closure $mutate = null, string $contentType = 'application/json'): void
    {
        if ($mutate !== null) {
            $this->spec($side, $mutate);
        }
        $this->record($side, static function () use ($method, $path, $status, $body, $contentType): void {
            (new OpenApiResponseValidator())->validate(
                'pets',
                $method,
                $path,
                $status,
                $contentType === 'application/json' ? DecodedBody::fromJsonValue(json_decode($body, false, flags: JSON_THROW_ON_ERROR)) : DecodedBody::present($body),
                $contentType,
                [],
            );
        });
    }

    private function recordRequest(string $method, string $path, string $body, int $responseStatus): void
    {
        $this->record('base', static function () use ($method, $path, $body, $responseStatus): void {
            (new OpenApiRequestValidator())->validate(
                'pets',
                $method,
                $path,
                [],
                ['content-type' => ['application/json']],
                DecodedBody::fromJsonValue(json_decode($body, false, flags: JSON_THROW_ON_ERROR)),
                'application/json',
                [],
                $responseStatus,
            );
        });
    }

    private function record(string $side, Closure $exchange): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure("{$this->workDir}/{$side}");
        TrafficRecorder::setCurrent(new TrafficRecorder($this->workDir . '/traffic'));

        try {
            $exchange();
        } finally {
            TrafficRecorder::resetCurrent();
            OpenApiSpecLoader::reset();
        }
    }

    private function traffic(): string
    {
        return implode('', array_map(static fn(string $file): string => (string) file_get_contents($file), glob($this->workDir . '/traffic/*') ?: []));
    }

    /** @param Options $options */
    private function check(array $options = []): int
    {
        $this->stdout = $this->stderr = '';

        return $this->command()->run([
            'base_spec' => $this->workDir . '/base/pets.json',
            'spec' => $this->workDir . '/head/pets.json',
            'traffic_dir' => $this->workDir . '/traffic',
            ...$options,
        ]);
    }

    /** @return array{int, array<string, mixed>} */
    private function checkJson(): array
    {
        $exit = $this->check(['format' => 'json']);

        return [$exit, json_decode($this->stdout, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function command(): TrafficCheckCommand
    {
        return new TrafficCheckCommand(
            function (string $message): void {
                $this->stdout .= $message;
            },
            function (string $message): void {
                $this->stderr .= $message;
            },
        );
    }
}
