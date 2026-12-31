<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

use OCI\Shared\Service\EditionService;
use OCI\Site\Service\SelectedSite;

/**
 * Which areas of the app the plan leaves out, for the small "Paid" tag on a
 * menu entry.
 *
 * A menu entry names the feature key it needs (`feature` in a module's menu
 * definition) and the sidebar's one `paid_tag` macro asks the `paid_areas`
 * Twig global, `paid_areas.lacks(current_user, key, siteId)`. Paying plans,
 * enterprise accounts, admins and the self-hosted edition see no tag. This
 * only marks the menu: every handler behind it checks the plan itself.
 *
 * A site's area (A/B testing, revenue impact) is asked for the selected site
 * ({@see SelectedSite}, the rule the pages use), through
 * {@see SiteEntitlement}, so the tag and the page agree: a free Shopify store
 * under a paying account is tagged, a paid store under a free account is
 * not. An account's area (the agency dashboard), or an account with no site,
 * is asked for the account.
 */
final class PaidAreas
{
    /**
     * The menu areas a free plan sees marked as paid, with the module whose
     * menu entry carries the key: A/B testing, the full revenue impact view
     * (its free view stays open) and the agency dashboard.
     */
    public const AREAS = [
        FreePlanRules::AB_TESTING => 'ABTest',
        FreePlanRules::REVENUE_IMPACT => 'Impact',
        FreePlanRules::AGENCY_DASHBOARD => 'Agency',
    ];

    /** The areas that belong to one site, asked for the selected site. */
    public const SITE_AREAS = [
        FreePlanRules::AB_TESTING,
        FreePlanRules::REVENUE_IMPACT,
    ];

    /**
     * @param array<string, mixed>|null $cookies the request's cookies; null
     *                                           reads them when asked
     */
    public function __construct(
        private readonly EditionService $edition,
        private readonly ?SubscriptionService $accounts = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
        private readonly ?SelectedSite $selectedSite = null,
        private readonly ?array $cookies = null,
    ) {}

    /**
     * @param mixed $user   the `current_user` Twig global (null for a guest)
     * @param mixed $siteId the site the page shows, when it has one (a page's
     *                      `siteId`, an int or a numeric string)
     */
    public function lacks(mixed $user, string $feature, mixed $siteId = null): bool
    {
        if (!$this->edition->arePlanLimitsEnforced() || $this->accounts === null || !\is_array($user)) {
            return false;
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0 || ($user['role'] ?? '') === 'admin') {
            return false;
        }

        $selected = $this->selectedSiteId($userId, $feature, is_numeric($siteId) ? (int) $siteId : null);
        if ($selected > 0 && $this->siteEntitlement !== null) {
            return !$this->siteEntitlement->allowsFeatureForSite($selected, $feature, $userId);
        }

        return !$this->accounts->allowsFeature($userId, $feature);
    }

    private function selectedSiteId(int $userId, string $feature, ?int $siteId): int
    {
        if ($this->selectedSite === null || !\in_array($feature, self::SITE_AREAS, true)) {
            return 0;
        }

        return $this->selectedSite->idForUser($userId, $this->cookies ?? $_COOKIE, $siteId);
    }
}
