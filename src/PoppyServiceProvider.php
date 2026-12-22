<?php

declare(strict_types=1);

namespace Switchfrog\Poppy;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class PoppyServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__.'/../config/poppy.php';

    public function register(): void
    {
        // Laravel calls array_merge even if the published file forgot its return statement.
        if (is_array($this->app->make(Repository::class)->get('poppy', []))) {
            $this->mergeConfigFrom(self::CONFIG, 'poppy');
        }
    }

    public function boot(Router $router, Repository $config): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([self::CONFIG => $this->app->configPath('poppy.php')], 'poppy-config');
        }

        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        $router->any('.well-known/poppy.json', DiscoveryController::class)->name('poppy.discovery');
        if ($config->get('poppy.manage_oauth_route') === false) {
            return;
        }

        // A competing ANY route can beat the application's GET only after route:cache.
        $this->app->booted(static function () use ($router): void {
            $path = '.well-known/oauth-protected-resource';
            foreach ($router->getRoutes()->get('GET') as $route) {
                if ($route->uri() === $path) {
                    return;
                }
            }
            $router->any($path, DiscoveryController::class)->name('poppy.oauth');
        });
    }
}
