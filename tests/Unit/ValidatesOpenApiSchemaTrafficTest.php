<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\CreatesTestResponse;

use function array_map;
use function bin2hex;
use function explode;
use function file_get_contents;
use function glob;
use function json_decode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function trim;
use function unlink;

require_once __DIR__ . '/../Helpers/LaravelConfigMock.php';

/** Issue #779: what the Laravel trait hands the traffic recorder. */
class ValidatesOpenApiSchemaTrafficTest extends TestCase
{
    use CreatesTestResponse;
    use ValidatesOpenApiSchema;
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        $this->dir = sys_get_temp_dir() . '/gesso-traffic-laravel-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700);
        TrafficRecorder::setCurrent(new TrafficRecorder($this->dir));
    }

    protected function tearDown(): void
    {
        TrafficRecorder::resetCurrent();
        ViolationBaselineCollector::resetCurrent();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function a_non_json_response_body_is_recorded_as_present(): void
    {
        $this->assertOpenApiResponse($this->makeTestResponse('hello', 200, ['Content-Type' => 'text/plain']), HttpMethod::GET, '/items');

        $this->assertSame([['present' => true, 'omitted' => 'media_type']], array_map(static fn(array $record): mixed => $record['body'], $this->records()));
    }

    #[Test]
    public function a_baselined_decode_failure_is_not_recorded(): void
    {
        ViolationBaselineCollector::setCurrent(new ViolationBaselineCollector());

        $this->assertOpenApiResponse($this->makeTestResponse('{bad', 200, ['Content-Type' => 'application/json']), HttpMethod::GET, '/items');

        $this->assertSame([], $this->records());
    }

    protected function openApiSpec(): string
    {
        return 'traffic-recorder';
    }

    /** @return list<array<string, mixed>> */
    private function records(): array
    {
        $files = glob($this->dir . '/traffic-*.jsonl') ?: [];
        if ($files === []) {
            return [];
        }

        return array_map(
            static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim((string) file_get_contents($files[0]))),
        );
    }
}
