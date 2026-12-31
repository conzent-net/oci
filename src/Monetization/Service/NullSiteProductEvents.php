<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

/** {@see SiteProductEvents} where there is no event table: records nothing. */
final class NullSiteProductEvents implements SiteProductEvents
{
    public function momentSeen(int $siteId, string $moment): void {}

    public function planChanged(int $siteId, string $fromPlan, string $toPlan): void {}
}
