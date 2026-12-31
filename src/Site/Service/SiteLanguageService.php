<?php

declare(strict_types=1);

namespace OCI\Site\Service;

use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\PricingService;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Shared\Repository\PlanRepositoryInterface;
use OCI\Site\Exception\SiteRuleException;
use OCI\Site\Repository\LanguageRepositoryInterface;

/**
 * A site's banner languages: which it has, the plan's limit, adding,
 * removing and choosing the default.
 *
 * Shared by the dashboard (the Language* handlers) and the Shopify admin's
 * API. The caller has proven the site is the actor's.
 *
 * The limit: a Shopify site and a free site read the site's own plan
 * ({@see SiteEntitlement}), so a free site stops at the free allowance; a
 * paid Stripe site keeps the rule the dashboard has always applied (the
 * owner's plan row, 0 = unlimited).
 */
final class SiteLanguageService
{
    public function __construct(
        private readonly LanguageRepositoryInterface $languageRepo,
        private readonly BannerRepositoryInterface $bannerRepo,
        private readonly PlanRepositoryInterface $planRepo,
        private readonly ?PricingService $pricingService = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
    ) {}

    /**
     * The site's languages, the ones it could add, and whether it may add one.
     *
     * @return array{
     *     siteLanguages: list<array<string, mixed>>,
     *     availableLanguages: list<array<string, mixed>>,
     *     defaultLanguageId: int,
     *     maxLangs: int,
     *     isEnterprise: bool,
     *     canAddLang: bool
     * }
     */
    public function overview(int $siteId, SiteActor $actor): array
    {
        $siteLanguages = $this->languageRepo->getSiteLanguages($siteId);
        $allLanguages = $this->languageRepo->getAllLanguages();

        $maxLangs = $this->limit($siteId, $actor);
        $isEnterprise = !$this->isShopifySite($siteId) && $this->planRepo->isEnterprise($actor->userId);
        $canAddLang = $maxLangs === 0 || $isEnterprise || \count($siteLanguages) < $maxLangs;

        // Filter out languages already added
        $siteLanguageIds = array_map(static fn (array $l): int => (int) $l['id'], $siteLanguages);
        $availableLanguages = array_filter(
            $allLanguages,
            static fn (array $l): bool => !\in_array((int) $l['id'], $siteLanguageIds, true),
        );

        $default = $this->languageRepo->getDefaultLanguage($siteId);

        return [
            'siteLanguages' => $siteLanguages,
            'availableLanguages' => array_values($availableLanguages),
            'defaultLanguageId' => $default !== null ? (int) $default['lang_id'] : 0,
            'maxLangs' => $maxLangs,
            'isEnterprise' => $isEnterprise,
            'canAddLang' => $canAddLang,
        ];
    }

    /**
     * Add a language, within the plan's limit, with the banner templates'
     * default texts copied in. The first language becomes the default.
     *
     * @throws SiteRuleException
     */
    public function add(int $siteId, int $languageId, SiteActor $actor): void
    {
        $language = $this->languageRepo->findLanguageById($languageId);
        if ($language === null) {
            throw new SiteRuleException('Language not found', 404);
        }

        if ($this->hasLanguage($siteId, $languageId)) {
            throw new SiteRuleException('The site already has this language', 422);
        }

        // Enforce plan language limit
        $currentCount = $this->languageRepo->countSiteLanguages($siteId);
        $maxLangs = $this->limit($siteId, $actor);

        if ($maxLangs > 0 && $currentCount >= $maxLangs) {
            throw new SiteRuleException("Maximum {$maxLangs} languages allowed in your current plan. Please upgrade to add more.", 422);
        }

        $isDefault = $currentCount === 0;
        $this->languageRepo->addSiteLanguage($siteId, $languageId, $isDefault);

        // Copy default banner translations for the new language
        foreach ($this->bannerRepo->getSiteBannerSettings($siteId) as $banner) {
            $templateId = (int) ($banner['banner_template_id'] ?? 0);
            if ($templateId > 0) {
                $this->bannerRepo->copyDefaultBannerTranslations((int) $banner['id'], $templateId, $languageId);
            }
        }
    }

