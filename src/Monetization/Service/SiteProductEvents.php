<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

/**
 * The free plan's product events on the web app: an upgrade moment
 * seen, and an upgrade from the free plan.
 *
 * The core app has no shop to key an event by, so implementations key it by
 * a hashed site reference only: an HMAC of the site's id under a key derived
 * from the server's secret. No domain, user, email, IP or name is recorded,
 * and properties are fixed words (the moment, the plans).
 *
 * The default does nothing ({@see NullSiteProductEvents}); the cloud binds a
 * recorder that writes to the product event table. An event is
 * never worth a failed page: implementations never throw.
 */
interface SiteProductEvents
{
    /** A moment shown to the site's owner; recorded at most once a month per moment. */
    public function momentSeen(int $siteId, string $moment): void;

    /** The site's account left the free plan; the last moment seen goes with it. */
    public function planChanged(int $siteId, string $fromPlan, string $toPlan): void;
}
