<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use const E_USER_WARNING;
use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\RuleParity\SchemaFieldLookup;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesInspector;
use Studio\Gesso\Validation\Strict\StrictRequiredSchemaWalker;

use function array_map;
use function basename;
use function bin2hex;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function restore_error_handler;
use function set_error_handler;
use function sort;
use function str_replace;
use function sys_get_temp_dir;

/**
 * `recursive-twin-cyclic` and `recursive-twin-acyclic` differ only in the back
 * references: the second writes them out for two more levels. Every reader of
 * a resolved schema must say the same about both, one level past the first.
 */
final class RecursiveSchemaReadersTest extends TestCase
{
    use RemovesDirectories;

    private const TWINS = ['recursive-twin-cyclic', 'recursive-twin-acyclic'];
    private string $dir;

    protected function setUp(): void
    {
        // The fixtures hold an unenforced `format` on purpose, for doctor.
        set_error_handler(static fn(): bool => true, E_USER_WARNING);
        $this->dir = sys_get_temp_dir() . '/gesso-twin-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        OpenApiSpecLoader::reset();
    }

    protected function tearDown(): void
    {
        TrafficRecorder::resetCurrent();
        OpenApiCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        $this->removeDir($this->dir);
        restore_error_handler();
    }

    #[Test]
    public function parameters_and_form_bodies_are_read_alike(): void
    {
        $probes = [
            // type coercion of a query parameter
            'deepObject valid' => [['filter' => ['next' => ['age' => '5']]], null, null],
            'deepObject invalid' => [['filter' => ['next' => ['age' => 'x']]], null, null],
            // which keys an exploded object claims
            'exploded object' => [['size' => '1', 'unknown' => 'x'], null, null],
            'exploded object invalid' => [['size' => 'x'], null, null],
        ];
        $bodies = [
            // a part that is an object is JSON
            'multipart valid' => [[], ['next' => '{"age":5}'], 'multipart/form-data'],
            'multipart invalid' => [[], ['next' => '{"age":"x"}'], 'multipart/form-data'],
        ];

        $verdicts = [];
        foreach (self::TWINS as $twin) {
            $this->load($twin);
            foreach ($probes as $name => [$query]) {
                $verdicts[$twin][$name] = self::verdict((new OpenApiRequestValidator())->validate('api', 'GET', '/nodes', $query, [], DecodedBody::absent(), null));
            }
            foreach ($bodies as $name => [$query, $body, $type]) {
                $verdicts[$twin][$name] = self::verdict((new OpenApiRequestValidator())->validate('api', 'POST', '/nodes', $query, [], DecodedBody::present($body), $type));
            }
        }

        $this->assertSame($verdicts['recursive-twin-acyclic'], $verdicts['recursive-twin-cyclic']);
        $this->assertSame('', $verdicts['recursive-twin-cyclic']['deepObject valid']);
        $this->assertSame('', $verdicts['recursive-twin-cyclic']['multipart valid']);
        $this->assertNotSame('', $verdicts['recursive-twin-cyclic']['deepObject invalid']);
        $this->assertNotSame('', $verdicts['recursive-twin-cyclic']['multipart invalid']);
        $this->assertNotSame('', $verdicts['recursive-twin-cyclic']['exploded object invalid']);
    }

    #[Test]
    public function the_strict_and_parity_checks_read_past_the_first_level(): void
    {
        $body = json_decode('{"next":{"next":{"extra":1}}}', false, 512, JSON_THROW_ON_ERROR);
        $found = [];
        foreach (self::TWINS as $twin) {
            $this->load($twin);
            $schema = OpenApiSpecLoader::load('api')['paths']['/nodes']['get']['responses']['200']['content']['application/json']['schema'];
            $lookup = SchemaFieldLookup::find($schema, 'next.next.age');
            $found[$twin] = [
                'extra' => json_encode(StrictAdditionalPropertiesInspector::inspect($body, $schema)),
                'rule' => [$lookup['stop'], $lookup['schema']['type'] ?? null, $lookup['schema']['maximum'] ?? null],
            ];
            // Strict required has no body to end the walk at, so it says
            // where it stopped instead.
            $lookup = StrictRequiredSchemaWalker::analyse($schema)->lookup('/next/next');
            $this->assertSame($twin === 'recursive-twin-cyclic' ? 'a recursive $ref' : null, $lookup['reason'] ?? null, $twin);
        }

        $this->assertSame($found['recursive-twin-acyclic'], $found['recursive-twin-cyclic']);
        $this->assertStringContainsString('extra', $found['recursive-twin-cyclic']['extra']);
        $this->assertSame([null, 'integer', 200], $found['recursive-twin-cyclic']['rule']);
    }

