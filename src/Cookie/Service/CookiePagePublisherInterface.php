<?php

declare(strict_types=1);

namespace OCI\Cookie\Service;

/**
 * Refreshes the public cookie database pages of cookies that were just
 * classified. Implemented by CookiePageGenerator; an interface so a batch
 * classification can be tested without writing files.
 */
interface CookiePagePublisherInterface
{
    /**
     * @param list<string> $cookieNames
     * @return int Cookie pages written
     */
    public function publishMany(array $cookieNames): int;
}
