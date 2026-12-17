<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\CoverageSidecarReader;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Exception\SpecFileNotFoundException;
use Studio\Gesso\Internal\PartialRunDecision;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictRequiredMode;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function copy;
use function getenv;
use function glob;
use function is_dir;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function putenv;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

class CoverageReportSubscriberStrictRequiredTest extends TestCase
{
    private const SPEC_NAME = 'under-described';
    private ?string $previousTestToken = null;
    private string $tmpSidecarDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');

        $current = getenv('TEST_TOKEN');
        $this->previousTestToken = $current === false ? null : $current;
        putenv('TEST_TOKEN');

        $this->tmpSidecarDir = sys_get_temp_dir() . '/openapi-strict-worker-' . uniqid('', true);
        mkdir($this->tmpSidecarDir, 0o755, recursive: true);
    }

    protected function tearDown(): void
    {
        if ($this->previousTestToken === null) {
            putenv('TEST_TOKEN');
        } else {
            putenv('TEST_TOKEN=' . $this->previousTestToken);
        }
        StrictRequiredTracker::current()->resetOn();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        if (is_dir($this->tmpSidecarDir)) {
            $entries = glob($this->tmpSidecarDir . '/*') ?: [];
            foreach ($entries as $entry) {
                @unlink($entry);
            }
            @rmdir($this->tmpSidecarDir);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{list<string>}> */
    public static function provideGate_reads_the_spec_loaded_during_the_runCases(): iterable
    {
        yield 'nothing to report' => [[]];
        yield 'a report is rendered' => [[self::SPEC_NAME]];
    }

    #[Test]
    public function off_mode_does_not_invoke_asserter(): void
    {
        StrictRequiredTracker::current()->recordOn(self::SPEC_NAME, 'PUT', '/signed-url', '200', 'application/json', ['/' => ['expires', 'signed_url', 'url']]);

        $stderr = '';
        $subscriber = $this->makeSubscriber(
            mode: StrictRequiredMode::Off,
            stderr: $stderr,
            exitCode: $exitCode,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame('', $stderr);
        $this->assertNull($exitCode);
    }

    #[Test]
    public function warn_mode_writes_diagnostic_but_does_not_exit(): void
    {
        StrictRequiredTracker::current()->recordOn(self::SPEC_NAME, 'PUT', '/signed-url', '200', 'application/json', ['/' => ['expires', 'signed_url', 'url']]);

        $stderr = '';
        $exitCode = null;
        $subscriber = $this->makeSubscriber(
            mode: StrictRequiredMode::Warn,
            stderr: $stderr,
            exitCode: $exitCode,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode, 'warn mode must not exit');
        $this->assertStringContainsString('[OpenAPI Strict Required] WARNING', $stderr);
        $this->assertStringContainsString('PUT /signed-url', $stderr);
        $this->assertStringContainsString('expires', $stderr);
    }

    #[Test]
    public function warn_mode_message_contains_nested_pointer_for_array_element_drift(): void
    {
        // Pin the renderer's nested-pointer surface: when the asserter
        // generates a drift at `/items[*]`, the stderr block must include
        // `application/json:/items[*]` and the missing keys, so reviewers
        // can grep CI output for the specific under-described path.
        StrictRequiredTracker::current()->recordOn(self::SPEC_NAME, 'GET', '/catalog', '200', 'application/json', [
            '/' => ['items'],
            '/items[*]' => ['created_at', 'id'],
        ]);

        $stderr = '';
        $exitCode = null;
        $subscriber = $this->makeSubscriber(
            mode: StrictRequiredMode::Warn,
            stderr: $stderr,
            exitCode: $exitCode,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode);
        $this->assertStringContainsString('[OpenAPI Strict Required] WARNING', $stderr);
        $this->assertStringContainsString('GET /catalog  200  application/json:/items[*]', $stderr);
        $this->assertStringContainsString('created_at', $stderr);
    }

    #[Test]
    public function fail_mode_invokes_exit_handler_with_one(): void
    {
        StrictRequiredTracker::current()->recordOn(self::SPEC_NAME, 'PUT', '/signed-url', '200', 'application/json', ['/' => ['expires', 'signed_url', 'url']]);

        $stderr = '';
        $exitCode = null;
        $subscriber = $this->makeSubscriber(
            mode: StrictRequiredMode::Fail,
            stderr: $stderr,
            exitCode: $exitCode,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame(1, $exitCode, 'fail mode must request exit(1)');
        $this->assertStringContainsString('[OpenAPI Strict Required] FATAL', $stderr);
    }

    #[Test]
    public function no_drift_in_warn_mode_emits_nothing(): void
    {
        StrictRequiredTracker::current()->recordOn(self::SPEC_NAME, 'GET', '/users/{id}', '200', 'application/json', ['/' => ['id', 'name']]);

        $stderr = '';
        $exitCode = null;
        $subscriber = $this->makeSubscriber(
            mode: StrictRequiredMode::Warn,
            stderr: $stderr,
            exitCode: $exitCode,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame('', $stderr);
        $this->assertNull($exitCode);
    }

    #[Test]
    public function worker_mode_writes_strict_required_observations_to_sidecar(): void
    {
        // Worker branch must export strict_required observations alongside
        // coverage so the merge CLI can aggregate across paratest workers
        // and assert the gate. Without this the gate is silent-pass in CI.
        putenv('TEST_TOKEN=2');
        StrictRequiredTracker::current()->recordOn(
            self::SPEC_NAME,
            'PUT',
            '/signed-url',
            '200',
            'application/json',
            ['/' => ['expires', 'signed_url', 'url']],
        );

        $stderr = '';
        $subscriber = $this->makeSubscriberWithSidecarDir(
            mode: StrictRequiredMode::Warn,
            stderr: $stderr,
            exitCode: $exitCode,
            sidecarDir: $this->tmpSidecarDir,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        // Legacy NOTE must be gone — workers now contribute to the gate.
        $this->assertStringNotContainsString('[OpenAPI Strict Required] NOTE', $stderr);
        $this->assertStringNotContainsString('issue #226', $stderr);
        $this->assertNull($exitCode);

        $payloads = CoverageSidecarReader::readDir($this->tmpSidecarDir);
        $this->assertCount(1, $payloads);
        $parsed = CoverageSidecarEnvelope::parse($payloads[0]);
        $this->assertNotNull($parsed['strictRequired']);
        $observations = $parsed['strictRequired']['observations'] ?? null;
        $this->assertIsArray($observations);
        $this->assertArrayHasKey(self::SPEC_NAME, $observations);
        $row = $observations[self::SPEC_NAME]['PUT /signed-url']['200:application/json'];
        $this->assertSame(1, $row['hits']);
        $this->assertSame(
            ['/' => ['expires', 'signed_url', 'url']],
            $row['pointers'],
        );
    }

    #[Test]
    public function worker_mode_writes_envelope_even_when_strict_required_is_off(): void
    {
        // Workers export observations unconditionally so the merge CLI can
        // decide at aggregation time whether to assert. This keeps mode
        // changes a single-knob operation without per-worker reruns.
        putenv('TEST_TOKEN=3');
        StrictRequiredTracker::current()->recordOn(
            self::SPEC_NAME,
            'PUT',
            '/signed-url',
            '200',
            'application/json',
            ['/' => ['expires', 'signed_url', 'url']],
        );

        $stderr = '';
        $subscriber = $this->makeSubscriberWithSidecarDir(
            mode: StrictRequiredMode::Off,
            stderr: $stderr,
            exitCode: $exitCode,
            sidecarDir: $this->tmpSidecarDir,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame('', $stderr);
        $payloads = CoverageSidecarReader::readDir($this->tmpSidecarDir);
        $this->assertCount(1, $payloads);
        $parsed = CoverageSidecarEnvelope::parse($payloads[0]);
        $this->assertNotNull($parsed['strictRequired']);
        $this->assertArrayHasKey(self::SPEC_NAME, $parsed['strictRequired']['observations']);
    }

    #[Test]
    public function partial_run_skips_gate_with_note(): void
    {
        StrictRequiredTracker::current()->recordOn(self::SPEC_NAME, 'PUT', '/signed-url', '200', 'application/json', ['/' => ['expires', 'signed_url', 'url']]);

        $stderr = '';
        $exitCode = null;
        $subscriber = new CoverageReportSubscriber(
            specs: [self::SPEC_NAME],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: null,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            partialRun: PartialRunDecision::fromSignals(
                hasCliArguments: true,
                hasFilter: true,
                hasExcludeFilter: false,
                hasGroups: false,
                hasExcludeGroups: false,
                includeTestSuites: [],
                excludeTestSuites: [],
                hasTestsCovering: false,
                hasTestsUsing: false,
                hasTestsRequiringPhpExtension: false,
            ),
            strictRequiredMode: StrictRequiredMode::Fail,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode, 'partial run must not fail-fast the gate');
        $this->assertStringContainsString('[OpenAPI Strict Required] NOTE', $stderr);
        $this->assertStringContainsString('skipped on partial runs', $stderr);
        $this->assertStringNotContainsString('FATAL', $stderr);
    }

    #[Test]
    public function unresolved_groups_emit_diagnostic_note(): void
    {
        // Record an observation that the asserter cannot resolve (GET on a
        // path that only declares PUT).
        StrictRequiredTracker::current()->recordOn(self::SPEC_NAME, 'GET', '/signed-url', '200', 'application/json', ['/' => ['expires']]);

        $stderr = '';
        $subscriber = $this->makeSubscriber(
            mode: StrictRequiredMode::Warn,
            stderr: $stderr,
            exitCode: $exitCode,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertStringContainsString('NOTE: 1 observation group(s) had no matching response schema', $stderr);
        $this->assertStringContainsString('GET /signed-url', $stderr);
        $this->assertStringNotContainsString('WARNING', $stderr);
    }

    /**
     * Issue #727: the gate reads the spec the run already loaded. Deleting
     * the file after that load makes a second load fail, so the drift block
     * can only come from the cached document.
     *
     * @param list<string> $specs
     */
    #[Test]
    #[DataProvider('provideGate_reads_the_spec_loaded_during_the_runCases')]
    public function gate_reads_the_spec_loaded_during_the_run(array $specs): void
    {
        $specFile = $this->tmpSidecarDir . '/' . self::SPEC_NAME . '.json';
        copy(__DIR__ . '/../../fixtures/specs/' . self::SPEC_NAME . '.json', $specFile);
        OpenApiSpecLoader::configure($this->tmpSidecarDir);
        OpenApiSpecLoader::load(self::SPEC_NAME);
        unlink($specFile);

        StrictRequiredTracker::current()->recordOn(self::SPEC_NAME, 'PUT', '/signed-url', '200', 'application/json', ['/' => ['expires', 'signed_url', 'url']]);

        $stderr = '';
        $subscriber = $this->makeSubscriber(
            mode: StrictRequiredMode::Warn,
            stderr: $stderr,
            exitCode: $exitCode,
            specs: $specs,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertStringContainsString('[OpenAPI Strict Required] WARNING', $stderr);
        $this->assertStringNotContainsString('spec failed to load', $stderr);

        // The cache is still freed once the gates have run.
        $this->expectException(SpecFileNotFoundException::class);
        OpenApiSpecLoader::load(self::SPEC_NAME);
    }

    /**
     * @param list<string> $specs
     *
     * @param-out null|int $exitCode
     * @param-out string $stderr
     */
    private function makeSubscriber(
        StrictRequiredMode $mode,
        string &$stderr,
        ?int &$exitCode,
        array $specs = [self::SPEC_NAME],
    ): CoverageReportSubscriber {
        $exitCode = null;

        return new CoverageReportSubscriber(
            specs: $specs,
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: null,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            strictRequiredMode: $mode,
        );
    }

    /**
     * @param-out null|int $exitCode
     * @param-out string $stderr
     */
    private function makeSubscriberWithSidecarDir(
        StrictRequiredMode $mode,
        string &$stderr,
        ?int &$exitCode,
        string $sidecarDir,
    ): CoverageReportSubscriber {
        $exitCode = null;

        return new CoverageReportSubscriber(
            specs: [self::SPEC_NAME],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $sidecarDir,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            strictRequiredMode: $mode,
        );
    }

    private function fakeExecutionFinished(): ExecutionFinished
    {
        return (new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor();
    }
}
