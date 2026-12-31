<?php

declare(strict_types=1);

namespace OCI\Infrastructure\GeoIp;

/** Where a new state file comes from. */
interface StateFileSource
{
    /**
     * When the newest file was published, as a Unix time. That can be hours
     * after the build date inside the file.
     */
    public function publishedAt(): int;

    /** Writes the newest archive (tar.gz) to $path. */
    public function download(string $path): void;
}
