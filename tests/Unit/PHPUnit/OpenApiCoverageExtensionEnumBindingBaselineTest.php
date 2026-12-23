<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\EnumBindingBaselineFile;
use Studio\Gesso\Baseline\InvalidBaselineConfigurationException;
use Studio\Gesso\Exception\EnumDriftException;
use Studio\Gesso\Internal\AgentEnvironment;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Internal\EnumScanner;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\Internal\PartialRunDecision;
use Studio\Gesso\PHPUnit\OpenApiCoverageExtension;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\FlatExtensionSettings;
use Throwable;

use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function getenv;
use function putenv;
use function rewind;
use function stream_get_contents;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Issue #661: the enum binding baseline — written and checked by the
 * bootstrap enum drift scan.
 */
#[IgnoreDeprecations]
class OpenApiCoverageExtensionEnumBindingBaselineTest extends TestCase
{
    private const NS = 'Studio\\Gesso\\Tests\\Unit\\PHPUnit\\Fixture\\EnumDrift\\';
    private const CLEAN = self::NS . 'Clean\\CleanPetStatus';
    private const CLEAN_POINTER = '#/components/schemas/PetStatusEnum';
    private const DRIFTING = self::NS . 'Drifting\\DriftingNotification';

    /** @var null|resource */
    private $stderrBuffer;

    /** @var list<string> */
    private array $tempFiles = [];
    private false|string $previousTestToken = false;
    private false|string $previousSidecarToken = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousTestToken = getenv('TEST_TOKEN');
        $this->previousSidecarToken = getenv('GESSO_SIDECAR_TOKEN');
        putenv('TEST_TOKEN');
        putenv('GESSO_SIDECAR_TOKEN');
        OpenApiSpecLoader::reset();
        EnumScanner::reset();
        LegacyIdentity::resetEnvForTesting('GESSO_BASELINE_GENERATE');

