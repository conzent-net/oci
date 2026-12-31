<?php

declare(strict_types=1);

namespace OCI\Site\Service;

use OCI\Monetization\Service\SiteEntitlement;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Site\Repository\SiteRepositoryInterface;

/**
 * What the web app may not do to a site that Shopify bills.
 *
 * A Shopify site (a `channel = shopify` row in oci_subscriptions) belongs to
 * its store: the store's domains come from Shopify, the site is turned on and
 * off by installing and uninstalling the app, it is removed by Shopify's
 * erase, and its plan is bought in the Shopify admin. Once a store is
 * connected to a Conzent login, the account holder, an agency signed in as
 * the customer and an admin signed in as the account all reach the site in
 * the web app, so every web path that would change one of those asks here
 * first. The answer depends on the site's channel only, never on who asks.
 *
 * The Shopify module itself never goes through these paths: provisioning,
 * the domain sync, the uninstall and the erase write through its own gateway.
 *
 * Without the billing module (the self-hosted edition) there are no Shopify
 * sites, and every answer is "allowed".
 */
final class ShopifySiteGuard
{
    public const CHANGE_DOMAIN = 'domain';
    public const CHANGE_ASSOCIATED_DOMAINS = 'associated_domains';
    public const CHANGE_STATUS = 'status';
    public const CHANGE_DELETE = 'delete';
    public const CHANGE_TRANSFER = 'transfer';
    public const CHANGE_PLAN = 'plan';

    /** The site's suspended_reason while the store has the app uninstalled. */
    public const UNINSTALLED_REASON = 'shopify_uninstalled';

    public const UNINSTALLED_MESSAGE = 'Uninstalled in Shopify: reinstall the app to bring the banner back.';

    public const PLAN_MESSAGE = 'Billed by Shopify: change the plan in the Conzent app in your Shopify admin.';

    public const ACCOUNT_DELETE_MESSAGE = 'Uninstall the Conzent app in Shopify first: this account holds a Shopify store that is still installed.';

    private const MESSAGES = [
        self::CHANGE_DOMAIN => 'This site is a Shopify store: its domain comes from Shopify and cannot be changed here.',
        self::CHANGE_ASSOCIATED_DOMAINS => 'This site is a Shopify store: its domains come from Shopify, so associated domains cannot be added or removed here.',
        self::CHANGE_STATUS => 'This site is a Shopify store: it is turned on and off by installing or uninstalling the Conzent app in Shopify.',
        self::CHANGE_DELETE => 'This site is a Shopify store: uninstall the Conzent app in Shopify to remove it.',
        self::CHANGE_TRANSFER => 'This site is a Shopify store and stays with the account the store is connected to.',
        self::CHANGE_PLAN => self::PLAN_MESSAGE,
    ];

    public function __construct(
        private readonly SiteRepositoryInterface $sites,
        private readonly ?SiteEntitlement $siteEntitlement = null,
        private readonly ?SubscriptionService $subscriptions = null,
    ) {}

    public function isShopifySite(int $siteId): bool
    {
        return $siteId > 0 && $this->siteEntitlement !== null && $this->siteEntitlement->isShopifySite($siteId);
    }

    /**
     * Why the web app refuses this change to the site, or null when it may
     * go ahead.
     *
     * @param self::CHANGE_* $change
     */
    public function refusal(int $siteId, string $change): ?string
    {
        if ($siteId <= 0) {
            return null;
        }

        // Suspended by the app's uninstall: only a reinstall resumes it, even
        // if its billing row were somehow gone.
        if ($change === self::CHANGE_STATUS && $this->isUninstalled($siteId)) {
            return self::UNINSTALLED_MESSAGE;
        }

        if (!$this->isShopifySite($siteId)) {
            return null;
        }

        return self::MESSAGES[$change] ?? self::MESSAGES[self::CHANGE_STATUS];
    }

    /**
     * The account holds a Shopify store whose app is still installed: its
     * site is live (not erased, not deleted) and not suspended by the
     * uninstall. Deleting such an account would leave the store's shop row
     * pointing at a deleted user.
     */
    public function holdsInstalledStore(int $userId): bool
    {
        if ($userId <= 0 || $this->subscriptions === null) {
            return false;
        }

        foreach ($this->subscriptions->shopifySiteIds($userId) as $siteId) {
            $site = $this->sites->findById((int) $siteId);
            if ($site === null || ($site['deleted_at'] ?? null) !== null || ($site['status'] ?? '') === 'deleted') {
                continue;
            }
            if (($site['suspended_reason'] ?? null) !== self::UNINSTALLED_REASON) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Shopify sites among these, by id, each with whether its store has
     * the app uninstalled. For list pages that mark them.
     *
     * @param list<array<string, mixed>> $siteRows
     * @return array<int, array{uninstalled: bool}>
     */
    public function shopifySitesAmong(array $siteRows): array
    {
        $marks = [];
        foreach ($siteRows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $uninstalled = ($row['suspended_reason'] ?? null) === self::UNINSTALLED_REASON;
            if ($id > 0 && ($uninstalled || $this->isShopifySite($id))) {
                $marks[$id] = ['uninstalled' => $uninstalled];
            }
        }

        return $marks;
    }

    private function isUninstalled(int $siteId): bool
    {
        $site = $this->sites->findById($siteId);

        return ($site['suspended_reason'] ?? null) === self::UNINSTALLED_REASON;
    }
}
