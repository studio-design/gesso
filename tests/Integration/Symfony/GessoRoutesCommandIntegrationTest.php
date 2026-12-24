<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Integration\Symfony\Fixture\RouteParityKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;

use function array_column;
use function sys_get_temp_dir;
use function uniqid;

final class GessoRoutesCommandIntegrationTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    private string $varDir;
    private ?RouteParityKernel $kernel = null;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        $this->varDir = sys_get_temp_dir() . '/gesso-symfony-routes-' . uniqid();
    }

    protected function tearDown(): void
    {
        if ($this->kernel !== null) {
            $this->kernel->shutdown();
        }
        (new Filesystem())->remove($this->varDir);
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function text_output_reports_the_undocumented_route_and_the_unimplemented_operation(): void
    {
        $tester = $this->routes(['--fail-on-undocumented' => true]);

        $this->assertSame(1, $tester->getStatusCode());
        $output = $tester->getDisplay();
        $this->assertStringContainsString('OpenAPI route parity', $output);
        $this->assertStringContainsString('Documented but not registered [GSO612]', $output);
        $this->assertStringContainsString('deleteMissing', $output);
        $this->assertStringContainsString('Registered but undocumented [GSO611]', $output);
        $this->assertStringContainsString('/api/v1/undocumented', $output);
        $this->assertStringNotContainsString('/api/internal/health', $output);
    }

    #[Test]
    public function json_output_matches_the_published_schema(): void
    {
        $tester = $this->routes(['--format' => 'json']);
        $this->assertSame(0, $tester->getStatusCode());

        $document = self::assertMatchesPublishedSchema('symfony-routes', $tester->getDisplay());

        $this->assertSame(['route-parity'], $document['specs']);
        $this->assertSame(
            ['listPets', 'createPet', 'showPet', 'listOptional', 'showOptional'],
            array_column($document['matched'], 'operation_id'),
        );
        $this->assertSame(['deleteMissing'], array_column($document['documented_but_not_registered'], 'operation_id'));
        $this->assertSame(['GSO612'], array_column($document['documented_but_not_registered'], 'code'));
        $this->assertSame(
            [['method' => 'GET', 'route_uri' => '/api/v1/undocumented', 'route_name' => 'undocumented', 'domain' => null, 'code' => 'GSO611', 'docs_url' => 'https://studio-design.github.io/gesso/3.x/failure-codes#gso611']],
            $document['registered_but_undocumented'],
        );
        $this->assertSame([], $document['ambiguous']);
        $this->assertSame([], $document['unsupported']);
    }

    #[Test]
    public function each_gate_fails_only_on_its_own_finding(): void
    {
        $this->assertSame(0, $this->routes([])->getStatusCode());
        $this->assertSame(1, $this->routes(['--fail-on-unimplemented' => true])->getStatusCode());
        $this->assertSame(0, $this->routes(['--fail-on-ambiguous' => true])->getStatusCode());
        $this->assertSame(0, $this->routes([
            '--fail-on-undocumented' => true,
            '--fail-on-unimplemented' => true,
            '--exclude-route' => ['undocumented'],
            '--exclude-operation' => ['deleteMissing'],
        ])->getStatusCode());
    }

    #[Test]
    public function a_missing_explicit_config_and_an_unknown_format_fail(): void
    {
        $tester = $this->routes(['--config' => $this->varDir . '/missing.php']);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('[GSO010] ', $tester->getDisplay());
        $tester = $this->routes(['--spec' => ['missing']]);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('[GSO011] ', $tester->getDisplay());
        $this->assertSame(2, $this->routes(['--format' => 'xml'])->getStatusCode());
    }

    /** @param array<string, mixed> $options */
    private function routes(array $options): ApplicationTester
    {
        if ($this->kernel === null) {
            $this->kernel = new RouteParityKernel($this->varDir);
            $this->kernel->boot();
        }
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'gesso:routes', ...$options]);

        return $tester;
    }
}
