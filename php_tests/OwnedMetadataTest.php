<?php

declare(strict_types=1);

namespace Switchfrog\Poppy\Tests;

use Orchestra\Testbench\TestCase;
use Switchfrog\Poppy\PoppyServiceProvider;

final class OwnedMetadataTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PoppyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('poppy.manage_oauth_route', false);
    }

    public function test_app_can_own_metadata(): void
    {
        $path = '/.well-known/oauth-protected-resource';
        $this->get($path)->assertNotFound()->assertHeaderMissing('Allow');
        $this->post($path)->assertNotFound();
        app('router')->get($path, fn () => ['owner' => 'app']);
        $this->get($path)->assertOk()->assertJsonPath('owner', 'app');
    }
}
