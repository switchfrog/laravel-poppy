<?php

declare(strict_types=1);

namespace Switchfrog\Poppy;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class DiscoveryController
{
    private const JSON = ['Content-Type' => 'application/json; charset=utf-8', 'X-Content-Type-Options' => 'nosniff'];

    private const ERROR = self::JSON + ['Cache-Control' => 'no-store'];

    public function __invoke(Request $request, Repository $config): JsonResponse
    {
        // Ignore form and header overrides that can turn a POST into a GET.
        if (! in_array($request->getRealMethod(), ['GET', 'HEAD'], true)) {
            return new JsonResponse(['error' => 'Method Not Allowed'], 405, self::ERROR + ['Allow' => 'GET, HEAD']);
        }

        try {
            $discovery = Discovery::fromConfig($config->get('poppy'));
            // getHost() trusts forwarded headers and drops ports; HeaderBag::get hides duplicates.
            $hosts = $request->headers->all('Host');
            $body = $discovery->document(count($hosts) === 1 ? (string) $hosts[0] : '', $request->routeIs('poppy.oauth'));
            if ($body !== null) {
                return new JsonResponse($body, 200, self::JSON + [
                    'Vary' => 'Host',
                    'Cache-Control' => $request->hasSession() ? 'private, no-store' : 'public, max-age=3600',
                ]);
            }
        } catch (InvalidArgumentException) {
            // Invalid public configuration must not break the host application or expose its values.
        }

        return new JsonResponse(['error' => 'Not Found'], 404, self::ERROR);
    }
}
