<?php

declare(strict_types=1);

namespace OCI\Site\Service;

use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Banner\Service\ScriptGenerationService;
use OCI\Banner\Service\TemplateApplyService;
use OCI\Compliance\Repository\PrivacyFrameworkRepositoryInterface;
use OCI\Cookie\Repository\CookieCategoryRepositoryInterface;
use OCI\Shared\Repository\PlanRepositoryInterface;
use OCI\Shared\Service\EditionService;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Scanning\Repository\ScanRepositoryInterface;
use OCI\Scanning\Service\ScanService;
use OCI\Site\DTO\CreateSiteInput;
use OCI\Site\DTO\CreateSiteResult;
use OCI\Site\Repository\LanguageRepositoryInterface;
use OCI\Site\Repository\SiteRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Orchestrates the full site creation flow.
 *
 * Ports legacy add_site (action.php lines 37-220):
 * validate → check uniqueness → check plan limits → insert site →
 * copy language → copy categories → copy banner defaults → initiate scan.
 */
final class SiteCreationService
{
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly LanguageRepositoryInterface $languageRepo,
        private readonly CookieCategoryRepositoryInterface $categoryRepo,
        private readonly BannerRepositoryInterface $bannerRepo,
        private readonly PlanRepositoryInterface $planRepo,
        private readonly ScanRepositoryInterface $scanRepo,
        private readonly EditionService $edition,
        private readonly PrivacyFrameworkRepositoryInterface $frameworkRepo,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?ScriptGenerationService $scriptService = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ScanService $scanService = null,
        private readonly ?SiteFrameworkPlan $frameworkPlan = null,
    ) {}

    /**
     * What the create form needs to draw the framework choice: whether the
     * owner's plan allows every framework, and the free set otherwise.
     *
     * @return array{paid: bool, free: list<string>}
     */
    public function frameworkChoice(int $userId): array
    {
        return [
            'paid' => $this->frameworkPlan === null || $this->frameworkPlan->paidForNewSite($userId),
            'free' => FreePlanRules::FREE_FRAMEWORKS,
        ];
    }

    /**
     * Create a new site with all defaults initialised.
     *
     * @param array<string, mixed> $user The authenticated user (from session middleware)
     *
     * @throws \InvalidArgumentException On validation failure
     * @throws \RuntimeException On domain conflict or plan limit exceeded
     */
    public function createSite(array $user, CreateSiteInput $input): CreateSiteResult
    {
        $userId = (int) $user['id'];

        // ── Step 1: Validate domain ──────────────────────
        $domain = $this->normaliseDomain($input->domain);

        if (!$this->isValidDomain($domain)) {
            throw new \InvalidArgumentException('Invalid domain name');
        }

        // ── Step 2: Check uniqueness ─────────────────────
        if ($this->siteRepo->domainExists($domain)) {
            throw new \RuntimeException('Domain already exists in system');
        }

        // ── Step 2b: The frameworks the plan allows ──
        // Refused before anything is written: a free site cannot start out
        // holding a paid framework.
        $frameworks = $this->frameworksFor($input->bannerType, $input->frameworkIds);
        $refusal = $this->frameworkPlan?->refusalForNewSite($userId, $frameworks);
        if ($refusal !== null) {
            throw new \RuntimeException($refusal);
        }

        // ── Step 3: Determine initial status (suspend beyond the plan's domain allowance) ──
        $suspendReason = $this->getSuspendReason($userId);

        // Advanced Consent Mode is the default where the plan carries it;
        // the free plan starts in basic mode, so what the settings page shows
        // is what the banner does.
        $onFreePlan = $this->subscriptionService !== null
            && $this->edition->arePlanLimitsEnforced()
            && !$this->planRepo->isEnterprise($userId)
            && $this->subscriptionService->isOnFreePlan($userId);

        // ── Step 4: Resolve defaults ─────────────────────
        $defaultLang = $this->resolveDefaultLanguage();
        $languageId = (int) $defaultLang['id'];
        $websiteKey = $this->siteRepo->generateWebsiteKey();
        $siteName = $input->siteName !== '' ? $input->siteName : $domain;
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        // ── Step 5: Insert site ──────────────────────────
        $siteId = $this->siteRepo->create([
            'user_id' => $userId,
            'site_name' => $siteName,
            'domain' => $domain,
            'website_key' => $websiteKey,
            'status' => $suspendReason !== null ? 'suspended' : 'active',
            'suspended_reason' => $suspendReason,
            'setup_status' => 0,
            'consent_log_enabled' => 1,
            'consent_sharing_enabled' => 1,
            'gcm_enabled' => 1,
            'tag_fire_enabled' => $onFreePlan ? 0 : 1,
            'display_banner_type' => $input->bannerType,
            'banner_delay_ms' => 100,
            'include_all_languages' => 1,
            'privacy_policy_url' => $input->privacyPolicyUrl,
            'created_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // ── Step 6: Copy default language ────────────────
        $this->languageRepo->addSiteLanguage($siteId, $languageId, true);

        // ── Step 7: Copy default cookie categories ───────
        $this->copyDefaultCategories($siteId, $languageId);

        // ── Step 8: Create default banner settings ───────
        $this->createDefaultBannerSettings($siteId, $languageId, $input->privacyPolicyUrl, $input->bannerType);

        // ── Step 8b: Assign default privacy frameworks ──
        $this->assignDefaultFrameworks($siteId, $frameworks);

        // ── Step 8c: Generate initial consent script ────
        if ($this->scriptService !== null) {
            try {
                $this->scriptService->generate($siteId);
            } catch (\Throwable $e) {
                $this->logger?->warning('Initial script generation failed', [
                    'site_id' => $siteId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // ── Step 9: Initiate first scan (skip for suspended sites) ──
        if ($suspendReason === null) {
            $this->initiateFirstScan($siteId, $domain, $userId);
        }

        // ── Step 10: Fetch and return the created site ───
        $site = $this->siteRepo->findById($siteId);
        if ($site === null) {
            throw new \RuntimeException('Sorry unable to create website');
        }

        return new CreateSiteResult(
            siteId: $siteId,
            domain: $domain,
            websiteKey: $websiteKey,
            site: $site,
        );
    }

    /**
     * Validate input before creation (returns error messages or empty array).
     *
     * @param array<string, mixed> $user
     *
     * @return array<string, string> Keyed by field name → error message
     */
    public function validateInput(array $user, CreateSiteInput $input): array
    {
        $errors = [];

        $domain = $this->normaliseDomain($input->domain);

        if ($domain === '') {
            $errors['domain'] = 'Domain is required';
        } elseif (!$this->isValidDomain($domain)) {
            $errors['domain'] = 'Invalid domain name';
        } elseif ($this->siteRepo->domainExists($domain)) {
            $errors['domain'] = 'Domain already exists in system';
        }

        return $errors;
    }

    /**
     * Get the count of sites for a user (used to determine first-time vs returning).
     */
    public function getSiteCount(int $userId): int
    {
        return $this->siteRepo->countByUser($userId);
    }

    /**
     * Get all available languages for language selection.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAvailableLanguages(): array
    {
        return $this->languageRepo->getAllLanguages();
    }

    // ── Domain normalisation (ports legacy getDomainOnly + normalize_domain) ──

    /**
     * Normalise a domain string: strip protocol, path and trailing dots, and
     * handle punycode/IDN conversion. The rules live in DomainNormaliser so the
     * plugin claim applies exactly the same ones.
     */
    public function normaliseDomain(string $domain): string
    {
        return (new DomainNormaliser())->normalise($domain);
    }

    /**
     * Validate a domain name (ports legacy is_valid_domain).
     */
    public function isValidDomain(string $domain): bool
    {
        $domainName = $this->normaliseDomain($domain);
        $length = strlen($domainName);

        if ($length < 3 || $length > 253) {
            return false;
        }

        // Strip www. prefix for validation
        if (str_starts_with(strtolower($domainName), 'www.')) {
            $domainName = substr($domainName, 4);
        }

        // Must contain at least one dot, not at start or end
        if (!str_contains($domainName, '.') || $domainName[0] === '.' || $domainName[strlen($domainName) - 1] === '.') {
            return false;
        }

        return filter_var('http://' . $domainName, \FILTER_VALIDATE_URL) !== false;
    }

    // ── Private helpers ──────────────────────────────────

    /**
     * Determine if a newly created site should start as suspended, and why.
     * Returns null if the site should be active, or a suspended_reason string.
     */
    private function getSuspendReason(int $userId): ?string
    {
        if (!$this->edition->arePlanLimitsEnforced()) {
            return null;
        }

        if ($this->planRepo->isEnterprise($userId)) {
            return null;
        }

        if ($this->subscriptionService !== null) {
            // No subscription is the free plan: one active domain per account.
            // A domain can only exist once in the whole system (step 2), so
            // the same domain cannot be held free by a second account either.
            $maxDomains = $this->subscriptionService->getEffectiveDomainAllowance($userId);
            if ($maxDomains > 0) {
                // The allowance is the Stripe one: Shopify-billed sites are
                // paid in Shopify and do not use it up.
                $activeCount = $this->siteRepo->countActiveByUser($userId)
                    - \count($this->subscriptionService->shopifySiteIds($userId, true));
                if ($activeCount >= $maxDomains) {
                    return 'plan_limit';
                }
            }

            return null;
        }

        // Legacy: no plan = suspend
        if ($this->planRepo->getUserPlan($userId) === null) {
            return 'no_subscription';
        }

        return null;
    }

    /**
     * Resolve the default language, falling back to English if none is set.
     *
     * @return array<string, mixed>
     */
    private function resolveDefaultLanguage(): array
    {
        $defaultLang = $this->languageRepo->getSystemDefaultLanguage();

        if ($defaultLang !== null) {
            return $defaultLang;
        }

        // Fallback: English defaults (mirrors legacy)
        return [
            'id' => 1,
            'lang_code' => 'en',
            'lang_name' => 'English',
            'is_default' => 1,
        ];
    }

    private function copyDefaultCategories(int $siteId, int $languageId): void
    {
        $categories = $this->categoryRepo->getDefaultCategories($languageId);

        foreach ($categories as $category) {
            $this->categoryRepo->copyCategoryToSite(
                siteId: $siteId,
                categoryId: (int) $category['id'],
                languageId: $languageId,
                name: (string) ($category['name'] ?? ''),
                description: (string) ($category['description'] ?? ''),
            );
        }
    }

    private function createDefaultBannerSettings(int $siteId, int $languageId, string $privacyPolicyUrl = '', string $bannerType = 'gdpr'): void
    {
        // Determine which banner templates are needed based on consent model:
        // - gdpr/default: one GDPR banner (opt-in)
        // - ccpa: one CCPA banner (opt-out)
        // - gdpr_ccpa: both GDPR and CCPA banners
        $lawsNeeded = match ($bannerType) {
            'ccpa' => ['ccpa'],
            'gdpr_ccpa' => ['gdpr', 'ccpa'],
            default => ['gdpr'],
        };

        foreach ($lawsNeeded as $law) {
            $template = $law === 'gdpr'
                ? $this->bannerRepo->getDefaultBannerTemplate()
                : $this->bannerRepo->findTemplateForLaw($law);

            if ($template === null) {
                continue;
            }

            $this->createBannerForTemplate($siteId, $languageId, (int) $template['id'], $privacyPolicyUrl, $law);
        }
    }

    private function createBannerForTemplate(int $siteId, int $languageId, int $templateId, string $privacyPolicyUrl = '', string $law = 'gdpr'): void
    {
        $generalSetting = [
            'geo_target' => 'all',
            'google_additional_consent' => 1,
        ];

        // A GDPR banner starts with the free Basic template's buttons (Accept
        // All, Reject All, Customize), so a site that never picks a template
        // still offers a reject choice. The CCPA banner is an opt-out notice
        // and keeps its own default.
        $contentSetting = $law === 'ccpa'
            ? [
                'cookie_notice' => [
                    'accept_all_button' => 1,
                ],
                'revisit_consent_button' => [
                    'floating_button' => 1,
                ],
            ]
            : TemplateApplyService::newGdprBannerContent();

        $colorSetting = [
            'light' => [],
        ];

        $siteBannerId = $this->bannerRepo->createSiteBanner([
            'site_id' => $siteId,
            'banner_template_id' => $templateId,
            'layout_key' => $law === 'ccpa' ? 'ccpa/classic' : null,
            'general_setting' => json_encode($generalSetting, \JSON_THROW_ON_ERROR),
            'layout_setting' => null,
            'content_setting' => json_encode($contentSetting, \JSON_THROW_ON_ERROR),
            'color_setting' => json_encode($colorSetting, \JSON_THROW_ON_ERROR),
        ]);

        // Copy default banner field translations
        $this->bannerRepo->copyDefaultBannerTranslations($siteBannerId, $templateId, $languageId);

        // Set cookie_policy_url if site has a privacy policy URL
        if ($privacyPolicyUrl !== '') {
            $this->bannerRepo->setCookiePolicyUrl($siteBannerId, $siteId, $privacyPolicyUrl);
        }
    }

    private function initiateFirstScan(int $siteId, string $domain, int $userId): void
    {
        $scanServer = $this->scanRepo->getActiveScanServer();
        $scanLocation = $scanServer !== null ? (int) $scanServer['id'] : 1;

        // Queue the first scan for real. The old behavior wrote a scan row
        // with status 'initiated' that no worker ever picked up, so new sites
        // silently never got their promised automatic scan. queueFirstScan
        // never throws; on failure the dashboard scan step offers a manual
        // start.
        if ($this->scanService !== null) {
            $this->scanService->queueFirstScan($siteId);
        }

        // Check if monthly scheduled scan feature is available
        $planFeatures = $this->resolvePlanFeatures($userId);
        if ($this->hasFeature('monthly_scheduled_scan', $planFeatures)) {
            $nextMonth = (new \DateTimeImmutable())->modify('+1 month');

            $this->scanRepo->createScan([
                'site_id' => $siteId,
                'scan_type' => 'full',
                'scan_status' => 'scheduled',
                'is_first_scan' => 0,
                'is_monthly_scan' => 1,
                'is_scheduled' => 1,
                'frequency' => 'monthly',
                'schedule_date' => $nextMonth->format('Y-m-d'),
                'schedule_time' => $nextMonth->format('H:i:s'),
                'scan_location' => $scanLocation,
                'total_pages' => $this->resolveScanLimit($userId),
            ]);
        }
    }

    private function resolveScanLimit(int $userId): int
    {
        $isEnterprise = $this->planRepo->isEnterprise($userId);
        if ($isEnterprise) {
            // Enterprise = unlimited (0 means no limit)
            return 0;
        }

        $userPlan = $this->planRepo->getUserPlan($userId);
        if ($userPlan === null) {
            return 100; // Default scan limit
        }

        $plan = $this->planRepo->findPlanById((int) $userPlan['plan_id']);
        if ($plan === null) {
            return 100;
        }

        return (int) ($plan['pages_per_scan'] ?? 100);
    }

    /**
     * @return array<string, int|string>
     */
    private function resolvePlanFeatures(int $userId): array
    {
        $isEnterprise = $this->planRepo->isEnterprise($userId);
        if ($isEnterprise) {
            return $this->planRepo->getAllFeatures();
        }

        $userPlan = $this->planRepo->getUserPlan($userId);
        if ($userPlan === null) {
            return [];
        }

        return $this->planRepo->getPlanFeatures((int) $userPlan['plan_id']);
    }

    /**
     * @param array<string, int|string> $features
     */
    private function hasFeature(string $featureKey, array $features): bool
    {
        if (!isset($features[$featureKey])) {
            return false;
        }

        return (int) $features[$featureKey] === 1 || $features[$featureKey] === '1';
    }

    /**
     * The privacy frameworks a new site starts with: the user's selection if
     * given, otherwise the defaults of the banner type.
     *
     * @param list<string> $selectedFrameworks
     *
     * @return list<string>
     */
    private function frameworksFor(string $bannerType, array $selectedFrameworks): array
    {
        return array_values($selectedFrameworks !== [] ? $selectedFrameworks : match ($bannerType) {
            'gdpr' => ['gdpr', 'eprivacy_directive'],
            'ccpa' => ['ccpa_cpra'],
            'gdpr_ccpa' => ['gdpr', 'eprivacy_directive', 'ccpa_cpra'],
            default => ['gdpr', 'eprivacy_directive'],
        });
    }

    /**
     * @param list<string> $frameworks
     */
    private function assignDefaultFrameworks(int $siteId, array $frameworks): void
    {
        try {
            $this->frameworkRepo->setFrameworksForSite($siteId, $frameworks);
        } catch (\Throwable $e) {
            $this->logger?->warning('Failed to assign default privacy frameworks', [
                'site_id' => $siteId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
