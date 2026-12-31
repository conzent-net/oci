<?php

declare(strict_types=1);

namespace OCI\Infrastructure\GeoIp;

/**
 * MaxMind's permalink for GeoLite2 City, with the account's id and license key
 * as Basic auth. MaxMind redirects the download to its storage host; curl does
 * not send the credentials on to another host.
 *
 * A HEAD request answers with the date of publication and does not count
 * against the daily download limit.
 */
final class MaxMindSource implements StateFileSource
{
    private const URL = 'https://download.maxmind.com/geoip/databases/GeoLite2-City/download?suffix=tar.gz';
    private const MAX_BYTES = 200 * 1024 * 1024;

    public function __construct(
        private readonly string $accountId,
        #[\SensitiveParameter]
        private readonly string $licenseKey,
        private readonly string $url = self::URL,
    ) {}

    public function publishedAt(): int
    {
        $modified = '';
        $this->request([
            CURLOPT_NOBODY => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$modified): int {
                if (stripos($line, 'last-modified:') === 0) {
                    $modified = trim(substr($line, 14));
                }

                return \strlen($line);
            },
        ]);

        $time = $modified === '' ? false : strtotime($modified);
        if ($time === false) {
            throw new \RuntimeException('MaxMind gave no date of publication');
        }

        return $time;
    }

    public function download(string $path): void
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new \RuntimeException('The download cannot be written');
        }

        try {
            $this->request([
                CURLOPT_FILE => $file,
                CURLOPT_TIMEOUT => 240,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => static fn (\CurlHandle $handle, $total, $received): int
                    => $received > self::MAX_BYTES ? 1 : 0,
            ]);
        } finally {
            fclose($file);
        }
    }

    /** @return array<int, mixed> what every request to MaxMind is sent with */
    public function options(): array
    {
        return [
            CURLOPT_USERPWD => $this->accountId . ':' . $this->licenseKey,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
        ];
    }

    /** @param array<int, mixed> $options */
    private function request(array $options): void
    {
        $handle = curl_init($this->url);
        curl_setopt_array($handle, $this->options() + $options);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($handle);

        if ($ok === false || $status !== 200) {
            throw new \RuntimeException("MaxMind answered HTTP {$status}, curl error {$error}");
        }
    }
}