    /**
     * Remove a language. The last one stays; removing the default makes the
     * first remaining language the default.
     *
     * @throws SiteRuleException
     */
    public function remove(int $siteId, int $languageId, SiteActor $actor): void
    {
        // Cannot remove the only language
        if ($this->languageRepo->countSiteLanguages($siteId) <= 1) {
            throw new SiteRuleException('Cannot remove the last language', 422);
        }

        // Check if removing the default — if so, reassign
        $defaultLang = $this->languageRepo->getDefaultLanguage($siteId);
        $wasDefault = $defaultLang !== null && (int) $defaultLang['lang_id'] === $languageId;

        $this->languageRepo->removeSiteLanguage($siteId, $languageId);

        if ($wasDefault) {
            // Set the first remaining language as default
            $remaining = $this->languageRepo->getSiteLanguages($siteId);
            if ($remaining !== []) {
                $this->languageRepo->setDefaultLanguage($siteId, (int) $remaining[0]['id']);
            }
        }
    }

    /**
     * Make one of the site's languages the default.
     *
     * A language the site does not have is refused: the repository first
     * clears every default, so it used to leave the site with none.
     *
     * @throws SiteRuleException
     */
    public function setDefault(int $siteId, int $languageId, SiteActor $actor): void
    {
        if (!$this->hasLanguage($siteId, $languageId)) {
            throw new SiteRuleException('Language not found', 404);
        }

        $this->languageRepo->setDefaultLanguage($siteId, $languageId);
    }

    public function hasLanguage(int $siteId, int $languageId): bool
    {
        foreach ($this->languageRepo->getSiteLanguages($siteId) as $lang) {
            if ((int) $lang['id'] === $languageId) {
                return true;
            }
        }

        return false;
    }

    /**
     * The site's language limit on the language page and the API; 0 = unlimited.
     *
     * A Shopify site and a free site read the site's own plan: a free site
     * stops at the free plan's allowance, whoever owns it. A paid Stripe site
     * keeps the rule the dashboard has always applied: no paying
     * customer's limit goes down.
     */
    public function limit(int $siteId, SiteActor $actor): int
    {
        if ($this->isShopifySite($siteId) || $this->isFreeSite($siteId, $actor)) {
            return $this->siteEntitlement->effectiveLimitForSite($siteId, FreePlanRules::LIMIT_LANGUAGES, $actor->userId);
        }

        return $this->paidStripeLimit($actor);
    }

    /**
     * The limit the Sites edit modal (PUT /app/sites/{id}) applies; 0 = unlimited.
     *
     * The site's own plan through {@see SiteEntitlement}: a free site gets the
     * free allowance, a Shopify site its own plan, and a Stripe site its
     * account's plan, which is the rule this form has always applied to a
     * paid site. Without the entitlement (self-hosted) there is no limit.
     */
    public function sitesFormLimit(int $siteId, SiteActor $actor): int
    {
        if ($this->siteEntitlement === null) {
            return 0;
        }

        return $this->siteEntitlement->effectiveLimitForSite($siteId, FreePlanRules::LIMIT_LANGUAGES, $actor->userId);
    }

    /** The dashboard's long-standing rule for a paid Stripe site. */
    private function paidStripeLimit(SiteActor $actor): int
    {
        if ($this->planRepo->isEnterprise($actor->userId)) {
            return 0;
        }

        $userPlan = $this->planRepo->getUserPlan($actor->userId);
        $planKey = $userPlan['plan_key'] ?? null;
        if ($planKey === null) {
            return 0;
        }

        return $this->pricingService !== null ? $this->pricingService->getLimit((string) $planKey, FreePlanRules::LIMIT_LANGUAGES) : 0;
    }

    /**
     * A site with no paid plan of its own (Stripe: the account has no live
     * subscription). Enterprise owners count as free here; the entitlement
     * then answers unlimited for them.
     *
     * @phpstan-assert-if-true !null $this->siteEntitlement
     */
    private function isFreeSite(int $siteId, SiteActor $actor): bool
    {
        return $this->siteEntitlement !== null
            && $this->siteEntitlement->planKeyForSite($siteId, $actor->userId) === null;
    }

    /** @phpstan-assert-if-true !null $this->siteEntitlement */
    private function isShopifySite(int $siteId): bool
    {
        return $this->siteEntitlement !== null && $this->siteEntitlement->isShopifySite($siteId);
    }
}
