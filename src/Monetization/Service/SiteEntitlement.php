<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

/**
 * What one site is entitled to, and who bills it.
 *
 * One store, one billing channel:
 *
 * - A **Shopify site** carries a `channel = shopify` row in oci_subscriptions
 *   (one per site, written only by the Shopify module, in any status for as
 *   long as the store is bound). Its plan is that row's plan while the row is
 *   live, otherwise the free plan. It never reads the account's Stripe plan,
 *   is never enterprise-unrestricted, and never hits a view limit.
 * - Every other site is a **Stripe site**: its plan is the account's plan,
 *   exactly as {@see SubscriptionService::getPlanKey()} answers today.
 *
 * It reads rows through {@see SubscriptionService} only, never the billing
 * repository: the self-hosted edition ships without that repository and with
 * a stub service that answers "no Shopify row" (and is not wired there).
 */
final class SiteEntitlement
{
    /** Must match SubscriptionRepositoryInterface::CHANNEL_* (tested). */
    public const CHANNEL_STRIPE = 'stripe';
    public const CHANNEL_SHOPIFY = 'shopify';

    private const LIVE_STATUSES = ['trialing', 'active'];

    public function __construct(
        private readonly PricingService $pricing,
        private readonly SubscriptionService $accounts,
    ) {}

    /** Who bills this site: 'shopify' or 'stripe'. */
    public function channelForSite(int $siteId): string
    {
        return $this->shopifyRow($siteId) !== null ? self::CHANNEL_SHOPIFY : self::CHANNEL_STRIPE;
    }

    public function isShopifySite(int $siteId): bool
    {
        return $this->channelForSite($siteId) === self::CHANNEL_SHOPIFY;
    }

    /**
     * The paid plan key of a site, or null when it has none (the free plan,
     * or enterprise on the Stripe side), mirroring getPlanKey().
     *
     * @param int|null $ownerUserId the site's owner when the caller has it;
     *                              looked up otherwise
     */
    public function planKeyForSite(int $siteId, ?int $ownerUserId = null): ?string
    {
        $row = $this->shopifyRow($siteId);
        if ($row !== null) {
            return $this->shopifyPlanKey($row);
        }

        $ownerUserId ??= $this->accounts->findSiteOwnerId($siteId);

        return $ownerUserId !== null ? $this->accounts->getPlanKey($ownerUserId) : null;
    }

    /** The plan a site is entitled to right now; 'free' when it has no paid plan. */
    public function effectivePlanKeyForSite(int $siteId, ?int $ownerUserId = null): string
    {
        return $this->planKeyForSite($siteId, $ownerUserId) ?? PricingService::FREE_PLAN;
    }

    /**
     * Per-site form of {@see SubscriptionService::allowsFeature()}. A Shopify
     * site answers from its own plan only.
     */
    public function allowsFeatureForSite(int $siteId, string $featureKey, ?int $ownerUserId = null): bool
    {
        $row = $this->shopifyRow($siteId);
        if ($row !== null) {
            return $this->pricing->hasFeature($this->shopifyPlanKey($row) ?? PricingService::FREE_PLAN, $featureKey);
        }

        $ownerUserId ??= $this->accounts->findSiteOwnerId($siteId);

        return $ownerUserId !== null && $this->accounts->allowsFeature($ownerUserId, $featureKey);
    }

    /**
     * Per-site form of {@see SubscriptionService::effectiveLimit()} (0 = unlimited).
     */
    public function effectiveLimitForSite(int $siteId, string $limitKey, ?int $ownerUserId = null): int
    {
        $row = $this->shopifyRow($siteId);
        if ($row !== null) {
            return $this->pricing->getLimit($this->shopifyPlanKey($row) ?? PricingService::FREE_PLAN, $limitKey);
        }

        $ownerUserId ??= $this->accounts->findSiteOwnerId($siteId);

        return $ownerUserId !== null
            ? $this->accounts->effectiveLimit($ownerUserId, $limitKey)
            : $this->pricing->getLimit(PricingService::FREE_PLAN, $limitKey);
    }

    /** @return array<string, mixed>|null */
    private function shopifyRow(int $siteId): ?array
    {
        if ($siteId <= 0) {
            return null;
        }

        return $this->accounts->findShopifyRowForSite($siteId);
    }

    /**
     * The plan a Shopify row gives while it is live. Only a channel plan of
     * the Shopify channel counts: a row that somehow holds a Stripe plan key
     * (or 'free', or anything unknown) gives the free plan, never a Stripe
     * plan's features.
     *
     * @param array<string, mixed> $row
     */
    private function shopifyPlanKey(array $row): ?string
    {
        if (!\in_array((string) ($row['status'] ?? ''), self::LIVE_STATUSES, true)) {
            return null;
        }

        $planKey = (string) ($row['plan_key'] ?? '');

        return $this->pricing->channelOfPlan($planKey) === self::CHANNEL_SHOPIFY ? $planKey : null;
    }
}
