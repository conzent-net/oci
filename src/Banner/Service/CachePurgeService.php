<?php

declare(strict_types=1);

namespace OCI\Banner\Service;

use OCI\Infrastructure\Alert\GapWebhook;
use OCI\Site\Service\DomainNormaliser;
use Psr\Log\LoggerInterface;

/**
 * Purges caches after script regeneration.
 *
 * Handles:
 *  - Cloudflare Edge cache (per-URL purge via API)
 *  - OPCache reset (invalidate compiled PHP files)
 *  - Browser cache (handled via version query param — see ScriptGenerationService)
 *  - Redis cache (site-level config cache)
 *
 * Not final: the two-way integration test of the Shopify app and the web app
 * (tests/Integration/Shopify) puts a recording subclass in its place, so a
 * save is seen to purge without calling Cloudflare.
 */
class CachePurgeService
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?GapWebhook $gaps = null,
    ) {}

    /**
     * Purge all caches for a site's generated script.
     */
    public function purgeForSite(string $websiteKey, string $domain = ''): void
    {
        $scriptPath = 'sites_data/' . $websiteKey . '/script.js';

        $this->purgeCloudflare($scriptPath, $domain);
        // version.json is edge-cacheable (60s + stale windows) since the
        // offline-resilience work, so every regeneration and kill-switch
        // flip must purge it explicitly or the edge would serve the old
        // version hash for up to a minute.
        $appUrl = rtrim($_ENV['APP_URL'] ?? '', '/');
        $versionUrl = $appUrl . '/sites_data/' . $websiteKey . '/version.json';
        $this->purgeCloudflareUrls([$versionUrl]);
        // Browsers fetch it cross-origin, and Cloudflare stores a separate
        // copy per Origin that the plain URL does not clear. A request of its
        // own: the API takes a list of URLs or a list of objects, not a mix.
        $originEntries = $this->originEntries($versionUrl, $domain);
        if ($originEntries !== []) {
            $this->purgeCloudflareUrls($originEntries);
        }
        $this->purgeOpcache();
        $this->purgeRedis($websiteKey);
    }

    /**
     * Purge the shared CMP loader and its companion statics from Cloudflare edge cache.
     */
    public function purgeLoader(): void
    {
        $appUrl = rtrim($_ENV['APP_URL'] ?? '', '/');
        $this->purgeCloudflareUrls([
            $appUrl . '/c/consent.js',
            $appUrl . '/c/shopify.js',
        ]);
    }

    /**
     * Purge Cloudflare edge cache for a site's script URLs.
     */
    private function purgeCloudflare(string $scriptPath, string $domain): void
    {
        $appUrl = rtrim($_ENV['APP_URL'] ?? '', '/');
        $urls = [$appUrl . '/' . $scriptPath];

        if ($domain !== '') {
            $cleanDomain = (string) preg_replace('#^https?://#i', '', $domain);
            $urls[] = 'https://' . $cleanDomain . '/' . $scriptPath;
            $urls[] = 'http://' . $cleanDomain . '/' . $scriptPath;
        }

        $this->purgeCloudflareUrls($urls);
    }

    /**
     * Purge entries for the copies of a URL stored for the site's own Origin,
     * with and without www. None when the domain is missing or no hostname.
     *
     * @return list<array{url: string, headers: array{Origin: string}}>
     */
    private function originEntries(string $url, string $domain): array
    {
        $domains = new DomainNormaliser();
        $host = $domains->normalise($domain);
        if (!$domains->isHostname($domains->stripPort($host))) {
            return [];
        }

        return [
            ['url' => $url, 'headers' => ['Origin' => 'https://' . $host]],
            ['url' => $url, 'headers' => ['Origin' => 'https://' . $domains->wwwTwin($host)]],
        ];
    }

    /**
     * Purge specific URLs from Cloudflare edge cache.
     *
     * @param list<string>|list<array{url: string, headers: array<string, string>}> $urls
     */
    private function purgeCloudflareUrls(array $urls): void
    {
        $zoneId = $_ENV['CLOUDFLARE_ZONE_ID'] ?? '';
        $apiToken = $_ENV['CLOUDFLARE_API_TOKEN'] ?? '';

        if ($zoneId === '' || $apiToken === '') {
            return;
        }

        [$httpCode, $response] = $this->sendPurge($zoneId, $apiToken, ['files' => $urls]);

        if ($httpCode >= 200 && $httpCode < 300) {
            $this->logger->info('Cloudflare cache purged', ['urls' => $urls]);
            $this->gaps?->resolve('key-cloudflare');
        } else {
            $this->logger->warning('Cloudflare purge failed', [
                'http_code' => $httpCode,
                'response' => $response,
                'urls' => $urls,
            ]);
            // A token Cloudflare no longer accepts leaves visitors on a stale
            // loader after every runtime change, and nothing else notices.
            if ($httpCode === 401 || $httpCode === 403) {
                $this->gaps?->open('key-cloudflare', 2, 'Cloudflare API token rejected', 'A cache purge after a script change was refused. Replace CLOUDFLARE_API_TOKEN in the app\'s environment settings and restart.');
            }
        }
    }

    /**
     * Seam for tests: the call to Cloudflare's purge API.
     *
     * @param array{files: list<string>|list<array{url: string, headers: array<string, string>}>} $body
     * @return array{0: int, 1: string|bool} HTTP status and response body
     */
    protected function sendPurge(string $zoneId, string $apiToken, array $body): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => 'https://api.cloudflare.com/client/v4/zones/' . $zoneId . '/purge_cache',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiToken,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$httpCode, $response];
    }

    /**
     * Reset OPCache to ensure PHP picks up any changed files.
     */
    private function purgeOpcache(): void
    {
        if (\function_exists('opcache_reset')) {
            opcache_reset();
        }
    }

    /**
     * Clear Redis cache entries for a specific site.
     */
    public function purgeRedis(string $websiteKey): void
    {
        try {
            $redisUrl = $_ENV['REDIS_URL'] ?? '';
            if ($redisUrl === '') {
                return;
            }

            $redis = $this->createRedis($redisUrl);
            // SCAN in small steps instead of KEYS, which walks the whole
            // keyspace in one blocking call on a Redis shared with queues.
            $count = 0;
            $cursor = '0';
            do {
                [$cursor, $keys] = $redis->scan($cursor, ['MATCH' => 'oci:site:' . $websiteKey . ':*', 'COUNT' => 100]);
                $keys = array_values(array_unique($keys));
                if ($keys !== []) {
                    $redis->del($keys);
                    $count += \count($keys);
                }
            } while ((string) $cursor !== '0');
            if ($count > 0) {
                $this->logger->info('Redis cache cleared', ['key' => $websiteKey, 'count' => $count]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Redis purge failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Seam for tests: the client used for the Redis purge.
     */
    protected function createRedis(string $url): object
    {
        return new \Predis\Client($url);
    }
}
