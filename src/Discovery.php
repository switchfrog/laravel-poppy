<?php

declare(strict_types=1);

namespace Switchfrog\Poppy;

use InvalidArgumentException;

final readonly class Discovery
{
    /**
     * @param  list<string>  $hosts
     * @param  array<string, mixed>  $poppy
     * @param  array<string, mixed>|null  $metadata
     */
    private function __construct(private array $hosts, private array $poppy, private ?array $metadata) {}

    /** @return array<string, mixed>|null */
    public function document(string $authority, bool $oauth): ?array
    {
        $host = strtolower($authority);
        // Removing :443 from a double port could turn a malformed Host into an allowed one.
        if (str_ends_with($host, ':443') && substr_count($host, ':') === 1) {
            $host = substr($host, 0, -4);
        }
        if (! in_array($host, $this->hosts, true)) {
            return null;
        }
        if ($oauth) {
            return $this->metadata === null ? null : ['resource' => 'https://'.$host] + $this->metadata;
        }

        $document = $this->poppy;
        // Empty PHP arrays encode as lists, but discovery maps must remain JSON objects.
        $document['web'] = (object) $document['web'];
        foreach (['scopes', 'scope_hints'] as $key) {
            if (isset($document['auth'][$key])) {
                $document['auth'][$key] = (object) $document['auth'][$key];
            }
        }
        if (isset($document['extensions'])) {
            $document['extensions'] = (object) $document['extensions'];
        }
        $document['organization']['domain'] = $host;

        return $document;
    }

    public static function fromConfig(mixed $input): self
    {
        $config = self::fields($input, [
            'enabled', 'manage_oauth_route', 'hosts', 'protocol_version', 'organization', 'web',
            'apis', 'agent', 'tasks', 'extensions', 'oauth', 'supported_versions',
        ], 'config');
        $config += ['protocol_version' => '1.0', 'enabled' => true, 'manage_oauth_route' => true, 'web' => [], 'apis' => []];
        self::check($config['protocol_version'] === '1.0', 'protocol_version');
        self::check(is_bool($config['manage_oauth_route']), 'manage_oauth_route');
        self::check(is_bool($config['enabled']), 'enabled');
        if (! $config['enabled']) {
            return new self([], [], null);
        }

        $organization = self::fields($config['organization'] ?? null, ['name', 'domain', 'logo_uri'], 'organization');
        $organization['name'] = trim(self::text($organization['name'] ?? null, 'organization.name'));
        $domain = self::host($organization['domain'] ?? null, 'organization.domain');
        if (isset($organization['logo_uri'])) {
            self::https($organization['logo_uri'], 'organization.logo_uri');
        }
        $hosts = [];
        foreach (self::items($config['hosts'] ?? [$organization['domain']], 'hosts') as $i => $host) {
            $hosts[] = $host === $organization['domain'] ? $domain : self::host($host, "hosts[$i]");
        }
        $hosts = array_values(array_unique($hosts));
        $organization['domain'] = $domain;

        $web = self::fields($config['web'], ['disabled', 'unscoped', 'browser_session_endpoint'], 'web');
        $disabled = $web['disabled'] ?? false;
        $unscoped = $web['unscoped'] ?? false;
        self::check(is_bool($disabled), 'web.disabled');
        self::check(is_bool($unscoped), 'web.unscoped');
        self::check(! $disabled || $config['apis'] !== [] || isset($config['agent']), 'web.disabled: no usable channel');
        if (isset($web['browser_session_endpoint'])) {
            self::check(! $disabled, 'web.browser_session_endpoint with disabled web');
            self::https($web['browser_session_endpoint'], 'web.browser_session_endpoint', base: true);
        } else {
            self::check(! $unscoped, 'web.unscoped without browser join');
        }

        $poppy = ['protocol_version' => '1.0', 'organization' => $organization, 'web' => $web];
        foreach (self::items($config['apis'], 'apis', allowEmpty: true) as $i => $entry) {
            $api = self::fields($entry, ['type', 'url', 'description'], "apis[$i]");
            self::check(in_array($api['type'] ?? null, ['mcp', 'openapi'], true), "apis[$i].type");
            self::https($api['url'] ?? null, "apis[$i].url", noFragment: $api['type'] === 'mcp');
            $api['description'] = trim(self::text($api['description'] ?? null, "apis[$i].description"));
            $poppy['apis'][] = $api;
        }

        $metadata = null;
        if (isset($config['oauth'])) {
            [$poppy['auth'], $metadata] = self::oauth($config['oauth']);
        }

        $signIn = $metadata !== null && ! ($poppy['auth']['disabled'] ?? false);
        if (isset($config['extensions'])) {
            $poppy['extensions'] = self::extensions($config['extensions'], $signIn, isset($web['browser_session_endpoint']));
        }
        if (isset($config['agent'])) {
            $agent = self::fields($config['agent'], ['protocols'], 'agent');
            foreach (self::items($agent['protocols'] ?? null, 'agent.protocols') as $i => $entry) {
                $path = "agent.protocols[$i]";
                $protocol = self::fields($entry, ['type', 'endpoint', 'description', 'access'], $path);
                self::identifier($protocol['type'] ?? null, "$path.type");
                $agent['protocols'][$i]['description'] = trim(self::text($protocol['description'] ?? null, "$path.description"));
                $host = self::https($protocol['endpoint'] ?? null, "$path.endpoint");
                if ($protocol['type'] === 'ucp') {
                    self::check(isset($poppy['extensions']['ucp']) && $hosts === [$host]
                        && $protocol['endpoint'] === "https://$host/.well-known/ucp", "$path.endpoint for UCP");
                }
                if (isset($protocol['access'])) {
                    self::check($protocol['type'] === 'poppy' && ($protocol['access'] === 'session'
                        || ($signIn && $protocol['access'] === 'signed_in')), "$path.access");
                }
            }
            $poppy['agent'] = $agent;
        }
        if (isset($config['tasks'])) {
            $tasks = self::fields($config['tasks'], ['endpoint'], 'tasks');
            self::https($tasks['endpoint'] ?? null, 'tasks.endpoint');
            $poppy['tasks'] = $tasks;
        }
        if (isset($config['supported_versions'])) {
            self::check(is_array($config['supported_versions']), 'supported_versions');
            foreach ($config['supported_versions'] as $version => $url) {
                self::check(preg_match('/^\d+\.\d+$/D', (string) $version) === 1 && $version !== '1.0', 'supported_versions key');
                self::check($hosts === [self::https($url, "supported_versions.$version", noFragment: true)]
                    && ! in_array(parse_url($url, PHP_URL_PATH), ['/.well-known/poppy.json', '/.well-known/oauth-protected-resource'], true)
                    && ! in_array($url, $poppy['supported_versions'] ?? [], true), "supported_versions.$version");
                $poppy['supported_versions'][$version] = $url;
            }
        }

        self::check(json_encode($poppy) !== false, 'discovery JSON');

        return new self($hosts, $poppy, $metadata);
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    private static function oauth(mixed $input): array
    {
        $auth = self::fields($input, ['issuer', 'disabled', 'scopes', 'scope_hints', 'scopes_supported'], 'oauth');
        self::https($auth['issuer'] ?? null, 'oauth.issuer', base: true);
        self::check(is_bool($auth['disabled'] ?? false), 'oauth.disabled');
        $metadata = ['authorization_servers' => [$auth['issuer']]];
        foreach (self::items($auth['scopes_supported'] ?? [], 'oauth.scopes_supported', allowEmpty: true) as $i => $scope) {
            $metadata['scopes_supported'][] = self::scope($scope, "oauth.scopes_supported[$i]");
        }
        unset($auth['scopes_supported']);
        foreach (['scopes', 'scope_hints'] as $key) {
            if (! isset($auth[$key])) {
                continue;
            }
            self::check(is_array($auth[$key]) && ($auth[$key] === [] || ! array_is_list($auth[$key])), "oauth.$key");
            foreach ($auth[$key] as $scope => $value) {
                self::scope((string) $scope, "oauth.$key key");
                if ($key === 'scopes') {
                    $auth[$key][$scope] = trim(self::text($value, 'oauth.scopes description'));
                } else {
                    $hint = self::fields($value, ['changes', 'personal_data'], 'oauth.scope_hints');
                    self::check(in_array($hint['changes'] ?? null, ['none', 'reversible', 'irreversible'], true)
                        && is_bool($hint['personal_data'] ?? null), 'oauth.scope_hints');
                }
            }
        }

        return [$auth, $metadata];
    }

    /** @return array<mixed> */
    private static function extensions(mixed $extensions, bool $signIn, bool $browserJoin): array
    {
        self::check(is_array($extensions), 'extensions');
        self::jsonValues($extensions);
        foreach ($extensions as $name => $versions) {
            if (! in_array($name, ['browser-control', 'disclosures', 'links', 'mediated-sign-in', 'operations', 'ucp'], true)) {
                self::check(is_string($name) && preg_match('~^([^/:]+)/[\x21-\x7e]+$~D', $name, $parts) === 1, 'extensions key');
                self::host($parts[1], 'extensions domain');
            }
            foreach (self::items($versions, 'extensions') as $i => $entry) {
                self::check(is_array($entry), 'extensions entry');
                self::identifier($entry['version'] ?? null, "extensions[$i].version");
                if (array_key_exists('endpoint', $entry)) {
                    self::https($entry['endpoint'], "extensions[$i].endpoint");
                }
                $website = ($name === 'browser-control' && $entry['version'] === '1')
                    || ($name === 'operations' && $entry['version'] === '3' && isset($entry['endpoint']));
                self::check(! $website || $browserJoin, 'website extension without browser join');
                if ($name === 'mediated-sign-in') {
                    self::check($signIn, 'mediated sign-in requires an enabled issuer');
                    if ($entry['version'] === '1') {
                        $extensions[$name][$i]['fields'] = self::mediatedSignIn($entry);
                    }
                }
            }
        }

        return $extensions;
    }

    // json_encode silently publishes object properties and can execute user-defined serializers.
    private static function jsonValues(mixed $value, int $depth = 0): void
    {
        if (is_array($value)) {
            self::check($depth < 64, 'extensions nesting');
            foreach ($value as $child) {
                self::jsonValues($child, $depth + 1);
            }
        } else {
            self::check($value === null || is_scalar($value), 'extensions JSON value');
        }
    }

    /**
     * @param  array<mixed>  $entry
     * @return list<array<string, mixed>>
     */
    private static function mediatedSignIn(array $entry): array
    {
        $reserved = ['grant_type', 'scope', 'client_id', 'client_secret', 'client_assertion',
            'client_assertion_type', 'resource', 'sign_in_id', 'one_time_code'];
        $fields = [];
        foreach (self::items($entry['fields'] ?? null, 'mediated-sign-in.fields') as $i => $item) {
            $path = "mediated-sign-in.fields[$i]";
            $field = self::fields($item, ['name', 'label', 'secret'], $path);
            $field['label'] = trim(self::text($field['label'] ?? null, "$path.label"));
            $name = self::text($field['name'] ?? null, "$path.name");
            self::check(preg_match('/^[A-Za-z0-9._-]+$/D', $name) === 1 && ! in_array($name, $reserved, true), "$path.name");
            self::check(is_bool($field['secret'] ?? null), "$path.secret");
            $reserved[] = $name;
            $fields[] = $field;
        }
        foreach (self::items($entry['scopes'] ?? null, 'mediated-sign-in.scopes') as $i => $scope) {
            self::scope($scope, "mediated-sign-in.scopes[$i]");
        }

        return $fields;
    }

    private static function host(mixed $input, string $path): string
    {
        $host = strtolower(self::text($input, $path));
        // FILTER_VALIDATE_DOMAIN alone accepts single labels, trailing dots and ambiguous numeric IPs.
        $parts = explode(':', $host, 2);
        $name = $parts[0];
        self::check(str_contains($name, '.') && ! str_ends_with($name, '.')
            && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false, $path);
        if (preg_match('/\.(?:\d+|0x[a-f0-9]*)$/D', $name)) {
            self::check($name !== '0.0.0.0' && filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, $path);
        }
        if (str_contains('.'.$name, '.xn--')) {
            self::check(function_exists('idn_to_ascii') && idn_to_ascii($name) === $name, $path);
        }
        if (isset($parts[1])) {
            $port = $parts[1];
            self::check(preg_match('/^[1-9]\d{0,4}$/D', $port) === 1 && (int) $port <= 65535 && $port !== '443', $path);
        }

        return $host;
    }

    private static function https(mixed $input, string $path, bool $base = false, bool $noFragment = false): string
    {
        $url = self::text($input, $path);
        // parse_url normalizes malformed ports and accepts credentials; validate the original authority.
        self::check(preg_match('~^https://([^/?#]+)~', $url, $parts) === 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && ! preg_match('/[<>"^{}|`\\\\]|%(?![a-fA-F0-9]{2})/', $url), $path);
        self::check(! $base || ! str_contains($url, '?'), $path);
        self::check(! ($base || $noFragment) || ! str_contains($url, '#'), $path);

        return self::host($parts[1], $path);
    }

    private static function scope(mixed $input, string $path): string
    {
        // RFC 6749 scope tokens exclude spaces, double quotes and backslashes.
        $value = self::text($input, $path);
        self::check(preg_match('/^[\x21\x23-\x5b\x5d-\x7e]+$/D', $value) === 1, $path);

        return $value;
    }

    private static function identifier(mixed $value, string $path): void
    {
        self::check(is_string($value) && preg_match('/^[\x21-\x7e]+$/D', $value) === 1, $path);
    }

    private static function text(mixed $value, string $path): string
    {
        self::check(is_string($value) && preg_match('/\S/u', $value) === 1, $path);

        return $value;
    }

    /** @return list<mixed> */
    private static function items(mixed $value, string $path, bool $allowEmpty = false): array
    {
        self::check(is_array($value) && array_is_list($value) && ($allowEmpty || $value !== []), $path);

        return $value;
    }

    /**
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private static function fields(mixed $value, array $allowed, string $path): array
    {
        self::check(is_array($value), $path);
        foreach ($value as $key => $item) {
            self::check(in_array($key, $allowed, true) && $item !== null, "$path.$key");
        }

        return $value;
    }

    /** @phpstan-assert true $condition */
    private static function check(bool $condition, string $field): void
    {
        if (! $condition) {
            throw new InvalidArgumentException('Invalid Poppy '.$field);
        }
    }
}
