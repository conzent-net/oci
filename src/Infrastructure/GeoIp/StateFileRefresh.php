<?php

declare(strict_types=1);

namespace OCI\Infrastructure\GeoIp;

use GeoIp2\Database\Reader;
use OCI\Infrastructure\Alert\GapWebhook;
use OCI\Infrastructure\Filesystem\OwnedFile;
use Psr\Log\LoggerInterface;

/**
 * Keeps var/geoip/GeoLite2-City.mmdb new. Once a day it asks when the newest
 * file was published, downloads a newer one, checks it and swaps it in. After
 * ALERT_AFTER_DAYS without a new file it sends one alert, and one notice when
 * a new file is there again. A file too old to be used is removed.
 *
 * Without a source (no MaxMind account id and license key) it does nothing:
 * a file placed by hand is left alone.
 */
final class StateFileRefresh
{
    public const ALERT_AFTER_DAYS = 10;

    /** Public university networks: an address and the state it must give. */
    public const KNOWN_ADDRESSES = [
        '128.32.0.1' => 'CA',
        '128.143.0.1' => 'VA',
        '128.83.0.1' => 'TX',
    ];

    /** The same outside the US: the file also gives the country. */
    public const KNOWN_COUNTRIES = [
        '130.225.0.1' => 'dk',
        '129.67.0.1' => 'gb',
    ];

    private const CHECK_EVERY_SECONDS = 86400;
    private const MAX_FILE_BYTES = 300 * 1024 * 1024;
    private const MAX_ARCHIVE_BYTES = 400 * 1024 * 1024;

    /**
     * @param (\Closure(string, string): bool)|null $mail    subject and text of an alert
     * @param (\Closure(): int)|null                $clock
     * @param array<string, string>                 $knownAddresses
     * @param array<string, string>                 $knownCountries
     */
    public function __construct(
        private readonly string $basePath,
        private readonly ?StateFileSource $source,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $mail = null,
        private readonly ?GapWebhook $gaps = null,
        private readonly ?\Closure $clock = null,
        private readonly array $knownAddresses = self::KNOWN_ADDRESSES,
        private readonly array $knownCountries = self::KNOWN_COUNTRIES,
    ) {}

    /**
     * @return string "not configured", "not due", "up to date", "updated" or "failed"
     */
    public function run(bool $force = false): string
    {
        if ($this->source === null) {
            return 'not configured';
        }

        $directory = StateFile::directories($this->basePath)[0];
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('var/geoip cannot be created');
        }

        $now = $this->now();
        $checked = $this->stamp($directory . '/checked');
        if (!$force && $checked !== null && $now - $checked < self::CHECK_EVERY_SECONDS) {
            return 'not due';
        }
        file_put_contents($directory . '/checked', (string) $now);
        if ($this->stamp($directory . '/since') === null) {
            file_put_contents($directory . '/since', (string) $now);
        }

        $target = $directory . '/' . StateFile::MAXMIND;
        try {
            // The date of publication is compared with that of the last
            // download: it is later than the build date inside the file
            $published = $this->source->publishedAt();
            $have = $this->stamp($directory . '/published');
            if ($this->buildTime($target) !== null && $have !== null && $published <= $have) {
                $result = 'up to date';
            } else {
                $this->fetch($directory, $target);
                file_put_contents($directory . '/published', (string) $published);
                $result = 'updated';
            }
        } catch (\Throwable $e) {
            $this->logger->error('US state file refresh failed: ' . $e->getMessage());
            $result = 'failed';
        }

        $this->removeIfTooOld($target);
        $this->alert($directory, $target);
        OwnedFile::adopt($directory, $this->basePath . '/var', true);

