<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Symfony;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Symfony\OpenApiAssertions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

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

/** Issue #779: what the Symfony adapter hands the traffic recorder. */
#[OpenApiSpec('traffic-recorder')]
final class OpenApiAssertionsTrafficTest extends TestCase
{
    use OpenApiAssertions;
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        $this->dir = sys_get_temp_dir() . '/gesso-traffic-symfony-' . bin2hex(random_bytes(6));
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
        $this->assertOpenApiResponse(new Response('hello', 200, ['Content-Type' => 'text/plain']), Request::create('/items'));
        $this->assertOpenApiResponse(new Response('', 200, ['Content-Type' => 'text/plain']), Request::create('/items'));

        $this->assertSame([
            ['present' => true, 'omitted' => 'media_type'],
            ['present' => false],
        ], array_map(static fn(array $record): mixed => $record['body'], $this->records()));
    }

    #[Test]
    public function a_baselined_decode_failure_is_not_recorded(): void
    {
        ViolationBaselineCollector::setCurrent(new ViolationBaselineCollector());

        $this->assertOpenApiResponse(new Response('{bad', 200, ['Content-Type' => 'application/json']), Request::create('/items'));
        $this->assertOpenApiRequest(Request::create('/login', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{bad'));

        $this->assertSame([], $this->records());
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
