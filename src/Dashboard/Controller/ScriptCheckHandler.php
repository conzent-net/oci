<?php

declare(strict_types=1);

namespace OCI\Dashboard\Controller;

use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Infrastructure\Http\UrlGuard;
use OCI\Http\Response\ApiResponse;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\SiteAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * POST /app/preview/script-check — Check if the consent script is installed on a site.
 *
 * Fetches the site's HTML server-side (to avoid CORS) and checks for
 * the presence of the Conzent/OCI consent script tag, and for a Google tag
 * that stands above it (the load order check of the Diagnostics page).
 */
final class ScriptCheckHandler implements RequestHandlerInterface
{
    private const HTTP_TIMEOUT = 8;

    /**
     * @param (\Closure(array<string, mixed>, array<string, mixed>): array{checks: list<object>, facts: array<string, mixed>})|null $analyzeHomepage
     *        The Diagnostics module's homepage analysis (fetch result, site row).
     *        Null in the open-source edition, which does not ship that module:
     *        the load order is then skipped.
     */
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly LoggerInterface $logger,
        private readonly SiteAccess $siteAccess,
        private readonly UrlGuard $urlGuard,
        private readonly ?\Closure $analyzeHomepage = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::error('Unauthorized', 401);
        }

        /** @var array<string, mixed> $body */
        $body = (array) ($request->getParsedBody() ?? []);
        $siteId = (int) ($body['site_id'] ?? 0);

        if ($siteId <= 0) {
            return ApiResponse::error('Invalid site ID', 422);
        }

        if (!$this->siteAccess->owns($user, $siteId)) {
            return ApiResponse::error('Site not found', 404);
        }

        $site = $this->siteRepo->findById($siteId);
        if ($site === null) {
            return ApiResponse::error('Site not found', 404);
        }

        $domain = (string) ($site['domain'] ?? '');

        if ($domain === '') {
            return ApiResponse::success([
                'installed' => false,
                'domain' => '',
                'reason' => 'No domain configured for this site.',
                'load_order' => self::unknownLoadOrder(),
            ]);
        }

        // Fetch the site's HTML — strip protocol from domain if present
        $cleanDomain = (string) preg_replace('#^https?://#i', '', $domain);

        // In Docker, localhost domains aren't reachable from the app container.
        // Map localhost:PORT → the Docker service name (testsite:80).
        if (preg_match('#^localhost(?::(\d+))?$#', $cleanDomain)) {
            $url = 'http://testsite';
        } else {
            $url = 'https://' . $cleanDomain;
        }
        $result = $this->checkScriptInstalled($url, $site);

        return ApiResponse::success($result + [
            'domain' => $domain,
            'load_order' => self::unknownLoadOrder(),
        ]);
    }

    /**
     * @param array<string, mixed> $site oci_sites row
     * @return array{installed: bool, reason: string, frameable: bool, load_order?: array{status: string, message: string, fix: string, fix_url: string, fix_links: list<array{label: string, url: string}>}}
     */
    private function checkScriptInstalled(string $url, array $site): array
    {
        try {
            [$html, $responseHeaders] = $this->fetch($url);

            if ($html === false) {
                // Try http:// fallback
                $httpUrl = str_replace('https://', 'http://', $url);
                [$html, $responseHeaders] = $this->fetch($httpUrl);

                if ($html === false) {
                    return [
                        'installed' => false,
                        'frameable' => false,
                        'reason' => 'Could not reach the website. Make sure the domain is accessible.',
                    ];
                }
            }

            return $this->inspectPage($html, $responseHeaders, $site);
        } catch (\Throwable $e) {
            $this->logger->warning('Script check failed: ' . $e->getMessage());

            return [
                'installed' => false,
                'frameable' => false,
                'reason' => 'Could not check the website: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * What a fetched homepage says about the installation.
     *
     * @param array<int, string> $headers Raw $http_response_header lines
     * @param array<string, mixed> $site oci_sites row
     * @return array{installed: bool, reason: string, frameable: bool, load_order: array{status: string, message: string, fix: string, fix_url: string, fix_links: list<array{label: string, url: string}>}}
     */
    public function inspectPage(string $html, array $headers, array $site): array
    {
        $patterns = [
            (string) ($site['website_key'] ?? ''), // Website key in script tag or data-key attribute
            '/c/consent.js',       // CMP loader script; the path keeps another vendor's "cookie-consent.js" out
            'conzent-cmp.js',      // CMP loader script (legacy path)
            'conzent.net',         // Conzent CDN
            'conzent_banner',      // Legacy script variable
            'oci-consent',         // OCI consent script
        ];

        $installed = false;
        foreach ($patterns as $pattern) {
            if ($pattern !== '' && stripos($html, $pattern) !== false) {
                $installed = true;
                break;
            }
        }

        return [
            'installed' => $installed,
            'frameable' => $this->isFrameable($headers, $html),
            'reason' => $installed
                ? 'Consent script detected on site.'
                : 'Consent script not found on the website. Add the script tag to your site\'s <head> section.',
            'load_order' => $this->loadOrder($html, $headers, $site),
        ];
    }

    /**
     * The Diagnostics page's own load order check, on the HTML already fetched.
     *
     * @param array<int, string> $headers Raw $http_response_header lines
     * @param array<string, mixed> $site oci_sites row
     * @return array{status: string, message: string, fix: string, fix_url: string, fix_links: list<array{label: string, url: string}>}
     */
    private function loadOrder(string $html, array $headers, array $site): array
    {
        if ($this->analyzeHomepage === null) {
            return self::unknownLoadOrder();
        }

        $statusCode = preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0] ?? '', $m) === 1 ? (int) $m[1] : 0;
        $named = [];
        foreach (\array_slice($headers, 1) as $header) {
            [$name, $value] = explode(':', $header, 2) + [1 => ''];
            $named[strtolower(trim($name))] = trim($value);
        }

        $analysis = ($this->analyzeHomepage)(
            ['ok' => true, 'body' => $html, 'headers' => $named, 'status_code' => $statusCode],
            $site,
        );
        foreach ($analysis['checks'] as $check) {
            if ($check->key === 'cmp_load_order') {
                return [
                    'status' => $check->status,
                    'message' => $check->evidence,
                    'fix' => $check->fix,
                    'fix_url' => $check->fixUrl,
                    'fix_links' => $check->fixLinks,
                ];
            }
        }

        return self::unknownLoadOrder();
    }

    /**
     * @return array{status: string, message: string, fix: string, fix_url: string, fix_links: list<array{label: string, url: string}>}
     */
    private static function unknownLoadOrder(): array
    {
        return [
            'status' => 'skip',
            'message' => 'The load order could not be checked.',
            'fix' => '',
            'fix_url' => '',
            'fix_links' => [],
        ];
    }

    /**
     * GET a page on the customer's domain, following up to five redirects by
     * hand so every hop goes through the UrlGuard. The domain is whatever the
     * site owner typed, so without this the server would fetch internal
     * addresses for them, directly or through a redirect.
     *
     * @return array{0: string|false, 1: array<int, string>}
     */
    private function fetch(string $url): array
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => self::HTTP_TIMEOUT,
                'ignore_errors' => true,
                'follow_location' => false,
                'header' => "User-Agent: OCI-ScriptCheck/1.0\r\n",
            ],
            'ssl' => [
                'verify_peer' => false, // Some sites have self-signed certs
            ],
        ]);

        for ($hop = 0; $hop <= 5; $hop++) {
            if (!$this->urlGuard->check($url)['ok']) {
                return [false, []];
            }

            $html = @file_get_contents($url, false, $context);
            /** @var array<int, string> $headers */
            $headers = $http_response_header ?? [];

            $location = null;
            if (preg_match('#^HTTP/\S+\s+3\d\d#', $headers[0] ?? '')) {
                foreach ($headers as $header) {
                    if (stripos($header, 'Location:') === 0) {
                        $location = trim(substr($header, 9));
                    }
                }
            }
            if ($location === null || $location === '') {
                return [$html, $headers];
            }

            $url = self::resolveLocation($url, $location);
        }

        return [false, []];
    }

    private static function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $p = parse_url($base);
        $scheme = $p['scheme'] ?? 'https';
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        $origin = $scheme . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');

        return $origin . (str_starts_with($location, '/') ? $location : '/' . $location);
    }

    /**
     * Check HTTP headers and HTML meta tags for frame-blocking directives.
     *
     * @param array<int, string> $headers Raw $http_response_header lines
     */
    private function isFrameable(array $headers, string $html): bool
    {
        // Check X-Frame-Options header
        foreach ($headers as $header) {
            if (stripos($header, 'X-Frame-Options') !== false) {
                $value = strtolower(trim(explode(':', $header, 2)[1] ?? ''));
                if ($value === 'deny' || $value === 'sameorigin') {
                    return false;
                }
            }
            // Check Content-Security-Policy frame-ancestors
            if (stripos($header, 'Content-Security-Policy') !== false) {
                $value = strtolower($header);
                if (preg_match('/frame-ancestors\s+[\'"]?none[\'"]?/', $value)) {
                    return false;
                }
                if (str_contains($value, 'frame-ancestors') && str_contains($value, "'self'")) {
                    return false;
                }
            }
        }

        // Check HTML meta http-equiv for X-Frame-Options
        if (preg_match('/<meta[^>]+http-equiv=["\']X-Frame-Options["\'][^>]+content=["\'](\w+)["\']/i', $html, $m)) {
            $val = strtolower($m[1]);
            if ($val === 'deny' || $val === 'sameorigin') {
                return false;
            }
        }

        return true;
    }
}
