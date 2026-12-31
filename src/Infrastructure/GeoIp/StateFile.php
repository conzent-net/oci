<?php

declare(strict_types=1);

namespace OCI\Infrastructure\GeoIp;

use GeoIp2\Database\Reader;

/** Where the US state file lives and how old it may be. */
final class StateFile
{
    public const MAXMIND = 'GeoLite2-City.mmdb';
    public const DBIP = 'dbip-city-lite.mmdb';

    /**
     * A file built longer ago than this is not used: the state is unknown.
     * MaxMind's licence also wants an old file gone 30 days after a new one.
     */
    public const MAX_AGE_DAYS = 30;

    /**
     * var/geoip is on the volume that survives a deploy; the refresh writes
     * there. storage/geoip is where a file was placed by hand before that.
     *
     * @return list<string>
     */
    public static function directories(string $basePath): array
    {
        return [$basePath . '/var/geoip', $basePath . '/storage/geoip'];
    }

    public static function isCurrent(Reader $database, int $now): bool
    {
        return $now - $database->metadata()->buildEpoch <= self::MAX_AGE_DAYS * 86400;
    }
}
