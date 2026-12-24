# laravel-poppy

Publish [Personal Agent Protocol (Poppy 1.0)](https://personalagentprotocol.org/docs/1.0/spec.md) discovery from a Laravel app so personal AI agents can find your site, APIs, and OAuth server. It registers `/.well-known/poppy.json` and `/.well-known/oauth-protected-resource` for optional [RFC 9728](https://www.rfc-editor.org/rfc/rfc9728) OAuth metadata.

Dropping a static `public/.well-known/poppy.json` file leaves two gaps: Forge, Vapor, or staging preview hosts end up advertising your production domain, and `/.well-known/oauth-protected-resource` stays unhandled so an SPA fallback returns `200 text/html` where agents expect a JSON `404`. `laravel-poppy` checks the incoming `Host` header on both routes and serves discovery only on hosts you explicitly allow.

Supports Laravel 11 and 12 on PHP 8.2+, and Laravel 13 on PHP 8.3+.

## Install and quick start

```sh
composer require switchfrog/laravel-poppy
```

Add your allowed host to `.env` (`POPPY_NAME` falls back to `APP_NAME` when omitted):

```dotenv
POPPY_NAME="Shop"
POPPY_HOSTS=shop.example.com
```

If `POPPY_HOSTS` isn't set yet, both endpoints return `404` rather than throwing on boot.

### Testing locally

Herd and Valet `.test` domains work out of the box—set `POPPY_HOSTS=shop.test` in your local `.env` and open `http://shop.test/.well-known/poppy.json`.

Under `php artisan serve`, bare `localhost` won't match because Poppy requires a dotted domain or canonical IPv4 address. Set `POPPY_HOSTS=127.0.0.1:8000` in your local `.env`, or pass your production `Host` header to `curl`:

```sh
curl -H 'Host: shop.example.com' http://127.0.0.1:8000/.well-known/poppy.json
```

```json
{
  "protocol_version": "1.0",
  "organization": { "name": "Shop", "domain": "shop.example.com" },
  "web": {}
}
```

`web: {}` advertises ordinary signed-out web browsing. `/.well-known/oauth-protected-resource` returns `404` until you configure `oauth`.

To verify host isolation, `HEAD` responses, and `404` headers against `php artisan serve`, run [`poppy-conformance`](https://github.com/switchfrog/poppy-conformance) (Node.js 22.18+):

```sh
npx poppy-conformance --url http://127.0.0.1:8000 --host shop.example.com
```

## Configuration

Basic guest web discovery needs only `.env` variables:

| `.env` variable | Default | Description |
| --- | --- | --- |
| `POPPY_NAME` | `APP_NAME` | Public organization display name. |
| `POPPY_HOSTS` | *unset* | Comma-separated allowed hosts, e.g. `"shop.example.com, www.shop.example.com"`. |
| `POPPY_ENABLED` | `true` | Set `false` to disable both routes at runtime. |

Publish `config/poppy.php` when you want to advertise APIs, OAuth, browser sessions, or extensions:

```sh
php artisan vendor:publish --tag=poppy-config
```

By default, the package config reads `POPPY_HOSTS` and `POPPY_NAME` from `.env`. Once published, you can edit `config/poppy.php` directly:

```php
<?php

// config/poppy.php
declare(strict_types=1);

return [
    'enabled' => env('POPPY_ENABLED', true),
    'manage_oauth_route' => true,

    // Optional; defaults to [organization.domain]. When serving multiple domains,
    // each response rewrites organization.domain and OAuth resource to the matched host:
    // 'hosts' => ['shop.example.com', 'www.shop.example.com'],

    'organization' => [
        'name' => env('POPPY_NAME', env('APP_NAME')),
        'domain' => 'shop.example.com',
        'logo_uri' => 'https://shop.example.com/logo.png',
    ],

    'web' => [
        'browser_session_endpoint' => 'https://shop.example.com/join',
        // 'unscoped' => true, // browser sign-in grants full account access
        // 'disabled' => true, // API/agent-only; requires apis or agent and no browser_session_endpoint
    ],

    'apis' => [
        ['type' => 'openapi', 'url' => 'https://shop.example.com/openapi.json', 'description' => 'Orders'],
        ['type' => 'mcp', 'url' => 'https://shop.example.com/mcp', 'description' => 'Search products'],
    ],

    'oauth' => [
        'issuer' => 'https://auth.example.com',
        'scopes_supported' => ['orders:read', 'poppy:browser-sign-in'],
        'scopes' => [
            'orders:read' => 'View order history',
            'poppy:browser-sign-in' => 'Browse signed in with the access you approve',
        ],
        'scope_hints' => [
            'orders:read' => ['changes' => 'none', 'personal_data' => true],
        ],
        // 'disabled' => true, // keeps issuer metadata live on both routes while pausing sign-in
    ],
];
```

`oauth` feeds both discovery endpoints: `scopes_supported` populates RFC 9728 `oauth-protected-resource` (omit it if agents should read supported scopes from your OAuth issuer's own metadata), and `issuer`, `scopes`, and `scope_hints` populate `auth` inside `poppy.json`:

```jsonc
// GET /.well-known/oauth-protected-resource -> 200
{
  "resource": "https://shop.example.com",
  "authorization_servers": ["https://auth.example.com"],
  "scopes_supported": ["orders:read", "poppy:browser-sign-in"]
}

// GET /.well-known/poppy.json -> 200
{
  "protocol_version": "1.0",
  "organization": {
    "name": "Shop",
    "domain": "shop.example.com",
    "logo_uri": "https://shop.example.com/logo.png"
  },
  "web": {
    "browser_session_endpoint": "https://shop.example.com/join"
  },
  // ...apis, plus:
  "auth": {
    "issuer": "https://auth.example.com",
    "scopes": {
      "orders:read": "View order history",
      "poppy:browser-sign-in": "Browse signed in with the access you approve"
    },
    "scope_hints": {
      "orders:read": { "changes": "none", "personal_data": true }
    }
  }
}
```

### Optional Poppy 1.0 fields and config tests

`config/poppy.php` also accepts `agent`, `tasks`, `extensions`, and `supported_versions`. Omit unused optional keys rather than setting them to `null`:

```php
<?php

// config/poppy.php
declare(strict_types=1);

return [
    'organization' => [
        'name' => env('POPPY_NAME', env('APP_NAME')),
        'domain' => 'shop.example.com',
    ],
    'oauth' => [
        'issuer' => 'https://auth.example.com',
    ],
    'agent' => [
        'protocols' => [[
            'type' => 'poppy',
            'endpoint' => 'https://shop.example.com/chat',
            'description' => 'Ask about an order',
            'access' => 'signed_in', // or 'session' (default; does not require oauth)
        ]],
    ],
    'tasks' => [
        'endpoint' => 'https://shop.example.com/tasks',
    ],
    'extensions' => [
        'shop.example.com/gift-wrap' => [['version' => '1', 'endpoint' => 'https://shop.example.com/wrap']],
    ],
    // Single-host configs only; Poppy requires version URLs to live on the exact discovery host:
    'supported_versions' => [
        '0.4' => 'https://shop.example.com/poppy-0.4.json',
    ],
];
```

The service provider doesn't validate `config('poppy')` on boot, so a bad edit won't 500 the rest of your app—the two `.well-known` routes just return `404`. Add a config test so CI catches typos early (`Discovery::fromConfig` throws `InvalidArgumentException`):

```php
<?php

// tests/Feature/PoppyConfigTest.php
namespace Tests\Feature;

use Switchfrog\Poppy\Discovery;
use Tests\TestCase;

final class PoppyConfigTest extends TestCase
{
    public function test_poppy_config_is_valid(): void
    {
        $this->assertInstanceOf(Discovery::class, Discovery::fromConfig(config('poppy')));
    }
}
```

## Routing, proxies, and caching

Both routes run outside Laravel's `web` and `api` middleware groups. If you serve an SPA frontend from Laravel, use `Route::fallback(...)` rather than a greedy `Route::get('{any}', ...)` wildcard that swallows `/.well-known/*`.

### Route coexistence and route caching

If your app already registers an exact `GET .well-known/oauth-protected-resource` route during boot—for instance via Laravel MCP—`laravel-poppy` leaves that endpoint alone. You can also opt out explicitly by setting `'manage_oauth_route' => false` in `config/poppy.php`.

When caching config and routes during deployment, run `config:cache` first so route registration sees your cached `poppy.manage_oauth_route` value:

```sh
php artisan config:cache && php artisan route:cache
```

### Proxies and CDNs

Make sure your reverse proxy preserves the incoming `Host` header, including any non-default port. `X-Forwarded-Host` is ignored even when Laravel's `TrustProxies` middleware is active.

`200` responses send `Vary: Host` and `Cache-Control: public, max-age=3600`, or `private, no-store` if global middleware attached a session to the request. Include `Host` in your CDN cache key, and purge edge caches after config changes (plus reload Octane workers if you run Octane).

## Running the tests

```sh
composer install
composer test
composer analyse
```

Point `POPPY_CONFIG_VECTORS` at `vectors/config-vectors.json` from [`poppy-conformance`](https://github.com/switchfrog/poppy-conformance) and run `composer test -- --fail-on-skipped` to include the shared validation vectors.

## License

[MIT](LICENSE)
