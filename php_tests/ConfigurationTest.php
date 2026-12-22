<?php

declare(strict_types=1);

namespace Switchfrog\Poppy\Tests;

use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Switchfrog\Poppy\PoppyServiceProvider;

final class ConfigurationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PoppyServiceProvider::class];
    }

    public function test_default_environment_and_published_config(): void
    {
        $config = __DIR__.'/../config/poppy.php';
        $published = PoppyServiceProvider::pathsToPublish(PoppyServiceProvider::class, 'poppy-config');
        self::assertContains(config_path('poppy.php'), $published);

        $original = $_ENV;
        try {
            $_ENV['POPPY_HOSTS'] = 'shop.test, alias.test:8443,';
            $_ENV['APP_NAME'] = 'Storefront';
            $_ENV['POPPY_NAME'] = 'Public Shop';
            $_ENV['POPPY_ENABLED'] = 'true';
            config(['poppy' => require $config]);
            $url = 'https://alias.test:8443/.well-known/poppy.json';
            $this->get($url)->assertOk()->assertJsonPath('organization.name', 'Public Shop')
                ->assertJsonPath('organization.domain', 'alias.test:8443');
            $_ENV['POPPY_ENABLED'] = 'false';
            config(['poppy' => require $config]);
            $this->get($url)->assertNotFound();
        } finally {
            $_ENV = $original;
        }
    }

    /** @return list<array{mixed}> */
    public static function malformed(): array
    {
        return [[false], [null], [1], ['not an array']];
    }

    #[DataProvider('malformed')]
    public function test_bad_config_does_not_break_unrelated_routes(mixed $input): void
    {
        config(['poppy' => $input]);
        app()->register(PoppyServiceProvider::class, true);
        app('router')->get('/other', fn () => 'ok');
        $this->get('/other')->assertOk();
        foreach (['poppy.json', 'oauth-protected-resource'] as $path) {
            $this->get('/.well-known/'.$path)->assertNotFound()->assertJsonPath('error', 'Not Found');
        }
    }
}