        return $result;
    }

    private function fetch(string $directory, string $target): void
    {
        $archive = (string) tempnam($directory, 'dl-');
        $unpacked = (string) tempnam($directory, 'db-');
        try {
            $this->source?->download($archive);
            $this->unpack($archive, $unpacked);
            $this->verify($unpacked);
            chmod($unpacked, 0644);
            // In one step: a lookup sees the old file or the new one
            if (!rename($unpacked, $target)) {
                throw new \RuntimeException('The new file could not be put in place');
            }
        } finally {
            foreach ([$archive, $unpacked] as $temporary) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }
    }

    /**
     * Writes the one database of the tar.gz archive to $to. Names inside the
     * archive are never used as paths.
     */
    private function unpack(string $archive, string $to): void
    {
        if (file_get_contents($archive, false, null, 0, 2) !== "\x1f\x8b") {
            throw new \RuntimeException('The download is not a gzip archive');
        }

        $in = gzopen($archive, 'rb');
        $out = fopen($to, 'wb');
        if ($in === false || $out === false) {
            throw new \RuntimeException('The archive cannot be read');
        }

        try {
            $seen = 0;
            while (\strlen($header = (string) gzread($in, 512)) === 512) {
                $name = rtrim(substr($header, 0, 100), "\0");
                $size = (int) octdec(trim(substr($header, 124, 12), "\0 "));
                $padded = (int) (ceil($size / 512) * 512);
                $seen += 512 + $padded;
                if ($size > self::MAX_FILE_BYTES || $seen > self::MAX_ARCHIVE_BYTES) {
                    throw new \RuntimeException('The archive is too large');
                }

                $wanted = basename($name) === StateFile::MAXMIND && \in_array($header[156], ['0', "\0"], true);
                for ($left = $padded, $data = $size; $left > 0; $left -= \strlen($chunk)) {
                    $chunk = (string) gzread($in, min($left, 65536));
                    if ($chunk === '') {
                        throw new \RuntimeException('The archive is cut off');
                    }
                    if ($wanted && $data > 0) {
                        fwrite($out, substr($chunk, 0, $data));
                        $data -= \strlen($chunk);
                    }
                }
                if ($wanted) {
                    return;
                }
            }

            throw new \RuntimeException('The archive holds no city database');
        } finally {
            gzclose($in);
            fclose($out);
        }
    }

    private function verify(string $path): void
    {
        $database = new Reader($path);
        if (!str_contains($database->metadata()->databaseType, 'City')) {
            throw new \RuntimeException('The new file is not a city database');
        }
        if (!StateFile::isCurrent($database, $this->now())) {
            throw new \RuntimeException('The new file is already too old');
        }

        $states = new UsStateLookup($database);
        foreach ($this->knownAddresses as $ip => $state) {
            if ($states->find((string) $ip) !== $state) {
                throw new \RuntimeException("The new file does not give {$state} for a known address");
            }
        }
        foreach ($this->knownCountries as $ip => $country) {
            if ($states->country((string) $ip) !== $country) {
                throw new \RuntimeException("The new file does not give {$country} for a known address");
            }
        }
    }

    /** Null when there is no file or it cannot be opened. */
    private function buildTime(string $path): ?int
    {
        if (!is_file($path)) {
            return null;
        }
        try {
            return (new Reader($path))->metadata()->buildEpoch;
        } catch (\Throwable) {
            return null;
        }
    }

    private function removeIfTooOld(string $path): void
    {
        $built = $this->buildTime($path);
        if ($built !== null && $this->now() - $built > StateFile::MAX_AGE_DAYS * 86400) {
            unlink($path);
            $this->logger->warning('US state file removed: older than ' . StateFile::MAX_AGE_DAYS . ' days');
        }
    }

    private function alert(string $directory, string $target): void
    {
        $newest = $this->buildTime($target) ?? $this->stamp($directory . '/since') ?? $this->now();
        $stale = $this->now() - $newest > self::ALERT_AFTER_DAYS * 86400;
        $sent = is_file($directory . '/alerted');
        $days = self::ALERT_AFTER_DAYS;

        if ($stale) {
            // The gap list closes an event that is not renewed, so say it daily
            $this->gaps?->open('geoip-stale', 2, 'US state file is not updating', "No new file for {$days} days.");
            if (!$sent && $this->send(
                'ALERT: the US state file is not updating',
                "There has been no new US state file for {$days} days. Check the scheduler's log for "
                . "\"US state file refresh failed\". A file older than " . StateFile::MAX_AGE_DAYS
                . " days is removed, and every US visitor's state is then unknown.",
            )) {
                file_put_contents($directory . '/alerted', (string) $this->now());
            }

            return;
        }

        if ($sent) {
            $this->gaps?->resolve('geoip-stale');
            $this->send('Resolved: the US state file is updating again', 'A new US state file is in place. No action needed.');
            unlink($directory . '/alerted');
        }
    }

    private function send(string $subject, string $text): bool
    {
        if ($this->mail === null) {
            return false;
        }
        $sent = ($this->mail)($subject, $text);
        if (!$sent) {
            $this->logger->warning('US state file alert mail failed to send');
        }

        return $sent;
    }

    private function stamp(string $path): ?int
    {
        return is_file($path) ? (int) file_get_contents($path) : null;
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
