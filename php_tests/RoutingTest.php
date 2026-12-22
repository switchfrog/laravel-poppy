<?php

declare(strict_types=1);

namespace Switchfrog\Poppy\Tests;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Orchestra\Testbench\TestCase;
use Switchfrog\Poppy\PoppyServiceProvider;

final class RoutingTest extends TestCase
{
    private const POPPY = '/.well-known/poppy.json';

    private const OAUTH = '/.well-known/oauth-protected-resource';

    protected function getPackageProviders($app): array
    {
        return [PoppyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('poppy', [
            'organization' => ['name' => 'Shop', 'domain' => 'shop.test'],
            'hosts' => ['shop.test', 'shop.test:8443'],
        ]);
    }

    protected function defineRoutes($router): void
    {
        $router->fallback(fn () => 'spa-marker');
    }

    public function test_guest_json_before_spa_fallback(): void
    {
        $this->get('/other')->assertOk()->assertSee('spa-marker');
        $this->get('https://SHOP.TEST:443'.self::POPPY)
            ->assertOk()->assertHeader('Content-Type', 'application/json; charset=utf-8')
            ->assertHeader('Vary', 'Host')->assertHeaderMissing('Set-Cookie')
            ->assertContent('{"protocol_version":"1.0","organization":{"name":"Shop","domain":"shop.test"},"web":{}}');
        $response = $this->get('https://shop.test'.self::OAUTH)->assertNotFound()->assertExactJson(['error' => 'Not Found']);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_request_host_controls_both_documents_and_head_is_bodyless(): void
    {
        config(['poppy.oauth' => ['issuer' => 'https://auth.test']]);
        $origin = 'https://shop.test:8443';
        $this->withHeader('X-Forwarded-Host', 'other.test');
        $this->get($origin.self::POPPY)->assertJsonPath('organization.domain', 'shop.test:8443');
        $this->get($origin.self::OAUTH)->assertJsonPath('resource', 'https://shop.test:8443');
        foreach ([self::POPPY, self::OAUTH] as $path) {
            $this->head($origin.$path)->assertOk()->assertContent('')->assertHeader('Vary', 'Host');
            $denied = $this->get('https://preview.test'.$path, ['X-Forwarded-Host' => 'shop.test'])
                ->assertNotFound()->assertJsonPath('error', 'Not Found');
            self::assertTrue($denied->headers->hasCacheControlDirective('no-store'));
        }
    }

    public function test_trusted_proxy_and_duplicate_host_cannot_select_an_organization(): void
    {
        $router = app(Router::class);
        $proxies = Request::getTrustedProxies();
        /** @var int<0, 63> $headers */
        $headers = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_HOST);
        try {
            $request = Request::create('https://preview.test'.self::POPPY);
            app()->instance('request', $request);
            $request->headers->set('X-Forwarded-Host', 'shop.test');
            self::assertSame('shop.test', $request->getHttpHost());
            self::assertSame(404, $router->dispatch($request)->getStatusCode());

            $request->headers->set('Host', 'shop.test');
            self::assertSame(200, $router->dispatch($request)->getStatusCode());
            $request->headers->set('Host', ['shop.test', 'other.test']);
            self::assertSame(404, $router->dispatch($request)->getStatusCode());
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    public function test_session_responses_cannot_be_shared(): void
    {
        $router = app(Router::class);
        $url = 'https://shop.test'.self::POPPY;
        $response = $this->get($url)->assertOk();
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame(3600, $response->getMaxAge());

        $request = Request::create($url);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        $sessionResponse = $router->dispatch($request);
        self::assertSame(200, $sessionResponse->getStatusCode());
        self::assertTrue($sessionResponse->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($sessionResponse->headers->hasCacheControlDirective('public'));
    }

    public function test_method_override_cannot_make_a_post_cacheable(): void
    {
        $response = $this->post('https://shop.test'.self::POPPY, [], ['X-HTTP-Method-Override' => 'GET']);
        $response->assertStatus(405)->assertHeader('Allow', 'GET, HEAD');
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_other_methods_do_not_reach_the_spa(): void
    {
        foreach ([self::POPPY, self::OAUTH] as $path) {
            foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
                $this->call($method, $path)->assertStatus(405)->assertHeader('Allow', 'GET, HEAD');
            }
        }
    }

    public function test_invalid_or_disabled_config_fails_closed(): void
    {
        $url = 'https://shop.test'.self::POPPY;
        $this->get($url)->assertOk();
        config(['poppy.enabled' => false]);
        $this->get($url)->assertNotFound();
        config(['poppy.enabled' => true, 'poppy.hosts' => []]);
        $this->get($url)->assertNotFound();
        $this->get('/other')->assertOk();
    }
}
