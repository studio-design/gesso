<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal\RouteParity;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\RouteParity\RouteParityAnalyzer;
use Studio\Gesso\Internal\RouteParity\RouteParityResult;

use function array_column;

final class RouteParityAnalyzerTest extends TestCase
{
    #[Test]
    public function route_name_patterns_treat_only_the_asterisk_as_a_wildcard(): void
    {
        $routes = [
            $this->route(['GET'], '/forms/{id}', 'forms.show'),
            $this->route(['GET'], '/xforms/{id}', 'xforms.show'),
            $this->route(['GET'], '/a', 'a?c'),
            $this->route(['GET'], '/b', 'abc'),
            $this->route(['GET'], '/c', '[x]'),
            $this->route(['GET'], '/d', 'x'),
        ];

        $result = (new RouteParityAnalyzer())->analyze(
            ['api' => ['openapi' => '3.1.0', 'paths' => []]],
            $routes,
            filters: ['excluded_route_names' => ['forms.*', 'a?c', '[x]']],
        );

        $this->assertSame(
            ['xforms.show', 'abc', 'x'],
            array_column($result->registeredButUndocumented, 'route_name'),
        );
    }

    #[Test]
    public function operation_patterns_treat_question_marks_and_brackets_literally(): void
    {
        $result = (new RouteParityAnalyzer())->analyze(
            ['api' => ['openapi' => '3.1.0', 'paths' => [
                '/pets' => ['get' => ['operationId' => 'listPets']],
                '/pet' => ['get' => ['operationId' => 'listPet?']],
                '/users' => ['get' => ['operationId' => 'listUsers']],
            ]]],
            [],
            filters: ['excluded_operation_ids' => ['listPet?'], 'excluded_openapi_paths' => ['/user[s]']],
        );

        $this->assertSame(['listPet?'], array_column($result->externalOperations, 'operation_id'));
        $this->assertSame(['listPets', 'listUsers'], array_column($result->documentedButNotRegistered, 'operation_id'));
    }

    #[Test]
    public function a_route_without_methods_matches_every_documented_method_on_its_path(): void
    {
        $result = (new RouteParityAnalyzer())->analyze(
            ['api' => ['openapi' => '3.1.0', 'paths' => [
                '/pets/{petId}' => ['get' => [], 'delete' => []],
                '/users' => ['post' => []],
            ]]],
            [$this->route([], '/pets/{id}', 'pets')],
        );

        $this->assertSame(['GET', 'DELETE'], array_column($result->matched, 'method'));
        $this->assertSame(['POST'], array_column($result->documentedButNotRegistered, 'method'));
        $this->assertSame([], $result->registeredButUndocumented);
    }

    #[Test]
    public function a_route_without_methods_and_no_documented_path_is_one_any_row(): void
    {
        $result = (new RouteParityAnalyzer())->analyze(
            ['api' => ['openapi' => '3.1.0', 'paths' => ['/pets' => ['get' => []]]]],
            [$this->route([], '/health', 'health')],
        );

        $this->assertSame(
            [['method' => 'ANY', 'route_uri' => '/health', 'route_name' => 'health', 'domain' => null]],
            $result->registeredButUndocumented,
        );
        $this->assertSame([], $result->unsupported);
    }

    #[Test]
    public function each_gate_fails_only_on_its_own_rows(): void
    {
        $empty = new RouteParityResult([], [], [], [], [], [], []);
        $undocumented = new RouteParityResult([], [], [], [], [['method' => 'GET', 'route_uri' => '/', 'route_name' => null, 'domain' => null]], [], []);
        $unsupported = new RouteParityResult([], [], [], [], [], [], [['method' => 'PURGE', 'route_uri' => '/', 'route_name' => null, 'domain' => null, 'reason' => '']]);
        $unimplemented = new RouteParityResult([], [], [['spec' => 'api', 'method' => 'GET', 'openapi_path' => '/', 'operation_id' => null]], [], [], [], []);
        $ambiguous = new RouteParityResult([], [], [], [], [], [['kind' => 'fallback_route', 'method' => null, 'route_uri' => '/', 'route_name' => null, 'domain' => null, 'candidates' => []]], []);

        $this->assertFalse($empty->failsGate(true, true, true));
        $this->assertTrue($undocumented->failsGate(true, false, false));
        $this->assertTrue($unsupported->failsGate(true, false, false));
        $this->assertFalse($undocumented->failsGate(false, true, true));
        $this->assertTrue($unimplemented->failsGate(false, true, false));
        $this->assertFalse($unimplemented->failsGate(true, false, true));
        $this->assertTrue($ambiguous->failsGate(false, false, true));
        $this->assertFalse($ambiguous->failsGate(true, true, false));
    }

    /**
     * @param list<string> $methods
     *
     * @return array{methods: list<string>, uri: string, paths: list<string>, name: ?string, domain: ?string, fallback: bool}
     */
    private function route(array $methods, string $uri, ?string $name): array
    {
        return ['methods' => $methods, 'uri' => $uri, 'paths' => [$uri], 'name' => $name, 'domain' => null, 'fallback' => false];
    }
}
