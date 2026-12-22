<?php

declare(strict_types=1);

$hosts = env('POPPY_HOSTS');
if (is_string($hosts)) {
    $hosts = array_values(array_filter(array_map('trim', explode(',', $hosts)), static fn ($host) => $host !== ''));
}

return [
    'enabled' => env('POPPY_ENABLED', true),
    ...($hosts === null ? [] : ['hosts' => $hosts]),
    'organization' => [
        'name' => env('POPPY_NAME', env('APP_NAME')),
        'domain' => $hosts[0] ?? '',
    ],
    'web' => [],
    'manage_oauth_route' => true,
];
