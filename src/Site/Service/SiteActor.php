<?php

declare(strict_types=1);

namespace OCI\Site\Service;

/**
 * Who is changing a site, for the services both front ends share.
 *
 * The site itself is resolved and proven by the caller before a service is
 * asked anything: the dashboard handler checks the session user owns the site
 * ({@see SiteAccess}), the Shopify API takes the one site bound to the shop in
 * the session token. A service that takes a site id and an actor therefore
 * never decides ownership; it applies the rules (plan, law, safe values) and
 * records who acted.
 *
 * The user id is the site's owner in both cases: the signed-in owner on the
 * dashboard (agencies act by impersonating the customer, so the session user
 * is the owner), and the shop's internal owner record for Shopify. Plan
 * answers go through the per-site forms ({@see \OCI\Monetization\Service\SiteEntitlement}),
 * which read a Shopify site's own plan and every other site's account plan.
 */
final class SiteActor
{
    public const DASHBOARD = 'dashboard';
    public const SHOPIFY = 'shopify';

    private function __construct(
        public readonly int $userId,
        public readonly string $channel,
        public readonly ?string $ipAddress = null,
        public readonly ?string $userAgent = null,
    ) {}

    /** The signed-in owner on the dashboard. */
    public static function dashboardUser(int $userId, ?string $ipAddress = null, ?string $userAgent = null): self
    {
        return new self($userId, self::DASHBOARD, $ipAddress, $userAgent);
    }

    /** A merchant in the Shopify admin, acting as the shop's internal owner record. */
    public static function shopifyShop(int $ownerUserId, ?string $ipAddress = null, ?string $userAgent = null): self
    {
        return new self($ownerUserId, self::SHOPIFY, $ipAddress, $userAgent);
    }

    public function isShopify(): bool
    {
        return $this->channel === self::SHOPIFY;
    }
}
