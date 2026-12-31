<?php

declare(strict_types=1);

namespace OCI\Infrastructure\GeoIp;

use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /api/v1/geo_ip — Returns visitor's country and EU status, and the state
 * of a visitor in the US.
 *
 * Response: {"country": "dk", "in_eu": true, "us_state": ""}
 *           {"country": "us", "in_eu": false, "us_state": "CA"}
 *           {"in_eu": false, "us_state": ""} when the country is unknown
 *
 * The script takes any "country" as an answer. Without one it follows the
 * site's setting for a location that could not be found (geo_fail_open).
 *
 * Nothing else about the location, and never the IP, is sent to the browser.
 *
 * Used by the consent script for geo-targeted banners (GDPR vs CCPA).
 * Includes CORS headers since the script runs on customer sites.
 */
final class GeoIpHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly GeoIpService $geoIpService,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $ip = $this->resolveClientIp($request);
        $result = $this->geoIpService->lookup($ip);

        $answer = [
            'country' => $result['country'],
            'in_eu' => $result['in_eu'],
            'us_state' => $result['us_state'],
        ];
        if ($result['country'] === 'unknown') {
            unset($answer['country']);
        }

        return ApiResponse::json($answer)
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    private function resolveClientIp(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();

        // Cloudflare: most reliable — always the actual connecting client IP
        $cfIp = $request->getHeaderLine('CF-Connecting-IP');
        if ($cfIp !== '') {
            return trim($cfIp);
        }

        // Check proxy headers (trusted in Docker/nginx setup)
        $forwardedFor = $request->getHeaderLine('X-Forwarded-For');
        if ($forwardedFor !== '') {
            // Take the first (client) IP from the chain
            $ips = array_map('trim', explode(',', $forwardedFor));
            return $ips[0];
        }

        $realIp = $request->getHeaderLine('X-Real-IP');
        if ($realIp !== '') {
            return $realIp;
        }

        return $serverParams['REMOTE_ADDR'] ?? '127.0.0.1';
    }
}
