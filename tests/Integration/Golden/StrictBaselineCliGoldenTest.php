<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Golden;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function realpath;
use function sprintf;

/**
 * Today's output for each strict mode, each baseline kind and each CLI
 * command (#903). Inputs a case needs (baseline files, a coverage report, a
 * base spec, a v2 `phpunit.xml`) are committed under
 * `tests/fixtures/golden/input/`; baseline files are kept under `build/` so
 * the golden file records what a run wrote or left in place.
 */
final class StrictBaselineCliGoldenTest extends GoldenOutputTestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function provideStrict_modeCases(): iterable
    {
        foreach (['required', 'additional_properties'] as $gate) {
            foreach (['run', 'per_call'] as $mode) {
                foreach (['warn', 'fail'] as $value) {
                    yield "{$gate}.{$mode}={$value}" => [$gate, $mode, $value];
                }
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function baselineKinds(): iterable
    {
        yield 'violations' => ['violations'];
        yield 'coverage' => ['coverage'];
        yield 'enum_bindings' => ['enum_bindings'];
    }

    /** @return iterable<string, array{string}> */
    public static function textAndJson(): iterable
    {
        yield 'text' => ['text'];
        yield 'json' => ['json'];
    }

    /** @return iterable<string, array{string}> */
    public static function provideStubs_from_request_examplesCases(): iterable
    {
        yield 'laravel' => ['laravel'];
        yield 'symfony' => ['symfony'];
    }

    /**
     * Each mode alone, on a run whose only contract violation is baselined,
     * so the exit code is the gate's. `--display-warnings` shows what a
     * `per_call` warning says. `per_call` accepts only `off` and `warn`; its
     * `fail` case records the configuration error.
     */
    #[Test]
    #[DataProvider('provideStrict_modeCases')]
    public function strict_mode(string $gate, string $mode, string $value): void
    {
        $this->configure(['strict' => ['required' => ['run' => 'off']]]);
        $this->configure(['strict' => [$gate => [$mode => $value]]]);
        $this->enforceBaseline('violations', 'violations-baseline.json');
        if ($gate === 'additional_properties') {
            $this->addFixtureSuite('UndocumentedFieldTest.php');
        }
        $this->phpunit(['--display-warnings']);
        $this->assertGolden(sprintf('strict/%s-%s-%s', $gate, $mode, $value));
    }

    #[Test]
    #[DataProvider('baselineKinds')]
    public function baseline_generating(string $kind): void
    {
        $this->configureBaseline($kind);
        $this->phpunit(env: ['GESSO_BASELINE_GENERATE' => '1']);
        $this->assertGolden("baseline/{$kind}-generating");
    }

    #[Test]
    #[DataProvider('baselineKinds')]
    public function baseline_enforcing(string $kind): void
    {
        $this->enforceBaseline($kind, "{$kind}-baseline.json");
        $this->phpunit();
        $this->assertGolden("baseline/{$kind}-enforcing");
    }

    /**
     * The file lists an entry the run no longer needs (for enum bindings: a
     * binding that no longer holds) and, for enum bindings, misses one that
     * does; `baseline_stale` stays at its default, `note`.
     */
    #[Test]
    #[DataProvider('baselineKinds')]
    public function baseline_stale(string $kind): void
    {
        $this->enforceBaseline($kind, "{$kind}-baseline-stale.json");
        $this->phpunit();
        $this->assertGolden("baseline/{$kind}-stale");
    }

    #[Test]
    #[DataProvider('textAndJson')]
    public function doctor(string $format): void
    {
        $this->gesso(['doctor', '--spec=' . self::spec(), '--format=' . $format]);
        $this->assertGolden("cli/doctor-{$format}");
    }

    /** `POST /pets` is new against the base spec and no test covers it. */
    #[Test]
    #[DataProvider('textAndJson')]
    public function coverage_gate(string $format): void
    {
        $this->copyInput('base.json', 'base.json');
        $this->copyInput('coverage.json', 'coverage.json');
        $this->gesso(['coverage:gate', '--base-spec=base.json', '--spec=' . self::spec(), '--coverage=coverage.json', '--format=' . $format]);
        $this->assertGolden("cli/coverage-gate-{$format}");
    }

    /** The coverage document records no spec digest, so the opt-in check fails on missing evidence. */
    #[Test]
    #[DataProvider('textAndJson')]
    public function coverage_gate_require_spec_digest(string $format): void
    {
        $this->copyInput('base.json', 'base.json');
        $this->copyInput('coverage.json', 'coverage.json');
        $this->gesso(['coverage:gate', '--base-spec=base.json', '--spec=' . self::spec(), '--coverage=coverage.json', '--require-spec-digest', '--format=' . $format]);
        $this->assertGolden("cli/coverage-gate-require-spec-digest-{$format}");
    }

    #[Test]
    #[DataProvider('textAndJson')]
    public function stubs(string $format): void
    {
        $this->copyInput('coverage.json', 'coverage.json');
        $this->gesso(['stubs', '--spec=' . self::spec(), '--coverage=coverage.json', '--output-dir=build/stubs', '--format=' . $format]);
        $this->assertGolden("cli/stubs-{$format}");
    }

    /**
     * Request examples (#696): media-type `examples`, schema `examples`, and
     * an operation with none, which keeps its placeholders.
     */
    #[Test]
    #[DataProvider('provideStubs_from_request_examplesCases')]
    public function stubs_from_request_examples(string $adapter): void
    {
        $this->copyInput('stubs-examples.json', 'stubs-examples.json');
        $this->gesso(['stubs', '--spec=stubs-examples.json', '--adapter=' . $adapter, '--output-dir=build/stubs']);
        $this->assertGolden("cli/stubs-examples-{$adapter}");
    }

    /** The head file gained one entry. */
    #[Test]
    #[DataProvider('textAndJson')]
    public function baseline_diff(string $format): void
    {
        $this->copyInput('violations-baseline.json', 'base.json');
        $this->copyInput('violations-baseline-stale.json', 'head.json');
        $this->gesso(['baseline:diff', '--base=base.json', '--head=head.json', '--format=' . $format]);
        $this->assertGolden("cli/baseline-diff-{$format}");
    }

    #[Test]
    #[DataProvider('textAndJson')]
    public function explain(string $format): void
    {
        $this->gesso(['explain', 'GSO212', '--format=' . $format]);
        $this->assertGolden("cli/explain-{$format}");
    }

    /** A v2 `phpunit.xml` whose extension parameters move to `gesso.php`. */
    #[Test]
    #[DataProvider('textAndJson')]
    public function config_migrate(string $format): void
    {
        $this->copyInput('phpunit-v2.xml', 'phpunit.xml');
        $this->gesso(['config:migrate', '--format=' . $format]);
        $this->assertGolden("cli/config-migrate-{$format}");
    }

    /**
     * Its own spec: generated strings come from fakerphp/faker when it is
     * installed, and faker 1.23 (the lowest-deps CI job) and 1.24 produce
     * different strings for the same seed. `fuzz.json` holds only `const`
     * and single-value `enum` leaves, so its bytes do not depend on faker.
     */
    #[Test]
    public function fuzz_export(): void
    {
        $this->copyInput('fuzz.json', 'fuzz.json');
        $this->gesso(['fuzz:export', '--spec=fuzz.json', '--cases=2', '--format=json']);
        $this->assertGolden('cli/fuzz-export-json');
    }

    /** From a real run: the strict findings and the test index of the suite become the Overlay's evidence. */
    #[Test]
    public function suggest(): void
    {
        $this->configure([
            'strict' => ['additional_properties' => ['run' => 'warn']],
            'coverage' => ['test_index' => true],
        ]);
        $this->enforceBaseline('violations', 'violations-baseline.json');
        $this->addFixtureSuite('UndocumentedFieldTest.php');
        $this->phpunit();
        $this->gesso(['suggest', '--spec=' . self::spec(), '--coverage=build/coverage.json', '--output-file=build/overlay.json']);
        $this->assertGolden('cli/suggest-json');
    }

    #[Test]
    public function phpstan_aliases(): void
    {
        $this->gesso(['phpstan:aliases', '--spec=' . self::spec(), '--output-file=build/aliases.neon']);
        $this->assertGolden('cli/phpstan-aliases-neon');
    }

    private static function spec(): string
    {
        return (string) realpath(__DIR__ . '/../../fixtures/golden/golden.json');
    }

    /**
     * The coverage baseline is evaluated only on a clean run, so its cases
     * also baseline the fixture's one contract violation.
     */
    private function enforceBaseline(string $kind, string $input): void
    {
        $this->configureBaseline($kind);
        $this->copyInput($input, "build/{$kind}-baseline.json");
        if ($kind === 'coverage') {
            $this->configureBaseline('violations');
            $this->copyInput('violations-baseline.json', 'build/violations-baseline.json');
        }
    }

    private function configureBaseline(string $kind): void
    {
        $this->configure(['baseline' => [$kind => "build/{$kind}-baseline.json"]]);
        if ($kind === 'enum_bindings') {
            $this->configure(['enum_drift' => [
                'enabled' => true,
                'scan_namespaces' => ['Studio\Gesso\Tests\Integration\Fixture\Golden\Enums'],
            ]]);
        }
    }
}
