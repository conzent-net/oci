<?php

declare(strict_types=1);

namespace OCI\Infrastructure\GeoIp;

use GeoIp2\Database\Reader;
use GeoIp2\ProviderInterface;

/**
 * Finds the US state of a visitor's IP in a free city-level database on this
 * server: MaxMind GeoLite2 City or DB-IP City Lite. No outside service is
 * asked. Only the two-letter codes of the state and the country leave this
 * class; the city, the postcode and the coordinates in the record are never
 * read.
 *
 * Without a database file both are unknown. So it is with a broken file and
 * with one older than {@see StateFile::MAX_AGE_DAYS} days.
 */
final class UsStateLookup
{
    /** DB-IP City Lite names the state and has no code for it. */
    private const STATES = [
        'Alabama' => 'AL', 'Alaska' => 'AK', 'Arizona' => 'AZ', 'Arkansas' => 'AR',
        'California' => 'CA', 'Colorado' => 'CO', 'Connecticut' => 'CT', 'Delaware' => 'DE',
        'District of Columbia' => 'DC', 'Washington, D.C.' => 'DC', 'Florida' => 'FL',
        'Georgia' => 'GA', 'Hawaii' => 'HI', 'Idaho' => 'ID', 'Illinois' => 'IL',
        'Indiana' => 'IN', 'Iowa' => 'IA', 'Kansas' => 'KS', 'Kentucky' => 'KY',
        'Louisiana' => 'LA', 'Maine' => 'ME', 'Maryland' => 'MD', 'Massachusetts' => 'MA',
        'Michigan' => 'MI', 'Minnesota' => 'MN', 'Mississippi' => 'MS', 'Missouri' => 'MO',
        'Montana' => 'MT', 'Nebraska' => 'NE', 'Nevada' => 'NV', 'New Hampshire' => 'NH',
        'New Jersey' => 'NJ', 'New Mexico' => 'NM', 'New York' => 'NY', 'North Carolina' => 'NC',
        'North Dakota' => 'ND', 'Ohio' => 'OH', 'Oklahoma' => 'OK', 'Oregon' => 'OR',
        'Pennsylvania' => 'PA', 'Rhode Island' => 'RI', 'South Carolina' => 'SC',
        'South Dakota' => 'SD', 'Tennessee' => 'TN', 'Texas' => 'TX', 'Utah' => 'UT',
        'Vermont' => 'VT', 'Virginia' => 'VA', 'Washington' => 'WA', 'West Virginia' => 'WV',
        'Wisconsin' => 'WI', 'Wyoming' => 'WY',
    ];

    private bool $maxMind = false;

    /** @param list<string> $directories searched in order; none given = {@see StateFile::directories()} */
    public function __construct(
        private ?ProviderInterface $database = null,
        array $directories = [],
        ?int $now = null,
    ) {
        if ($this->database !== null) {
            return;
        }

        foreach ($directories ?: StateFile::directories(dirname(__DIR__, 3)) as $directory) {
            foreach ([StateFile::MAXMIND, StateFile::DBIP] as $file) {
                if (!is_file($directory . '/' . $file)) {
                    continue;
                }
                try {
                    $reader = new Reader($directory . '/' . $file);
                    if (!StateFile::isCurrent($reader, $now ?? time())) {
                        continue;
                    }
                } catch (\Throwable) {
                    continue; // Unreadable file: try the next one
                }
                $this->database = $reader;
                $this->maxMind = $file === StateFile::MAXMIND;

                return;
            }
        }
    }

    /** Is MaxMind's file the one in use? Its licence asks for a credit line. */
    public function usesMaxMind(): bool
    {
        return $this->maxMind;
    }

    /**
     * @return string two-letter country code in lower case such as "dk", or ""
     *                when unknown
     */
    public function country(string $ip): string
    {
        try {
            return strtolower($this->database?->city($ip)->country->isoCode ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return string two-letter state code such as "CA", or "" when unknown
     */
    public function find(string $ip): string
    {
        if ($this->database === null) {
            return '';
        }

        try {
            $record = $this->database->city($ip);
            if (strtoupper($record->country->isoCode ?? '') !== 'US') {
                return '';
            }

            $state = $record->subdivisions[0] ?? null;
            $code = strtoupper($state->isoCode ?? '');
            if (\in_array($code, self::STATES, true)) {
                return $code;
            }

            return self::STATES[$state->names['en'] ?? ''] ?? '';
        } catch (\Throwable) {
            return '';
        }
    }
}
