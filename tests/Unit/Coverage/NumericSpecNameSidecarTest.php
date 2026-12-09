<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_keys;
use function array_map;
use function implode;
use function json_decode;
use function json_encode;

/**
 * A spec file named `0.json` gives the spec name "0". PHP stores it as an
 * integer array key, so a spec-keyed map holding only "0" (or "0", "1", …) is
 * a list and `json_encode()` writes it as a JSON array (issue #916).
 */
class NumericSpecNameSidecarTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(): object, string, list<string>}>
     */
    public static function trackers(): iterable
    {
        foreach ([['0'], ['0', '1'], ['1']] as $specs) {
            $suffix = ' [' . implode(',', $specs) . ']';
            yield 'coverage' . $suffix => [static function () use ($specs): OpenApiCoverageTracker {
                $tracker = new OpenApiCoverageTracker();
                foreach ($specs as $spec) {
                    $tracker->recordResponseOn($spec, 'GET', '/pets', '200', 'application/json', schemaValidated: true);
                    $tracker->recordAttributeSkipOn($spec, null, null, 'skipped');
                }

                return $tracker;
            }, 'coverage', $specs];
            yield 'strictRequired' . $suffix => [static function () use ($specs): StrictRequiredTracker {
                $tracker = new StrictRequiredTracker();
                foreach ($specs as $spec) {
                    $tracker->recordOn($spec, 'GET', '/pets', '200', 'application/json', ['/' => ['id']]);
                }

                return $tracker;
            }, 'strictRequired', $specs];
            yield 'strictAdditionalProperties' . $suffix => [static function () use ($specs): StrictAdditionalPropertiesTracker {
                $tracker = new StrictAdditionalPropertiesTracker();
                foreach ($specs as $spec) {
                    $tracker->recordOn($spec, 'GET', '/pets', '200', 'application/json', ['/extra' => 'extra']);
                }

                return $tracker;
            }, 'strictAdditionalProperties', $specs];
            yield 'sdkExercise' . $suffix => [static function () use ($specs): SdkExerciseCoverageTracker {
                $tracker = new SdkExerciseCoverageTracker();
                foreach ($specs as $spec) {
                    $tracker->recordOn($spec, 'GET', '/pets', '200', 'application/json');
                }

                return $tracker;
            }, 'sdkExercise', $specs];
        }
    }

    /**
     * @param Closure(): object $worker
     * @param list<string> $specs
     */
    #[Test]
    #[DataProvider('trackers')]
    public function a_numeric_spec_name_is_written_as_an_object_and_merges_back(Closure $worker, string $half, array $specs): void
    {
        /** @var OpenApiCoverageTracker|SdkExerciseCoverageTracker|StrictAdditionalPropertiesTracker|StrictRequiredTracker $tracker */
        $tracker = $worker();
        $json = json_encode(CoverageSidecarEnvelope::build(
            coverageState: $tracker instanceof OpenApiCoverageTracker ? $tracker->exportStateOn() : (new OpenApiCoverageTracker())->exportStateOn(),
            strictRequiredState: $tracker instanceof StrictRequiredTracker ? $tracker->exportStateOn() : null,
            strictAdditionalPropertiesState: $tracker instanceof StrictAdditionalPropertiesTracker ? $tracker->exportStateOn() : null,
            sdkExerciseState: $tracker instanceof SdkExerciseCoverageTracker ? $tracker->exportStateOn() : null,
        ), JSON_THROW_ON_ERROR);

        foreach (self::specKeyedMaps($json, $half) as $key => $map) {
            $this->assertInstanceOf(stdClass::class, $map, "{$half}.{$key} must be a JSON object");
            $this->assertSame($specs, array_map(strval(...), array_keys((array) $map)));
        }

        $merged = self::importInto($tracker, $half, $json);
        $this->assertSame(
            json_encode($tracker->exportStateOn()),
            json_encode($merged->exportStateOn()),
        );
    }

    /**
     * Released writers (2.7 through 3.0.0-beta.3) exported plain arrays, so a
     * numeric spec name reached the sidecar as a JSON list. The merge step of
     * a newer version must still read it.
     *
     * @param Closure(): object $worker
     * @param list<string> $specs
     */
    #[Test]
    #[DataProvider('trackers')]
    public function a_list_shaped_map_from_a_released_writer_still_merges(Closure $worker, string $half, array $specs): void
    {
        /** @var OpenApiCoverageTracker|SdkExerciseCoverageTracker|StrictAdditionalPropertiesTracker|StrictRequiredTracker $tracker */
        $tracker = $worker();
        $json = self::releasedSidecarJson($half, $tracker->exportStateOn());
        if ($specs[0] === '0') {
            foreach (self::specKeyedMaps($json, $half) as $key => $map) {
                $this->assertIsArray($map, "the fixture must reproduce the released list shape of {$half}.{$key}");
            }
        }

        $merged = self::importInto($tracker, $half, $json);
        $this->assertSame(
            json_encode($tracker->exportStateOn()),
            json_encode($merged->exportStateOn()),
        );
    }

    /**
     * @return array<string, mixed> the spec-keyed maps of one half, decoded without `assoc`
     */
    private static function specKeyedMaps(string $json, string $half): array
    {
        $envelope = json_decode($json, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $envelope);
        $state = $envelope->{$half};
        self::assertInstanceOf(stdClass::class, $state);
        $keys = $half === 'coverage' ? ['specs', 'attributeSkips'] : ['observations'];
        $maps = [];
        foreach ($keys as $key) {
            $maps[$key] = $state->{$key};
        }

        return $maps;
    }

    /**
     * The envelope a released writer produced: the tracker state encoded
     * as-is, without the object cast.
     *
     * @param array<string, mixed> $state
     */
    private static function releasedSidecarJson(string $half, array $state): string
    {
        $envelope = ['envelopeVersion' => CoverageSidecarEnvelope::ENVELOPE_VERSION, 'coverage' => ['version' => 1, 'specs' => []]];
        $envelope[$half] = $state;
        if ($half !== 'coverage') {
            $envelope['coverage'] = (new OpenApiCoverageTracker())->exportStateOn();
        }

        return json_encode($envelope, JSON_THROW_ON_ERROR);
    }

    private static function importInto(
        OpenApiCoverageTracker|SdkExerciseCoverageTracker|StrictAdditionalPropertiesTracker|StrictRequiredTracker $worker,
        string $half,
        string $json,
    ): OpenApiCoverageTracker|SdkExerciseCoverageTracker|StrictAdditionalPropertiesTracker|StrictRequiredTracker {
        $wire = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($wire);
        /** @var array<string, mixed> $wire */
        $state = CoverageSidecarEnvelope::parse($wire)[$half];
        self::assertIsArray($state);
        $merged = new ($worker::class)();
        $merged->importStateOn($state);

        return $merged;
    }
}
