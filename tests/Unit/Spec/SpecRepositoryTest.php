<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use const JSON_THROW_ON_ERROR;

use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\RemoteSpecSource;
use Studio\Gesso\Spec\SpecRepository;

use function array_map;
use function file_put_contents;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function is_file;
use function json_encode;
use function mkdir;
use function rmdir;
use function serialize;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function unserialize;

final class SpecRepositoryTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        $this->dir = sys_get_temp_dir() . '/gesso-spec-repository-' . uniqid('', true);
        mkdir($this->dir);
        file_put_contents($this->dir . '/svc.json', <<<'JSON'
            {
                "openapi": "3.1.0",
                "info": {"title": "svc", "version": "1"},
                "paths": {"/pets": {"get": {"responses": {"200": {"description": "OK"}}}}},
                "webhooks": {"newPet": {"post": {"responses": {"200": {"description": "OK"}}}}},
                "components": {"schemas": {"Color": {"enum": {"0": "red"}}}}
            }
            JSON);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        if (is_file($this->dir . '/svc.json')) {
            unlink($this->dir . '/svc.json');
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /** PHPUnit's static backup leaves a whole object out of the snapshot when any part of it cannot be serialized. */
    #[Test]
    public function a_filled_repository_survives_serialization_whole(): void
    {
        $repository = new SpecRepository(
            $this->dir,
            ['/api'],
            allowedRemoteRefHosts: ['specs.test'],
            remoteSpecs: ['remote' => new RemoteSpecSource('https://specs.test/openapi.json')],
        );
        $repository->load('svc', null, null);
        $repository->pathMatcher('svc', null, null);
        $repository->pathItems('svc', null, null);
        $repository->objectShapedComponentEnums('svc', null, null);

        $copy = unserialize(serialize($repository));
        unlink($this->dir . '/svc.json');

        $this->assertInstanceOf(SpecRepository::class, $copy);
        $this->assertSame(serialize($repository), serialize($copy));
        $this->assertSame('svc', $copy->load('svc', null, null)['info']['title']);
        $this->assertSame('/pets', $copy->pathMatcher('svc', null, null)->match('/api/pets'));
        $this->assertSame(['0' => 'red'], (array) $copy->objectShapedComponentEnums('svc', null, null)['Color']);
    }

    /**
     * Named fix F5 (#896): PHPUnit resets only the non-null defaults of a
     * class first loaded inside a test, so one such static on the facade, or
     * any static on the repository, splits the configuration again.
     */
    #[Test]
    public function the_loader_state_is_one_repository_beside_the_transport(): void
    {
        $loader = new ReflectionClass(OpenApiSpecLoader::class);
        $statics = [];
        foreach ($loader->getProperties(ReflectionProperty::IS_STATIC) as $property) {
            $statics[$property->getName()] = $property->getDefaultValue();
        }
        $this->assertSame(['current' => null, 'httpClient' => null, 'requestFactory' => null], $statics);

        $repository = new ReflectionClass(SpecRepository::class);
        $this->assertSame([], $repository->getProperties(ReflectionProperty::IS_STATIC));
        $types = array_map(
            static fn(ReflectionProperty $property): string => (string) $property->getType(),
            $repository->getProperties(),
        );
        foreach ([ClientInterface::class, RequestFactoryInterface::class] as $transport) {
            $this->assertNotContains($transport, $types);
            $this->assertNotContains('?' . $transport, $types);
        }
    }

    #[Test]
    public function loading_without_a_base_path_reports_it_without_a_spec_name(): void
    {
        try {
            (new SpecRepository(stripPrefixes: ['/api']))->load('svc', null, null);
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertSame(InvalidOpenApiSpecReason::BasePathNotConfigured, $e->reason);
            $this->assertNull($e->specName);

            return;
        }
        $this->fail('load() did not throw');
    }

    #[Test]
    public function a_load_pauses_the_garbage_collector_and_restores_it(): void
    {
        $client = new class implements ClientInterface {
            public ?bool $collects = null;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->collects = gc_enabled();

                throw new RuntimeException('offline');
            }
        };
        $repository = new SpecRepository(
            $this->dir,
            allowRemoteRefs: true,
            allowedRemoteRefHosts: ['specs.test'],
            remoteSpecs: ['remote' => new RemoteSpecSource('https://specs.test/openapi.json')],
        );
        $before = gc_enabled();

        try {
            gc_enable();

            try {
                $repository->load('remote', $client, new HttpFactory());
            } catch (RuntimeException) {
            }
            $this->assertSame([false, true], [$client->collects, gc_enabled()]);

            gc_disable();
            $repository->load('svc', $client, new HttpFactory());
            $this->assertFalse(gc_enabled());
        } finally {
            $before ? gc_enable() : gc_disable();
        }
    }

    /** PHP decodes the JSON key "123" as an int, which the matcher cannot compile. */
    #[Test]
    public function a_numeric_path_key_does_not_break_matching_the_other_paths(): void
    {
        file_put_contents($this->dir . '/svc.json', json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'svc', 'version' => '1'],
            'paths' => ['123' => ['get' => []], '/pets' => ['get' => []]],
        ], JSON_THROW_ON_ERROR));

        $matcher = (new SpecRepository($this->dir))->pathMatcher('svc', null, null);

        $this->assertSame('/pets', $matcher->match('/pets'));
        $this->assertNull($matcher->match('/123'));
    }

    #[Test]
    public function changing_the_strip_prefixes_keeps_the_loaded_spec_and_rebuilds_the_matcher(): void
    {
        $repository = new SpecRepository($this->dir, ['/v1']);
        $this->assertSame('/pets', $repository->pathMatcher('svc', null, null)->match('/v1/pets'));
        unlink($this->dir . '/svc.json');

        $repository->setStripPrefixes(['/v2']);

        $this->assertSame(['/v2'], $repository->stripPrefixes());
        $this->assertNull($repository->pathMatcher('svc', null, null)->match('/v1/pets'));
        $this->assertSame('/pets', $repository->pathMatcher('svc', null, null)->match('/v2/pets'));
    }
}
