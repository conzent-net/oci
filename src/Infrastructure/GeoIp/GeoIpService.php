<?php

declare(strict_types=1);

namespace OCI\Infrastructure\GeoIp;

use GeoIp2\Database\Reader;

/**
 * Resolves visitor IP to country from files on this server:
 *
 *   1. Local/private IP → "local"
 *   2. The city file on this server → country (see UsStateLookup)
 *   3. MaxMind GeoLite2 Country → country (if DB present and IP found)
 *   4. In neither file → "unknown"
 *
 * No outside service is asked: a visitor's address is not sent to anyone.
 * For a visitor in the US the state is added, from the same city file.
 */
final class GeoIpService
{
    /** EEA + UK country codes (ISO 3166-1 alpha-2, lowercase) */
    public const EU_COUNTRIES = [
        'at', 'be', 'bg', 'hr', 'cy', 'cz', 'dk', 'ee', 'fi', 'fr',
        'de', 'gr', 'hu', 'ie', 'it', 'lv', 'lt', 'lu', 'mt', 'nl',
        'pl', 'pt', 'ro', 'sk', 'si', 'es', 'se',
        // EEA (non-EU)
        'is', 'li', 'no',
        // UK (post-Brexit, still uses GDPR-equivalent)
        'gb',
    ];

    private ?Reader $reader = null;
    private string $dbPath;

    public function __construct(
        string $storagePath = '',
        private readonly UsStateLookup $usStates = new UsStateLookup(),
    ) {
        $this->dbPath = $storagePath !== ''
            ? $storagePath
            : dirname(__DIR__, 3) . '/storage/geoip/GeoLite2-Country.mmdb';

        if (file_exists($this->dbPath)) {
            try {
                $this->reader = new Reader($this->dbPath);
            } catch (\Throwable) {
                // Corrupted DB — fall through to fallback
            }
        }
    }

    /**
     * @return array{country: string, in_eu: bool, source: string, us_state: string}
     *         us_state is a two-letter code, or "" outside the US and when unknown
     */
    public function lookup(string $ip): array
    {
        $result = $this->lookupCountry($ip);
        $result['us_state'] = strtolower($result['country']) === 'us' ? $this->usStates->find($ip) : '';

        return $result;
    }

    /**
     * @return array{country: string, in_eu: bool, source: string}
     */
    private function lookupCountry(string $ip): array
    {
        // 1. Skip local/private IPs
        if ($this->isLocalIp($ip)) {
            return [
                'country' => 'local',
                'in_eu' => false,
                'source' => 'local',
            ];
        }

        // 2. The city file, which also gives the US state
        $country = $this->usStates->country($ip);
        if ($country !== '') {
            return [
                'country' => $country,
                'in_eu' => $this->isEuCountry($country),
                'source' => 'city_file',
            ];
        }

        // 3. Try MaxMind's country file
        if ($this->reader !== null) {
            $result = $this->lookupMaxMind($ip);
            if ($result['country'] !== 'unknown') {
                return $result;
            }
        }

        // 4. No file on this server knows the address
        return [
            'country' => 'unknown',
            'in_eu' => false,
            'source' => 'none',
        ];
    }

    /**
     * Whether a country falls under the "EU" geo target: the EU, the rest of
     * the EEA and the UK. This list is the only authority. A provider's own
     * "in EU" flag means EU membership proper and leaves the UK, Norway,
     * Iceland and Liechtenstein out.
     */
    public function isEuCountry(string $country): bool
    {
        return \in_array(strtolower($country), self::EU_COUNTRIES, true);
    }

    public function isAvailable(): bool
    {
        return $this->reader !== null;
    }

    /**
     * @return array{country: string, in_eu: bool, source: string}
     */
    private function lookupMaxMind(string $ip): array
    {
        try {
            $record = $this->reader->country($ip);
            $country = strtolower($record->country->isoCode ?? 'unknown');

            return [
                'country' => $country,
                'in_eu' => $this->isEuCountry($country),
                'source' => 'maxmind',
            ];
        } catch (\Throwable) {
            return [
                'country' => 'unknown',
                'in_eu' => false,
                'source' => 'maxmind_error',
            ];
        }
    }

    private function isLocalIp(string $ip): bool
    {
        if ($ip === '' || $ip === '127.0.0.1' || $ip === '::1' || $ip === 'localhost') {
            return true;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
