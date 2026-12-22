# Laravel Poppy

```sh
composer require switchfrog/laravel-poppy
```

Laravel discovers the provider automatically. Set the public name and host in your deployment environment:

```dotenv
POPPY_NAME="Shop"
POPPY_HOSTS=shop.example.com
```

Deploy at the origin root over HTTPS. If using caches, run `php artisan config:cache && php artisan route:cache` in that order.

```sh
curl -i https://shop.example.com/.well-known/poppy.json
```

```json
{
  "protocol_version": "1.0",
  "organization": { "name": "Shop", "domain": "shop.example.com" },
  "web": {}
}
```

This tells a Personal Agent it can browse as a signed-out visitor. The package publishes [Poppy 1.0 discovery](https://personalagentprotocol.org/docs/1.0/spec.md) and optional [OAuth protected resource metadata](https://www.rfc-editor.org/rfc/rfc9728). It doesn't detect agents, verify sessions, implement sign-in or make outbound calls. No account, database or browser script required.

Requires Laravel 11 or 12 with PHP 8.2+, or Laravel 13 with PHP 8.3+. Prefer a maintained Laravel release; Laravel 11 no longer receives security fixes.

## Options

| Setting | Default | Purpose |
| --- | --- | --- |
| `POPPY_NAME` | Existing `APP_NAME` | Public company name. Leave your application's name and session cookie settings unchanged. |
| `POPPY_HOSTS` | None | Allowed hosts. Quote lists with spaces, e.g. `"shop.example.com, www.example.com"`. |
| `POPPY_ENABLED` | `true` | Use literal `true` or `false`; other values fail closed. |
| `manage_oauth_route` | `true` | Supply metadata only if the application has no exact GET route. |
| `web` | Guest browsing | Configure browser join or request API-only access. |
| `oauth`, `apis`, `agent`, `tasks`, `extensions`, `supported_versions` | Omitted | Public services you already provide, configured in PHP below. |

## Routing and hosts

- `POPPY_HOSTS` is an exact, comma-separated list, for example `shop.example.com,www.example.com,shop.example.com:8443`. No scheme, wildcard, trailing dot or default port. Use dotted ASCII hosts or canonical IPv4 addresses. Each response names the matching host. Missing or invalid configuration and `POPPY_ENABLED=false` leave both routes in place but return JSON 404 with `Cache-Control: no-store`, rather than a fallback HTML page.
- Both routes handle GET and HEAD outside the web and API middleware groups. Other Laravel router verbs get 405 with `Allow: GET, HEAD`. Use Laravel’s `Route::fallback` for SPA pages, not a greedy catch-all or static file that intercepts these paths. Laravel's global middleware, your server and your proxy can still reject requests first.
- Forward the original Host, including any non-default port. Forwarded host headers do not select an organization. Cache successful responses by host and path for up to one hour (`Vary: Host`). Responses with an attached session are private and uncacheable. Never cache a response containing `Set-Cookie` at a shared proxy. Purge caches and reload long-running workers after changes.
- Without an issuer, `/.well-known/oauth-protected-resource` returns the same JSON 404. An exact GET route already registered by the app or Laravel MCP takes precedence, including its own access and cache policies. To leave the route entirely to your app, set `manage_oauth_route` to `false` and run `php artisan config:cache && php artisan route:cache`. Sanctum and Passport routes are separate; installing either does not make an issuer Poppy-compatible.

## Publish additional capabilities

```sh
php artisan vendor:publish --tag=poppy-config
```

Add only the entries you already support to the returned array in `config/poppy.php`. All values are public. Keep the environment-driven defaults for hosts and enablement. You can replace the organization name and add an HTTPS `logo_uri`.

```php
'oauth' => [
    'issuer' => 'https://auth.example.com',
    'scopes_supported' => ['orders:read'],
    'scopes' => ['orders:read' => 'View order history'],
    'scope_hints' => [
        'orders:read' => ['changes' => 'none', 'personal_data' => true],
    ],
],
'apis' => [
    ['type' => 'openapi', 'url' => 'https://shop.example.com/openapi.json', 'description' => 'Orders'],
    ['type' => 'mcp', 'url' => 'https://shop.example.com/mcp', 'description' => 'Search products'],
],
'agent' => [
    'protocols' => [[
        'type' => 'poppy',
        'endpoint' => 'https://shop.example.com/chat',
        'description' => 'Ask about an order',
        'access' => 'signed_in',
    ]],
],
'tasks' => ['endpoint' => 'https://shop.example.com/tasks'],
'extensions' => [
    'shop.example.com/gift-wrap' => [['version' => '1']],
],
```

`oauth` becomes `auth` in discovery. The protected resource document names the serving HTTPS origin (no trailing slash), lists the issuer in `authorization_servers` and includes `scopes_supported` only when nonempty. The issuer must list **every** serving origin in its own `protected_resources` metadata. Use the exact issuer identifier without a query, fragment or explicit `:443`. Setting `oauth.disabled` to true keeps issuer discovery but rules out `signed_in` access and mediated sign-in.

Use lowercase `https://` throughout, without userinfo or explicit `:443`. Punycode hosts need `idn_to_ascii` support. Keep MCP URLs fragment-free. Custom extension names start with a domain you control. The package checks the extension envelope, not arbitrary vendor payloads. For a single host, optional `supported_versions` maps other versions to same-host HTTPS document URLs; serve those documents separately.

### Browser join

Replace `web` with `['disabled' => true]` to request API or Company Agent access only. Supply at least one of those channels. To advertise an existing browser join endpoint instead:

```php
'web' => [
    'browser_session_endpoint' => 'https://shop.example.com/join',
    'unscoped' => true,
],
```

The endpoint cannot contain a query or fragment. A company offering sign-in with browser join must support `poppy:browser-sign-in`. Set `unscoped` to true **only** when this grants full account access; describe that consequence and obtain approval as required by [§6](https://personalagentprotocol.org/docs/1.0/spec#web-browsing). This package does not create join endpoints or cookies.

## Troubleshooting

For local testing, start `php artisan serve` and send the public Host explicitly:

```sh
curl -i -H 'Host: shop.example.com' http://127.0.0.1:8000/.well-known/poppy.json
```

HTML instead of JSON? Check `php artisan route:list --path=.well-known` and proxy rewrites. For a JSON 404, check the name and host, use literal booleans, omit unset optional keys rather than passing null, and rebuild both caches. To diagnose configuration before deploying, call `Switchfrog\Poppy\Discovery::fromConfig(config('poppy'))` in Tinker; invalid settings throw instead of being served.

## Verify

Run `composer install`, point `POPPY_CONFIG_VECTORS` at [config-vectors.json](https://github.com/switchfrog/poppy-conformance/blob/77d130fb6f9999b16e0c08deb1dc1faaf794c56d/vectors/config-vectors.json), then run `composer test -- --fail-on-skipped` and `composer analyse`.

Test the running site using [poppy-conformance](https://github.com/switchfrog/poppy-conformance) and the [official validator](https://github.com/personal-agent-protocol/personal-agent-protocol/tree/1eef4ecc98c8f6e3b7199e644a1dc8e9a95c293e/kit/company/validate). Only test hosts you control.

MIT licensed.
