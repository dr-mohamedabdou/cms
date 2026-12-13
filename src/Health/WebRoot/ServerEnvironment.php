<?php

declare(strict_types=1);

namespace Cms\Health\WebRoot;

use Psr\Http\Message\ServerRequestInterface;

/**
 * What the web server tells PHP about itself, for the web-root check.
 *
 * @internal
 */
final class ServerEnvironment
{
    private function __construct() {}

    public static function documentRoot(ServerRequestInterface $request): ?string
    {
        $root = $request->getServerParams()['DOCUMENT_ROOT'] ?? null;

        return is_string($root) && $root !== '' ? $root : null;
    }

    /**
     * This server's own address, for the web-root probe: never the Host a visitor sent.
     */
    public static function probeOrigin(ServerRequestInterface $request): ?string
    {
        $server = $request->getServerParams();
        $address = $server['SERVER_ADDR'] ?? '127.0.0.1';
        $port = $server['SERVER_PORT'] ?? null;
        if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false || !is_scalar($port) || preg_match('/^[0-9]{1,5}$/D', (string) $port) !== 1) {
            return null;
        }
        $https = $server['HTTPS'] ?? '';
        $scheme = is_string($https) && $https !== '' && strtolower($https) !== 'off' ? 'https' : 'http';

        return $scheme . '://' . (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':' . $port;
    }

    /** scheme://host[:port] of the request; only its host is used, as the probe's Host header. */
    public static function requestOrigin(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $port = $uri->getPort();

        return $uri->getScheme() . '://' . $uri->getHost() . ($port !== null ? ':' . $port : '');
    }
}