    #[Test]
    public function recorded_traffic_redacts_a_password_named_below_a_recursive_reference(): void
    {
        foreach (self::TWINS as $twin) {
            $this->load($twin);
            mkdir($this->dir . '/' . $twin);
            TrafficRecorder::setCurrent(new TrafficRecorder($this->dir . '/' . $twin));

            (new OpenApiRequestValidator())->validate('api', 'POST', '/nodes', [], [], DecodedBody::fromJsonValue(json_decode('{"next":{"next":{"pin":"SECRET"}}}')), 'application/json');

            $recorded = implode('', array_map(static fn(string $file): string => (string) file_get_contents($file), glob($this->dir . '/' . $twin . '/*') ?: []));
            $this->assertStringContainsString('pin', $recorded, $twin);
            $this->assertStringNotContainsString('SECRET', $recorded, $twin);
        }
    }

    #[Test]
    public function doctor_finds_the_same_problems(): void
    {
        $messages = [];
        foreach (self::TWINS as $twin) {
            $output = '';
            $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
                $output .= $message;
            });
            $command->run(['specs' => [__DIR__ . '/../../fixtures/specs/' . $twin . '/api.json'], 'format' => 'json']);
            $found = [];
            foreach (json_decode($output, true, 512, JSON_THROW_ON_ERROR)['issues'] as $issue) {
                // Which keyword or format, not how often the levels repeat it.
                $found[$issue['code'] . ' ' . ($issue['category'] ?? '')] = true;
            }
            $messages[$twin] = $found;
            $this->assertStringContainsString('x-sku', $output, $twin);
        }

        $this->assertSame($messages['recursive-twin-acyclic'], $messages['recursive-twin-cyclic']);
    }

    #[Test]
    public function the_coverage_gate_sees_a_change_below_a_recursive_reference(): void
    {
        foreach (['base', 'head'] as $side) {
            mkdir($this->dir . '/' . $side);
            foreach (glob(__DIR__ . '/../../fixtures/specs/recursive-twin-cyclic/*.json') ?: [] as $file) {
                copy($file, $this->dir . '/' . $side . '/' . basename($file));
            }
        }
        file_put_contents($this->dir . '/coverage.json', '{"schema_version":3,"specs":{"api":{"endpoints":[]}}}');
        $gate = function (): string {
            OpenApiSpecLoader::reset();
            $output = '';
            $write = static function (string $message) use (&$output): void {
                $output .= $message;
            };
            (new CoverageGateCommand($write, $write))->run(['base_spec' => $this->dir . '/base/api.json', 'spec' => $this->dir . '/head/api.json', 'coverage' => $this->dir . '/coverage.json', 'format' => 'text', 'invalid_options' => []]);

            return $output;
        };

        $this->assertStringContainsString('No operation changed', $gate());
        // Only `closed.json` below its own back reference changes.
        $closed = $this->dir . '/head/closed.json';
        file_put_contents($closed, str_replace('"integer"', '"number"', (string) file_get_contents($closed)));

        $this->assertStringContainsString('GET /closed', $gate());
    }

    private static function verdict(OpenApiValidationResult $result): string
    {
        $issues = array_map(static fn($issue): string => $issue->instancePath . ' ' . $issue->keyword, $result->issues());
        sort($issues);

        return $result->isValid() ? '' : implode(', ', $issues);
    }

    private function load(string $twin): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs/' . $twin);
    }
}
