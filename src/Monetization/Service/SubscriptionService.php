<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

/**
 * Subscription service stub for Community Edition.
 *
 * In the Cloud Edition, this is replaced with the full Stripe-backed implementation.
 * In the Community Edition, this class is never instantiated — all constructor
 * injections are nullable and default to null. This stub exists solely to satisfy
 * PHP's type-hint autoloading.
 */
final class SubscriptionService
{
    public function hasActiveAccess(int $userId): bool
    {
        return true;
    }

    public function getPlanKey(int $userId): string
    {
        return 'community';
    }

    public function getEffectivePlanKey(int $userId): string
    {
        return 'community';
    }

    public function isOnFreePlan(int $userId): bool
    {
        return false; // Self-hosted has no plans
    }

    public function isEnterprise(int $userId): bool
    {
        return false;
    }

    public function allowsFeature(int $userId, string $featureKey): bool
    {
        return true; // Self-hosted: everything unlocked
    }

    public function effectiveLimit(int $userId, string $limitKey): int
    {
        return 0; // 0 = unlimited
    }

    public function getAllowedDomainCount(int $userId): int
    {
        return 0; // 0 = unlimited
    }

    public function getEffectiveDomainAllowance(int $userId): int
    {
        return 0; // 0 = unlimited
    }

    /** @return list<int> Self-hosted has no Shopify channel. */
    public function shopifySiteIds(int $userId, bool $activeOnly = false): array
    {
        return [];
    }

    public function findShopifyRowForSite(int $siteId): ?array
    {
        return null;
    }

    public function findSiteOwnerId(int $siteId): ?int
    {
        return null;
    }

    public function getActiveSubscription(int $userId): ?array
    {
        return null;
    }
}
