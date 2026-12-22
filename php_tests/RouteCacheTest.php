<?php

declare(strict_types=1);

namespace Switchfrog\Poppy\Tests;

use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Orchestra\Testbench\TestCase;
use Switchfrog\Poppy\PoppyServiceProvider;

final class RouteCacheTest extends TestCase
{
    private const PATH = '/.well-known/oauth-protected-resource';

    protected function getPackageProviders($app): array
    {
        return [PoppyServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        $router->get(self::PATH, fn () => ['owner' => 'app']);
        $router->fallback(fn () => 'spa-marker');
    }

    public function test_application_get_wins_before_and_after_compilation(): void
    {
        $this->get(self::PATH)->assertOk()->assertJsonPath('owner', 'app');
        $router = app(Router::class);
        $routes = $router->getRoutes();
        self::assertInstanceOf(RouteCollection::class, $routes);
        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }
        $router->setCompiledRoutes($routes->compile());
        $this->get(self::PATH)->assertOk()->assertJsonPath('owner', 'app');
        $this->get('/other')->assertOk()->assertSee('spa-marker');
        $this->get('/.well-known/poppy.json')->assertNotFound()->assertJsonPath('error', 'Not Found');
    }
}
