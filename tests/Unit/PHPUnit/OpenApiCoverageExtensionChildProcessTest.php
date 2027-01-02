<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\Fuzz\SchemaValueValidator;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\PHPUnit\OpenApiCoverageExtension;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\FlatExtensionSettings;
use Studio\Gesso\Validation\Request\AcknowledgedSecuritySchemes;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesPerCallChecker;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredPerCallChecker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\DiscriminatorEnforcement;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;
use Studio\Gesso\ValidationOutput;

use function array_map;
use function bin2hex;
use function fopen;
use function getenv;
use function json_decode;
use function putenv;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Issue #865: a process-isolated test's child process applies what the
 * parent resolved, without reading gesso.php again. These tests stand in for
 * the child by resetting every switch to its fresh-process default.
 */
final class OpenApiCoverageExtensionChildProcessTest extends TestCase
{
    private string $baselineFile = '';
    private string $trafficDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->baselineFile = (string) tempnam(sys_get_temp_dir(), 'gesso-child-baseline-');
        $baseline = new ViolationBaseline();
        $baseline->add(new ViolationFingerprint('refs-valid', 'GET', '/a', '200', null, 'response.body', '', 'type'));
        ViolationBaselineFile::write($this->baselineFile, $baseline);
        $this->trafficDir = sys_get_temp_dir() . '/gesso-child-traffic-' . bin2hex(random_bytes(6));
        OpenApiCoverageExtension::overrideStderrForTesting(fopen('php://memory', 'w+') ?: null);
    }

    protected function tearDown(): void
    {
        $this->resetToFreshProcess();
        OpenApiCoverageExtension::overrideStderrForTesting(null);
        putenv('GESSO_CHILD_PROCESS');
        @unlink($this->baselineFile);
        @rmdir($this->trafficDir);
        parent::tearDown();
    }

    #[Test]
    public function a_child_process_ends_up_with_the_parents_settings(): void
    {
        $this->setUpParent([
            'strip_prefixes' => '/api',
            'validation_output' => 'json',
            'baseline_file' => $this->baselineFile,
            'strict_required' => 'warn',
            'strict_required_per_call' => 'warn',
            'strict_additional_properties_per_call' => 'warn',
            'schema_branches' => true,
            'test_index' => true,
            'enforce_discriminator' => false,
            'acknowledged_unvalidatable_schemes' => 'legacy',
            'max_errors' => '3',
            'skip_response_codes' => '5\d\d',
            'skip_request_validation_response_codes' => '4\d\d',
            'default_spec' => 'refs-valid',
            'redact_names' => 'X-Token',
            'fuzz_cache_memory_mb' => '7',
            'schema_cache_kb' => '64',
            'spec_cache_dir' => '/elsewhere',
            'traffic_dir' => $this->trafficDir,
        ]);
        $parent = $this->snapshot();

        $this->resetToFreshProcess();
        $this->assertNotSame($parent, $this->snapshot(), 'the reset must reach every switch for the comparison to mean anything');
        $this->applyChildSettings();

        $this->assertSame($parent, $this->snapshot());
    }

    #[Test]
    public function a_child_process_of_a_default_run_changes_nothing_but_the_tracker_recording(): void
    {
        $this->setUpParent([]);
        $parent = $this->snapshot();

        $this->resetToFreshProcess();
        $this->applyChildSettings();

        $this->assertSame($parent, $this->snapshot());
    }

    #[Test]
    public function a_child_process_of_a_generation_run_collects(): void
    {
        putenv('GESSO_BASELINE_GENERATE=1');

        try {
            $this->setUpParent(['baseline_file' => $this->baselineFile]);
        } finally {
            LegacyIdentity::resetEnvForTesting('GESSO_BASELINE_GENERATE');
        }

        $this->resetToFreshProcess();
        $this->applyChildSettings();

        $this->assertNotNull(ViolationBaselineCollector::current());
        $this->assertNull(ViolationBaselineEnforcer::current());
    }

    /**
     * @param array<string, bool|list<string>|string> $settings
     */
    private function setUpParent(array $settings): void
    {
        (new OpenApiCoverageExtension())->setupExtension(null, FlatExtensionSettings::parameters($settings + [
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => 'refs-valid',
        ]), null);
    }

    private function applyChildSettings(): void
    {
        $settings = json_decode((string) getenv('GESSO_CHILD_PROCESS'), true);
        $this->assertIsArray($settings);
        (new ReflectionMethod(OpenApiCoverageExtension::class, 'applyChildSettings'))->invoke(null, $settings);
    }

    private function resetToFreshProcess(): void
    {
        OpenApiSpecLoader::reset();
        ValidationOutput::reset();
        ValidationPolicyDefaults::reset();
        DiscriminatorEnforcement::reset();
        AcknowledgedSecuritySchemes::reset();
        StrictRequiredPerCallChecker::reset();
        StrictAdditionalPropertiesPerCallChecker::reset();
        SchemaValueValidator::configureCacheMemory(null);
        SchemaValidatorRunner::configureSharedBudget(null);
        YamlDocumentCache::configure(false);
        RunState::slots()->traffic = null;
        ViolationBaselineEnforcer::resetCurrent();
        ViolationBaselineCollector::resetCurrent();
        OpenApiCoverageTracker::resetCurrent();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        SchemaBranchTracker::resetCurrent();
        TestIndexTracker::resetCurrent();
        RunState::slots()->childDiagnostics = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $statics = [];
        foreach ([
            ValidationOutput::class,
            ValidationPolicyDefaults::class,
            DiscriminatorEnforcement::class,
            AcknowledgedSecuritySchemes::class,
            StrictRequiredPerCallChecker::class,
            StrictAdditionalPropertiesPerCallChecker::class,
        ] as $class) {
            $statics[$class] = (new ReflectionClass($class))->getStaticProperties();
        }
        $statics[SchemaValueValidator::class] = (new ReflectionClass(SchemaValueValidator::class))->getStaticPropertyValue('maxCachedBytes');
        $statics[SchemaValidatorRunner::class] = (new ReflectionClass(SchemaValidatorRunner::class))->getStaticPropertyValue('maxSharedBytes');
        $traffic = RunState::slots()->traffic;

        return $statics + [
            'yamlCache' => YamlDocumentCache::directory(),
            'basePath' => OpenApiSpecLoader::exportConfiguration()['basePath'] ?? null,
            'stripPrefixes' => OpenApiSpecLoader::getStripPrefixes(),
            'recording' => [
                StrictRequiredTracker::current()->isRecording(),
                StrictAdditionalPropertiesTracker::current()->isRecording(),
                SchemaBranchTracker::current()->isRecording(),
                RunState::slots()->testIndex?->isRecording() ?? false,
            ],
            'enforced' => array_map(
                static fn(ViolationFingerprint $fingerprint): string => $fingerprint->key(),
                ViolationBaselineEnforcer::current()?->baseline()->sorted() ?? [],
            ),
            'collecting' => ViolationBaselineCollector::current() !== null,
            'trafficDir' => $traffic === null ? null : (new ReflectionClass($traffic))->getProperty('dir')->getValue($traffic),
        ];
    }
}
