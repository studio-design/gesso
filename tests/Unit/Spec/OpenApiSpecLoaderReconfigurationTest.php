<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use const JSON_THROW_ON_ERROR;

use Closure;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_map;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function json_encode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Characterization (issue #906, item A1 of the 2026-12-07 v3 design note):
 * what a validator built under one loader configuration does after the
 * loader is reconfigured. Each test pins today's outcome. Since named fix
 * F0 (item A6 #887) a reused validator matches with the current
 * configuration, exactly like a fresh one.
 *
 * Every configuration serves a spec named `svc` with one path: `/a` under
 * base path `a`, `/b` under `b`, `/c` under `c`. Under each configuration
 * the step requests that configuration's own path, so a validator that
 * matches with the current configuration always succeeds.
 */
final class OpenApiSpecLoaderReconfigurationTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        // The response validator counts evaluations into these run-level slots.
        StrictAdditionalPropertiesTracker::resetCurrent();
        SchemaBranchTracker::resetCurrent();
        $this->dir = sys_get_temp_dir() . '/gesso-loader-reconfigure-' . uniqid('', true);
        foreach (['a', 'b', 'c'] as $name) {
            mkdir("{$this->dir}/{$name}", 0o755, recursive: true);
            file_put_contents("{$this->dir}/{$name}/svc.json", json_encode([
                'openapi' => '3.0.3',
                'info' => ['title' => $name, 'version' => '1'],
                'paths' => ["/{$name}" => ['get' => ['responses' => ['200' => [
                    'description' => 'OK',
                    'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                ]]]]],
            ], JSON_THROW_ON_ERROR));
        }
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SchemaBranchTracker::resetCurrent();
        foreach (glob($this->dir . '/*/svc.json') ?: [] as $file) {
            unlink($file);
        }
        foreach (['a', 'b', 'c', ''] as $name) {
            @rmdir("{$this->dir}/{$name}");
        }
        parent::tearDown();
    }

    /** F0 (#887): a reused validator matches against the spec paths of the current base path. */
    #[Test]
    public function a_reused_validator_matches_the_current_base_paths_spec_across_a_b_a(): void
    {
        $reused = $this->validators();

        $this->assertSame([
            'a' => ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
            'b' => ['request' => 'matched /b', 'response' => 'matched /b', 'fresh' => 'matched /b'],
            'a again' => ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
        ], [
            'a' => $this->step($reused, 'a'),
            'b' => $this->step($reused, 'b'),
            'a again' => $this->step($reused, 'a'),
        ]);
    }

    /** F0 (#887): the same holds when configure() changes only the strip prefixes. */
    #[Test]
    public function a_reused_validator_uses_the_current_configured_strip_prefixes_across_a_b_a(): void
    {
        $reused = $this->validators();
        $outcomes = [];
        foreach ([[], ['/api'], []] as $i => $prefixes) {
            OpenApiSpecLoader::configure($this->dir . '/a', $prefixes);
            $outcomes[$i] = $this->outcomes($reused, ($prefixes[0] ?? '') . '/a');
        }

        $this->assertSame([
            ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
            ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
            ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
        ], $outcomes);
    }

    /**
     * F0 (#887): the same holds when setStripPrefixes() changes the prefixes.
     * Unlike configure(), it keeps the loaded specs, so a fix that drops the
     * matcher only in configure() leaves this case stale.
     */
    #[Test]
    public function a_reused_validator_uses_the_current_strip_prefixes_set_without_reconfiguring(): void
    {
        OpenApiSpecLoader::configure($this->dir . '/a');
        $reused = $this->validators();
        $outcomes = [];
        foreach ([[], ['/api'], []] as $i => $prefixes) {
            OpenApiSpecLoader::setStripPrefixes($prefixes);
            $outcomes[$i] = $this->outcomes($reused, ($prefixes[0] ?? '') . '/a');
        }

        $this->assertSame([
            ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
            ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
            ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
        ], $outcomes);
    }

    /**
     * Nested reconfiguration through today's restore seam: each level saves
     * {@see OpenApiSpecLoader::exportConfiguration()}, configures its own
     * base path and restores the saved arguments on the way out. A validator
     * first used at the outer level and one first used at the middle level
     * are both reused at every step and match with the current level's spec.
     */
    #[Test]
    public function validators_first_used_at_different_levels_match_the_current_level_when_nested(): void
    {
        OpenApiSpecLoader::configure($this->dir . '/a');
        $outer = $this->validators();
        $middle = $this->validators();
        // Only within() changes the configuration; each step observes what it left.
        $steps = ['a' => $this->outcomes($outer, '/a')];

        $this->within('b', function () use ($outer, $middle, &$steps): void {
            $steps['b'] = ['outer' => $this->outcomes($outer, '/b'), 'middle' => $this->outcomes($middle, '/b')];
            $this->within('c', function () use ($outer, $middle, &$steps): void {
                $steps['c'] = ['outer' => $this->outcomes($outer, '/c'), 'middle' => $this->outcomes($middle, '/c')];
            });
            $steps['b again'] = ['outer' => $this->outcomes($outer, '/b'), 'middle' => $this->outcomes($middle, '/b')];
        });
        $steps['a again'] = ['outer' => $this->outcomes($outer, '/a'), 'middle' => $this->outcomes($middle, '/a')];

        $matched = static fn(string $path): array => ['request' => "matched /{$path}", 'response' => "matched /{$path}", 'fresh' => "matched /{$path}"];
        $this->assertSame([
            'a' => $matched('a'),
            'b' => ['outer' => $matched('b'), 'middle' => $matched('b')],
            'c' => ['outer' => $matched('c'), 'middle' => $matched('c')],
            'b again' => ['outer' => $matched('b'), 'middle' => $matched('b')],
            'a again' => ['outer' => $matched('a'), 'middle' => $matched('a')],
        ], $steps);
    }

    /** An exception inside the inner configuration still restores the outer one; the reused validator follows both. */
    #[Test]
    public function a_reused_validator_across_a_reconfiguration_left_by_an_exception(): void
    {
        OpenApiSpecLoader::configure($this->dir . '/a');
        $reused = $this->validators();
        $this->outcomes($reused, '/a');
        $inner = null;

        try {
            $this->within('b', function () use ($reused, &$inner): never {
                $inner = $this->outcomes($reused, '/b');

                throw new RuntimeException('inside b');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(
            [
                'inner' => ['request' => 'matched /b', 'response' => 'matched /b', 'fresh' => 'matched /b'],
                'restored base path' => $this->dir . '/a',
                'after' => ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
            ],
            ['inner' => $inner, 'restored base path' => OpenApiSpecLoader::getBasePath(), 'after' => $this->outcomes($reused, '/a')],
        );
    }

    /** F0 (#887): clearCache() re-reads the spec, and a reused validator matches the paths it now declares. */
    #[Test]
    public function a_reused_validator_matches_the_reloaded_spec_after_clear_cache(): void
    {
        OpenApiSpecLoader::configure($this->dir . '/a');
        $reused = $this->validators();
        $before = $this->outcomes($reused, '/a');
        file_put_contents("{$this->dir}/a/svc.json", file_get_contents("{$this->dir}/b/svc.json"));
        OpenApiSpecLoader::clearCache();

        $this->assertSame(
            [
                'before' => ['request' => 'matched /a', 'response' => 'matched /a', 'fresh' => 'matched /a'],
                'after' => ['request' => 'matched /b', 'response' => 'matched /b', 'fresh' => 'matched /b'],
            ],
            ['before' => $before, 'after' => $this->outcomes($reused, '/b')],
        );
    }

    /** Prefixes set before any base path: kept, but invisible to the restore seam and replaced by the next configure(). */
    #[Test]
    public function strip_prefixes_set_without_a_base_path(): void
    {
        OpenApiSpecLoader::setStripPrefixes(['/api']);

        $this->assertSame(['/api'], OpenApiSpecLoader::getStripPrefixes());
        $this->assertNull(OpenApiSpecLoader::exportConfiguration());

        try {
            OpenApiSpecLoader::getBasePath();
            $this->fail('getBasePath() returned without a base path');
        } catch (InvalidOpenApiSpecException) {
        }

        OpenApiSpecLoader::configure($this->dir . '/a');
        $this->assertSame([], OpenApiSpecLoader::getStripPrefixes());
    }

    private static function describe(OpenApiValidationResult $result): string
    {
        return match ($result->outcome()) {
            OpenApiValidationOutcome::Success => 'matched ' . $result->matchedPath(),
            OpenApiValidationOutcome::Skipped => 'skipped ' . $result->matchedPath() . ': ' . $result->skipReason(),
            OpenApiValidationOutcome::Failure => implode(', ', array_map(static fn($issue): string => $issue->category . ($issue->keyword === null ? '' : '/' . $issue->keyword), $result->issues())),
        };
    }

    /** @return array{request: OpenApiRequestValidator, response: OpenApiResponseValidator} */
    private function validators(): array
    {
        return ['request' => new OpenApiRequestValidator(), 'response' => new OpenApiResponseValidator(new StrictRequiredTracker())];
    }

    /**
     * Configure base path `$name` and request `/$name`.
     *
     * @param array{request: OpenApiRequestValidator, response: OpenApiResponseValidator} $reused
     *
     * @return array{request: string, response: string, fresh: string}
     */
    private function step(array $reused, string $name): array
    {
        OpenApiSpecLoader::configure($this->dir . '/' . $name);

        return $this->outcomes($reused, '/' . $name);
    }

    /**
     * @param array{request: OpenApiRequestValidator, response: OpenApiResponseValidator} $reused
     *
     * @return array{request: string, response: string, fresh: string}
     */
    private function outcomes(array $reused, string $path): array
    {
        $request = static fn(OpenApiRequestValidator $v): OpenApiValidationResult => $v->validateWithoutRecording('svc', 'GET', $path, [], [], DecodedBody::absent());
        $response = static fn(OpenApiResponseValidator $v): OpenApiValidationResult => $v->validateWithoutRecording('svc', 'GET', $path, 200, DecodedBody::present([]), 'application/json');
        $fresh = [self::describe($request(new OpenApiRequestValidator())), self::describe($response(new OpenApiResponseValidator(new StrictRequiredTracker())))];

        return [
            'request' => self::describe($request($reused['request'])),
            'response' => self::describe($response($reused['response'])),
            // Both fresh validators agree; one entry keeps the tables short.
            'fresh' => $fresh[0] === $fresh[1] ? $fresh[0] : $fresh[0] . ' / ' . $fresh[1],
        ];
    }

    /** Save the loader's configuration, configure `$name`, run, restore in `finally`. */
    private function within(string $name, Closure $work): void
    {
        $saved = OpenApiSpecLoader::exportConfiguration();
        OpenApiSpecLoader::configure($this->dir . '/' . $name);

        try {
            $work();
        } finally {
            /** @var array{basePath: string} $saved */
            OpenApiSpecLoader::configure(...$saved);
        }
    }
}
