<?php

declare(strict_types=1);

namespace OCI\Site\Service;

use OCI\Compliance\Repository\PrivacyFrameworkRepositoryInterface;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Shared\Service\EditionService;

/**
 * Which privacy frameworks a site's plan lets it add: the one rule of {@see FreePlanRules::frameworkAllowed()}, shared with
 * the Shopify framework step.
 *
 * - **Free:** {@see FreePlanRules::FREE_FRAMEWORKS} only (GDPR with the
 *   ePrivacy Directive). A framework the site already holds
 *   stays: shown, removable, and once removed it cannot be
 *   added again. The old count rule does not apply to the free plan.
 * - **Paid:** every framework, with no count. No paid plan is limited, the
 *   legacy personal plan included: the
 *   `max_privacy_frameworks` value in a plan definition is not applied.
 * - **Unrestricted:** the self-hosted edition, or no billing wired.
 *
 * "Paid" is the plan carrying {@see FreePlanRules::GLOBAL_FRAMEWORKS}, asked
 * per site through {@see SiteEntitlement}, so a Shopify site answers from its
 * own plan and every other site from its owner's.
 */
final class SiteFrameworkPlan
{
    /** The refusal of a locked framework: the Shopify step's words. */
    public const PAID_MESSAGE = 'This framework comes with a paid plan.';

    public function __construct(
        private readonly PrivacyFrameworkRepositoryInterface $frameworks,
        private readonly EditionService $edition,
        private readonly ?SiteEntitlement $siteEntitlement = null,
    ) {}

    /**
     * What the framework page needs: the selection and the plan. `max` is
     * always 0: no plan counts frameworks.
     *
     * @return array{selected: list<string>, held: list<string>, paid: bool, free: list<string>, max: int}
     */
    public function forSite(int $siteId, int $ownerUserId): array
    {
        $held = array_values($this->frameworks->getFrameworksForSite($siteId));
        $paid = $this->paid($siteId, $ownerUserId);

        return [
            'selected' => $held,
            'held' => $held,
            'paid' => $paid,
            'free' => FreePlanRules::FREE_FRAMEWORKS,
            'max' => 0,
        ];
    }

    /**
     * The refusal for a selection, or null when the plan allows it.
     *
     * @param list<string> $ids the selection to save
     */
    public function refusal(int $siteId, int $ownerUserId, array $ids): ?string
    {
        // A paid plan may hold any number of frameworks.
        if ($this->paid($siteId, $ownerUserId)) {
            return null;
        }

        $held = $this->frameworks->getFrameworksForSite($siteId);
        foreach ($ids as $id) {
            if (!FreePlanRules::frameworkAllowed($id, false, $held)) {
                return self::PAID_MESSAGE;
            }
        }

        return null;
    }

    /**
     * The refusal for the frameworks a new site is created with, or null when
     * the owner's plan allows them. A new site holds nothing yet, and until it
     * exists it is billed by its owner (a Shopify row is written only after
     * creation), so the owner's plan decides.
     *
     * @param list<string> $ids
     */
    public function refusalForNewSite(int $ownerUserId, array $ids): ?string
    {
        if ($this->paidForNewSite($ownerUserId)) {
            return null;
        }

        foreach ($ids as $id) {
            if (!FreePlanRules::frameworkAllowed($id, false)) {
                return self::PAID_MESSAGE;
            }
        }

        return null;
    }

    /** May a new site of this owner be created with any framework? */
    public function paidForNewSite(int $ownerUserId): bool
    {
        // Site id 0: no Shopify row, so the owner's plan answers.
        return $this->paid(0, $ownerUserId);
    }

    /** May this site add any framework? */
    public function paid(int $siteId, int $ownerUserId): bool
    {
        if (!$this->edition->arePlanLimitsEnforced() || $this->siteEntitlement === null) {
            return true;
        }

        return $this->siteEntitlement->allowsFeatureForSite($siteId, FreePlanRules::GLOBAL_FRAMEWORKS, $ownerUserId);
    }
}