        $buffer = fopen('php://memory', 'w+');
        if ($buffer === false) {
            $this->fail('Could not open in-memory buffer for STDERR capture');
        }
        $this->stderrBuffer = $buffer;
        OpenApiCoverageExtension::overrideStderrForTesting($buffer);
    }

    protected function tearDown(): void
    {
        AgentEnvironment::assume(false);
        Deprecations::resetForTesting();
        OpenApiCoverageExtension::overrideStderrForTesting(null);
        if ($this->stderrBuffer !== null) {
            fclose($this->stderrBuffer);
            $this->stderrBuffer = null;
        }
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->tempFiles = [];
        OpenApiSpecLoader::reset();
        EnumScanner::reset();
        LegacyIdentity::resetEnvForTesting('GESSO_BASELINE_GENERATE');
        putenv($this->previousTestToken === false ? 'TEST_TOKEN' : 'TEST_TOKEN=' . $this->previousTestToken);
        putenv($this->previousSidecarToken === false ? 'GESSO_SIDECAR_TOKEN' : 'GESSO_SIDECAR_TOKEN=' . $this->previousSidecarToken);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, bool, null|class-string<Throwable>, string}> */
    public static function provideAn_unlisted_binding_follows_the_stale_mode_independently_of_fail_on_driftCases(): iterable
    {
        // [stale mode, fail_on_drift, expected exception, expected GSO409 line]
        yield 'off, strict drift' => ['off', true, EnumDriftException::class, ''];
        yield 'off, lenient drift' => ['off', false, null, ''];
        yield 'note, strict drift' => ['note', true, EnumDriftException::class, '[Gesso] NOTE: [GSO409] 1 bound enum(s)'];
        yield 'note, lenient drift' => ['note', false, null, '[Gesso] NOTE: [GSO409] 1 bound enum(s)'];
        yield 'fail, strict drift' => ['fail', true, InvalidBaselineConfigurationException::class, '[Gesso] FATAL: [GSO409] 1 bound enum(s)'];
        yield 'fail, lenient drift' => ['fail', false, InvalidBaselineConfigurationException::class, '[Gesso] FATAL: [GSO409] 1 bound enum(s)'];
    }

    // ---- generation ----

    #[Test]
    public function generation_writes_the_current_bindings(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = $this->tempPath();

        $this->setupExtension('Clean', $path);

        $this->assertSame(EnumBindingBaselineFile::render([self::CLEAN => self::CLEAN_POINTER]), file_get_contents($path));
        $this->assertStringContainsString("[Gesso] Enum binding baseline written: 1 binding(s) → {$path}\n", $this->capturedStderr());
    }

    #[Test]
    public function generation_overwrites_a_corrupt_file_without_reading_it(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = $this->tempFile('{not json');

        $this->setupExtension('Clean', $path);

        $this->assertSame([self::CLEAN => self::CLEAN_POINTER], EnumBindingBaselineFile::read($path));
    }

    #[Test]
    public function generation_with_zero_bound_enums_writes_an_empty_list(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = $this->tempPath();

        $this->setupExtension('ByName', $path);

        $this->assertSame(EnumBindingBaselineFile::render([]), file_get_contents($path));
        $this->assertStringContainsString('scan matched zero bound enums', $this->capturedStderr());
    }

    #[Test]
    public function generation_keeps_the_old_file_when_strict_drift_fails_the_run(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = $this->tempFile('old');

        $this->assertThrows(EnumDriftException::class, fn() => $this->setupExtension('Drifting', $path));

        $this->assertSame('old', file_get_contents($path));
        $stderr = $this->capturedStderr();
        $this->assertStringContainsString('[Gesso] WARNING: enum binding baseline not written: enum drift fails this run', $stderr);
        $this->assertStringContainsString('[OpenAPI Enum Drift] FATAL', $stderr);
    }

    #[Test]
    public function generation_writes_through_lenient_drift(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = $this->tempPath();

        $this->setupExtension('Drifting', $path, ['enum_drift_fail_on_drift' => 'false']);

        $this->assertSame(EnumBindingBaselineFile::render([self::DRIFTING => '#/components/schemas/NotificationCodeEnum']), file_get_contents($path));
        $this->assertStringContainsString('[OpenAPI Enum Drift] WARNING', $this->capturedStderr());
    }

    #[Test]
    public function a_partial_generation_run_keeps_the_old_file_when_another_baseline_is_configured(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = $this->tempFile('old');

        $this->setupExtension('Clean', $path, ['coverage_baseline_file' => $this->tempPath()], PartialRunDecision::partial('--filter'));

        $this->assertSame('old', file_get_contents($path));
        $this->assertStringContainsString('[Gesso] WARNING: enum binding baseline not written: this is a partial run (--filter)', $this->capturedStderr());
    }

    #[Test]
    public function a_partial_generation_run_writes_when_only_the_enum_binding_baseline_is_configured(): void
    {
        // The enum scan reads every enum under the namespaces whatever
        // PHPUnit selected, so a partial run sees the full binding set.
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = $this->tempPath();

        $this->setupExtension('Clean', $path, partialRun: PartialRunDecision::partial('--filter'));

        $this->assertSame([self::CLEAN => self::CLEAN_POINTER], EnumBindingBaselineFile::read($path));
    }

    #[Test]
    public function a_failed_write_is_fatal(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = sys_get_temp_dir() . '/gesso-missing-dir-' . uniqid() . '/baseline.json';

        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension('Clean', $path));

        $this->assertStringContainsString('[Gesso] FATAL: [GSO010] Could not write enum binding baseline file', $this->capturedStderr());
    }

    #[Test]
    public function generation_under_an_agent_names_the_changed_bindings_after_the_written_line(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        AgentEnvironment::assume(true);
        $path = $this->tempPath();
        EnumBindingBaselineFile::write($path, [self::CLEAN => '#/components/schemas/Old']);

        $this->setupExtension('Clean', $path);

        $this->assertStringContainsString(
            "[Gesso] Enum binding baseline written: 1 binding(s) → {$path}\n"
            . "[Gesso] WARNING: a coding agent regenerated the enum binding baseline {$path}: 1 re-pointed (1 -> 1 bindings).\n"
            . "  GSO408 no longer reports a removed or re-pointed binding, nor GSO409 an added one:\n"
            . '  ~ ' . self::CLEAN . ': #/components/schemas/Old -> ' . self::CLEAN_POINTER . "\n",
            $this->capturedStderr(),
        );
    }

    #[Test]
    public function generation_without_an_agent_prints_only_the_written_line(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        $path = $this->tempPath();
        EnumBindingBaselineFile::write($path, [self::CLEAN => '#/components/schemas/Old']);

        $this->setupExtension('Clean', $path);

        $this->assertStringNotContainsString('coding agent', $this->capturedStderr());
    }

    #[Test]
    public function an_agent_generation_that_is_refused_or_fails_to_write_does_not_warn(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');
        AgentEnvironment::assume(true);

        $this->assertThrows(EnumDriftException::class, fn() => $this->setupExtension('Drifting', $this->tempFile('old')));
        $this->assertThrows(
            InvalidBaselineConfigurationException::class,
            fn() => $this->setupExtension('Clean', sys_get_temp_dir() . '/gesso-missing-dir-' . uniqid() . '/baseline.json'),
        );

        $this->assertStringNotContainsString('coding agent', $this->capturedStderr());
    }

    // ---- enforcement ----

    #[Test]
    public function matching_bindings_pass_quietly(): void
    {
        $summary = $this->tempPath();

        $this->setupExtension('Clean', $this->baselineFile([self::CLEAN => self::CLEAN_POINTER]), summary: $summary);

        $stderr = $this->capturedStderr();
        $this->assertStringNotContainsString('[Gesso]', $stderr);
        $this->assertStringContainsString('## :white_check_mark: OpenAPI enum drift', (string) file_get_contents($summary));
    }

    #[Test]
    public function a_listed_binding_that_is_unbound_now_is_fatal_even_with_zero_bound_enums(): void
    {
        // The Done-when case: Color bound by name, then its component went
        // away — the scan binds nothing and only prints the zero-bound NOTE.
        $color = self::NS . 'ByName\\Color';

        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension(
            'ByName',
            $this->baselineFile([$color => '#/components/schemas/Color']),
        ));

        $stderr = $this->capturedStderr();
        $this->assertStringContainsString('scan matched zero bound enums', $stderr);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO408] 1 enum binding(s) listed in the enum binding baseline no longer hold:', $stderr);
        $this->assertStringContainsString(
            "  - {$color}  ->  #/components/schemas/Color (the enum is unbound now: no component of that name carries an \"enum\" array)",
            $stderr,
        );
        $this->assertStringContainsString('GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit', $stderr);
    }

    #[Test]
    public function a_listed_binding_that_moved_to_another_component_is_fatal(): void
    {
        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension(
            'Clean',
            $this->baselineFile([self::CLEAN => '#/components/schemas/PetStatus']),
        ));

        $this->assertStringContainsString(
            '  - ' . self::CLEAN . '  ->  #/components/schemas/PetStatus (now binds to ' . self::CLEAN_POINTER . ')',
            $this->capturedStderr(),
        );
    }

    #[Test]
    public function a_listed_enum_outside_the_scan_is_fatal(): void
    {
        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension(
            'Clean',
            $this->baselineFile(['App\\Enums\\Gone' => '#/components/schemas/Gone', self::CLEAN => self::CLEAN_POINTER]),
        ));

        $stderr = $this->capturedStderr();
        $this->assertStringContainsString('[GSO408] 1 enum binding(s)', $stderr);
        $this->assertStringContainsString('  - App\\Enums\\Gone  ->  #/components/schemas/Gone (the enum was not found under enum_drift.scan_namespaces)', $stderr);
    }

    #[Test]
    public function a_lost_binding_is_fatal_even_when_drift_is_lenient(): void
    {
        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension(
            'Clean',
            $this->baselineFile(['App\\Enums\\Gone' => '#/components/schemas/Gone', self::CLEAN => self::CLEAN_POINTER]),
            ['enum_drift_fail_on_drift' => 'false'],
        ));
    }

    /** @param null|class-string<Throwable> $exception */
    #[Test]
    #[DataProvider('provideAn_unlisted_binding_follows_the_stale_mode_independently_of_fail_on_driftCases')]
    public function an_unlisted_binding_follows_the_stale_mode_independently_of_fail_on_drift(
        string $mode,
        bool $failOnDrift,
        ?string $exception,
        string $expectedLine,
    ): void {
        // DriftingNotification binds (and drifts) but the baseline is empty.
        $run = fn() => $this->setupExtension('Drifting', $this->baselineFile([]), [
            'enum_binding_baseline_stale' => $mode,
            'enum_drift_fail_on_drift' => $failOnDrift ? 'true' : 'false',
        ]);

        if ($exception === null) {
            $run();
        } else {
            $this->assertThrows($exception, $run);
        }

        $stderr = $this->capturedStderr();
        if ($expectedLine === '') {
            $this->assertStringNotContainsString('GSO409', $stderr);
        } else {
            $this->assertStringContainsString($expectedLine . ' are not listed in the enum binding baseline:', $stderr);
            $this->assertStringContainsString('  - ' . self::DRIFTING . '  ->  #/components/schemas/NotificationCodeEnum', $stderr);
        }
    }

    #[Test]
    public function a_note_is_carried_in_the_clean_step_summary_block(): void
    {
        $summary = $this->tempPath();

        $this->setupExtension('Clean', $this->baselineFile([]), summary: $summary);

        $block = (string) file_get_contents($summary);
        $this->assertStringContainsString('## :white_check_mark: OpenAPI enum drift', $block);
        $this->assertStringContainsString('[Gesso] NOTE: [GSO409]', $block);
    }

    #[Test]
    public function a_gate_failure_and_drift_share_one_step_summary_block(): void
    {
        $summary = $this->tempPath();

        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension(
            'Drifting',
            $this->baselineFile(['App\\Enums\\Gone' => '#/components/schemas/Gone', self::DRIFTING => '#/components/schemas/NotificationCodeEnum']),
            summary: $summary,
        ));

        $stderr = $this->capturedStderr();
        $this->assertStringContainsString('[GSO408]', $stderr);
        $this->assertStringContainsString('[OpenAPI Enum Drift] FATAL', $stderr);

        $block = (string) file_get_contents($summary);
        $this->assertSame(1, substr_count($block, '## '));
        $this->assertStringContainsString('## :rotating_light: FATAL OpenAPI enum binding baseline', $block);
        $this->assertStringContainsString('[GSO408]', $block);
        $this->assertStringContainsString('[OpenAPI Enum Drift] FATAL', $block);
    }

    // ---- configuration ----

    #[Test]
    public function a_corrupt_file_is_fatal(): void
    {
        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension('Clean', $this->tempFile('{"enum_binding_baseline_version": 2, "bindings": []}')));

        $this->assertStringContainsString('[Gesso] FATAL: [GSO010] baseline.enum_bindings could not be loaded: Unsupported enum_binding_baseline_version', $this->capturedStderr());
    }

    #[Test]
    public function a_missing_file_is_fatal(): void
    {
        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension('Clean', $this->tempPath()));

        $this->assertStringContainsString('baseline.enum_bindings could not be loaded: Could not read', $this->capturedStderr());
    }

    #[Test]
    public function the_baseline_needs_enum_drift_enabled(): void
    {
        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtensionWith([
            'enum_binding_baseline_file' => $this->baselineFile([]),
        ]));

        $this->assertStringContainsString('[Gesso] FATAL: [GSO901] baseline.enum_bindings is set but enum_drift.enabled is false.', $this->capturedStderr());
    }

    #[Test]
    public function the_stale_mode_without_its_file_is_fatal(): void
    {
        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtensionWith([
            'enum_binding_baseline_stale' => 'fail',
        ]));

        $stderr = $this->capturedStderr();
        $this->assertStringContainsString('baseline_stale.enum_bindings is set but no `baseline.enum_bindings` is configured.', $stderr);
    }

    #[Test]
    public function a_file_shared_with_the_coverage_baseline_is_fatal(): void
    {
        $path = $this->tempPath();

        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension('Clean', $path, ['coverage_baseline_file' => $path]));

        $this->assertStringContainsString("baseline.enum_bindings and baseline.coverage both point at {$path}.", $this->capturedStderr());
    }

    #[Test]
    public function a_file_shared_with_the_violation_baseline_is_fatal(): void
    {
        $path = $this->tempPath();

        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension('Clean', $path, ['baseline_file' => $path]));

        $this->assertStringContainsString("baseline.enum_bindings and baseline.violations both point at {$path}.", $this->capturedStderr());
    }

    #[Test]
    public function a_partial_run_still_enforces_the_baseline(): void
    {
        // The scan does not depend on the tests PHPUnit selected.
        $color = self::NS . 'ByName\\Color';

        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension(
            'ByName',
            $this->baselineFile([$color => '#/components/schemas/Color']),
            partialRun: PartialRunDecision::partial('--filter'),
        ));

        $this->assertStringContainsString('[GSO408]', $this->capturedStderr());
    }

    #[Test]
    public function generation_with_only_the_enum_binding_baseline_configured_is_allowed(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');

        $this->setupExtension('Clean', $this->tempPath());

        $this->assertStringNotContainsString('FATAL', $this->capturedStderr());
    }

    #[Test]
    public function a_paratest_worker_neither_reads_nor_evaluates_the_baseline(): void
    {
        putenv('TEST_TOKEN=2');

        $this->setupExtension('Clean', $this->tempFile('{not json'));

        $this->assertSame('', $this->capturedStderr());
    }

    #[Test]
    public function a_ci_shard_without_test_token_evaluates_the_baseline(): void
    {
        putenv('GESSO_SIDECAR_TOKEN=shard-1');

        $this->assertThrows(InvalidBaselineConfigurationException::class, fn() => $this->setupExtension('Clean', $this->tempFile('{not json')));
    }

    /**
     * @param class-string<Throwable> $exception
     * @param callable(): void $run
     */
    private function assertThrows(string $exception, callable $run): void
    {
        try {
            $run();
        } catch (Throwable $e) {
            $this->assertInstanceOf($exception, $e);

            return;
        }

        $this->fail("Expected {$exception}.");
    }

    /** @param array<string, string> $bindings */
    private function baselineFile(array $bindings): string
    {
        return $this->tempFile(EnumBindingBaselineFile::render($bindings));
    }

    private function tempFile(string $contents): string
    {
        $path = $this->tempPath();
        file_put_contents($path, $contents);

        return $path;
    }

    private function tempPath(): string
    {
        $path = sys_get_temp_dir() . '/gesso-enum-binding-baseline-' . uniqid() . '.json';
        $this->tempFiles[] = $path;

        return $path;
    }

    /** @param array<string, string> $extra */
    private function setupExtension(
        string $namespace,
        string $baselineFile,
        array $extra = [],
        ?PartialRunDecision $partialRun = null,
        ?string $summary = null,
    ): void {
        $this->setupExtensionWith([
            'enum_drift_enabled' => 'true',
            'enum_drift_scan_namespaces' => self::NS . $namespace . '\\',
            'enum_binding_baseline_file' => $baselineFile,
            ...$extra,
        ], $partialRun, $summary);
    }

    /** @param array<string, string> $parameters */
    private function setupExtensionWith(array $parameters, ?PartialRunDecision $partialRun = null, ?string $summary = null): void
    {
        (new OpenApiCoverageExtension())->setupExtension(null, FlatExtensionSettings::parameters([
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => 'enum-drift/shared',
            ...$parameters,
        ]), $summary, $partialRun);
    }

    private function capturedStderr(): string
    {
        if ($this->stderrBuffer === null) {
            return '';
        }
        rewind($this->stderrBuffer);

        return (string) stream_get_contents($this->stderrBuffer);
    }
}
