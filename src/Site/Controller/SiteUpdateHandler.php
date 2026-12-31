<?php

declare(strict_types=1);

namespace OCI\Site\Controller;

use OCI\Banner\Exception\BannerRuleException;
use OCI\Banner\Service\GtmSettings;
use OCI\Banner\Service\ScriptGenerationService;
use OCI\Compliance\Repository\PrivacyFrameworkRepositoryInterface;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Shared\Service\EditionService;
use OCI\Site\Repository\LanguageRepositoryInterface;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\ShopifySiteGuard;
use OCI\Site\Service\SiteActor;
use OCI\Site\Service\SiteFrameworkSync;
use OCI\Site\Service\SiteLanguageService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * PUT /app/sites/{id} — Update a site's settings.
 *
 * Accepts JSON body with: site_name, domain, privacy_policy_url, status, language_ids,
 * gtm_container_id, gtm_data_layer.
 * Mirrors legacy: action.php → update_website
 */
final class SiteUpdateHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepository,
        private readonly LanguageRepositoryInterface $languageRepo,
        private readonly ScriptGenerationService $scriptService,
        private readonly PrivacyFrameworkRepositoryInterface $frameworkRepo,
        private readonly EditionService $edition,
        private readonly ShopifySiteGuard $shopifyGuard,
        private readonly SiteFrameworkSync $frameworkSync,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?SiteLanguageService $languages = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::error('Unauthorized', 401);
        }

        $userId = (int) $user['id'];
        $siteId = (int) $request->getAttribute('id');

        if ($siteId <= 0) {
            return ApiResponse::error('Invalid site ID', 400);
        }

        // Ownership check
        if (!$this->siteRepository->belongsToUser($siteId, $userId)) {
            return ApiResponse::error('Site not found', 404);
        }

        $body = (array) $request->getParsedBody();

        // The site's language allowance (2 on the free plan), checked before
        // anything is saved. The site's own plan decides, so a free site on a
        // paying account stops at 2 too. Only adding beyond it is refused: a
        // site that already holds more languages (stored before a downgrade,
        // or imported) keeps them.
        if (isset($body['language_ids']) && \is_array($body['language_ids'])
            && $this->languages !== null && $this->edition->arePlanLimitsEnforced()) {
            $maxLangs = $this->languages->sitesFormLimit($siteId, SiteActor::dashboardUser($userId));
            $requested = \count(array_unique(array_map('intval', $body['language_ids'])));
            $currentCount = \count($this->languageRepo->getSiteLanguages($siteId));
            if ($maxLangs > 0 && $requested > $maxLangs && $requested > $currentCount) {
                return ApiResponse::error(
                    "Your plan includes {$maxLangs} banner languages. Upgrade to add more.",
                    422,
                    ['language_ids' => 'plan'],
                );
            }
        }

        // Validate domain if provided — normalise to bare hostname (no protocol, path, etc.)
        $domain = isset($body['domain']) ? trim((string) $body['domain']) : null;
        if ($domain !== null) {
            // Strip protocol
            $domain = (string) preg_replace('#^https?://#i', '', $domain);
            // Strip path, query, fragment — keep only the host(:port)
            $domain = explode('/', $domain)[0];
            $domain = explode('?', $domain)[0];
            $domain = explode('#', $domain)[0];
            $domain = rtrim($domain, '.');
            $domain = strtolower($domain);
        }
        if ($domain !== null && $domain === '') {
            return ApiResponse::error('Domain cannot be empty', 422);
        }

        // Build update data — only include provided fields
        $data = [];

        if (isset($body['site_name'])) {
            $data['site_name'] = trim((string) $body['site_name']);
        }

        if ($domain !== null) {
            $existingSite = $this->siteRepository->findById($siteId);

            // A Shopify store's domain comes from Shopify. The edit form
            // sends the domain back unchanged, so only a change is refused.
            if ($existingSite !== null && strtolower((string) $existingSite['domain']) !== $domain) {
                $refusal = $this->shopifyGuard->refusal($siteId, ShopifySiteGuard::CHANGE_DOMAIN);
                if ($refusal !== null) {
                    return ApiResponse::error($refusal, 403, ['domain' => 'shopify']);
                }
            }

            // Check domain uniqueness (excluding current site)
            if ($existingSite !== null && $existingSite['domain'] !== $domain && $this->siteRepository->domainExists($domain)) {
                return ApiResponse::error('Domain is already registered', 422);
            }
            $data['domain'] = $domain;
        }

        if (isset($body['privacy_policy_url'])) {
            $data['privacy_policy_url'] = trim((string) $body['privacy_policy_url']);
        }

        if (isset($body['status'])) {
            // A Shopify store's site is turned on and off by installing and
            // uninstalling the app; a store that has it uninstalled comes
            // back by a reinstall, never from here.
            $refusal = $this->shopifyGuard->refusal($siteId, ShopifySiteGuard::CHANGE_STATUS);
            if ($refusal !== null) {
                return ApiResponse::error($refusal, 403, ['status' => 'shopify']);
            }

            // A site disabled because its account never paid
            // (billing:reconcile-stripe) keeps that status: neither the free
            // plan's one domain nor a detour through "disabled" brings its
            // banner back. A real subscription or the command's --undo does.
            $current = $this->siteRepository->findById($siteId);
            if (($current['suspended_reason'] ?? null) === 'never_paid') {
                return ApiResponse::error('This site is disabled because the subscription was never paid. Choose a plan to turn it back on.', 403);
            }

            $allowedStatuses = ['active', 'disabled'];
            $status = (string) $body['status'];
            if (!\in_array($status, $allowedStatuses, true)) {
                return ApiResponse::error('Invalid status. Allowed: ' . implode(', ', $allowedStatuses), 422);
            }

            // Enforce plan limit when activating a site
            if ($status === 'active' && $this->edition->arePlanLimitsEnforced() && $this->subscriptionService !== null) {
                // The free plan's one domain when there is no subscription;
                // the raw subscription count (0 without one) read as unlimited.
                $maxDomains = $this->subscriptionService->getEffectiveDomainAllowance($userId);
                if ($maxDomains > 0) {
                    // Counted as SiteCreationService counts: Shopify-billed
                    // sites are paid in Shopify and do not use the allowance up.
                    $activeCount = $this->siteRepository->countActiveByUser($userId)
                        - \count($this->subscriptionService->shopifySiteIds($userId, true));
                    if ($activeCount >= $maxDomains) {
                        return ApiResponse::error(
                            'You have reached your plan limit of ' . $maxDomains . ' active site' . ($maxDomains !== 1 ? 's' : '') . '. Please upgrade your plan or disable another site first.',
                            422,
                        );
                    }
                }
            }

            $data['status'] = $status;

            // Clear suspended_reason when activating
            if ($status === 'active') {
                $data['suspended_reason'] = null;
            }
        }

        if (isset($body['banner_type'])) {
            $allowedTypes = ['gdpr', 'ccpa', 'both'];
            $bannerType = (string) $body['banner_type'];
            if (!\in_array($bannerType, $allowedTypes, true)) {
                return ApiResponse::error('Invalid banner type. Allowed: ' . implode(', ', $allowedTypes), 422);
            }
            $data['display_banner_type'] = $bannerType;
        }

        // Derive display_banner_type from frameworks if provided
        if (isset($body['frameworks']) && \is_array($body['frameworks'])) {
            $fwIds = array_filter(array_map('trim', $body['frameworks']));
            $hasGdpr = \in_array('gdpr', $fwIds, true) || \in_array('eprivacy_directive', $fwIds, true);
            $hasCcpa = \in_array('ccpa_cpra', $fwIds, true);
            if ($hasGdpr && $hasCcpa) {
                $data['display_banner_type'] = 'gdpr_ccpa';
            } elseif ($hasCcpa) {
                $data['display_banner_type'] = 'ccpa';
            } elseif ($hasGdpr) {
                $data['display_banner_type'] = 'gdpr';
            }
        }

        if (array_key_exists('gcm_config_status', $body)) {
            $data['gcm_config_status'] = $body['gcm_config_status'] !== null
                ? json_encode($body['gcm_config_status'], \JSON_THROW_ON_ERROR)
                : null;
        }

        // GTM auto-inject settings: the rule of the Shopify app's GTM card and
        // of the banner settings (GtmSettings), so a value saved here can be
        // saved back unchanged there. An empty value clears it.
        try {
            if (array_key_exists('gtm_container_id', $body)) {
                $data['gtm_container_id'] = GtmSettings::fromInput($body['gtm_container_id'], null)->containerId;
            }
            if (array_key_exists('gtm_data_layer', $body)) {
                $data['gtm_data_layer'] = GtmSettings::fromInput(null, $body['gtm_data_layer'])->dataLayer;
            }
        } catch (BannerRuleException $e) {
            return ApiResponse::error($e->getMessage(), $e->status, $e->errors);
        }

        if ($data !== []) {
            $this->siteRepository->updateSiteSettings($siteId, $data);
        }

        // Sync languages if provided
        if (isset($body['language_ids']) && \is_array($body['language_ids'])) {
            $this->syncLanguages($siteId, array_values(array_unique(array_map('intval', $body['language_ids']))));
        }

        // Sync frameworks if provided
        $frameworksChanged = false;
        if (isset($body['frameworks']) && \is_array($body['frameworks'])) {
            $fwIds = array_filter(array_map('trim', $body['frameworks']));
            $this->frameworkRepo->setFrameworksForSite($siteId, $fwIds);
            // A US law needs a US banner, or the script has no text for it
            $this->frameworkSync->addMissingBanner($siteId, $fwIds);
            $frameworksChanged = true;
        }

        // Regenerate consent script when GTM settings, banner type, or frameworks change
        // A status change decides whether the bundle is a banner or an empty
        // file, so enabling a suspended domain (for instance the one domain
        // of the free plan) must rebuild it.
        $scriptAffected = array_key_exists('gtm_container_id', $body)
            || array_key_exists('gtm_data_layer', $body)
            || isset($body['banner_type'])
            || isset($data['status'])
            || $frameworksChanged;

        $scriptGenerated = null;
        if ($scriptAffected) {
            try {
                $scriptGenerated = $this->scriptService->generate($siteId);
            } catch (\Throwable) {
                $scriptGenerated = false;
            }
        }

        $response = ['message' => 'Site updated'];
        if ($scriptGenerated === false) {
            $response['warning'] = 'Site saved but script regeneration failed. Try saving banner settings to regenerate.';
        }

        return ApiResponse::success($response);
    }

    /**
     * Sync site languages: add new, remove old, ensure a default exists.
     *
     * @param list<int> $newLangIds
     */
    private function syncLanguages(int $siteId, array $newLangIds): void
    {
        $currentLangs = $this->languageRepo->getSiteLanguages($siteId);
        $currentIds = array_map(static fn(array $l): int => (int) ($l['language_id'] ?? $l['id'] ?? 0), $currentLangs);

        // Determine current default
        $currentDefault = null;
        foreach ($currentLangs as $lang) {
            if (!empty($lang['is_default'])) {
                $currentDefault = (int) ($lang['language_id'] ?? $lang['id'] ?? 0);
                break;
            }
        }

        // Ensure at least one language
        if ($newLangIds === []) {
            $systemDefault = $this->languageRepo->getSystemDefaultLanguage();
            $newLangIds = [$systemDefault !== null ? (int) $systemDefault['id'] : 1];
        }

        // Remove languages no longer selected
        foreach ($currentIds as $existingId) {
            if (!\in_array($existingId, $newLangIds, true)) {
                $this->languageRepo->removeSiteLanguage($siteId, $existingId);
            }
        }

        // Add newly selected languages
        foreach ($newLangIds as $langId) {
            if (!\in_array($langId, $currentIds, true)) {
                $this->languageRepo->addSiteLanguage($siteId, $langId, false);
            }
        }

        // If current default was removed, set first new language as default
        if ($currentDefault !== null && !\in_array($currentDefault, $newLangIds, true)) {
            $this->languageRepo->setDefaultLanguage($siteId, $newLangIds[0]);
        }

        // If there was no default, set first as default
        if ($currentDefault === null && $newLangIds !== []) {
            $this->languageRepo->setDefaultLanguage($siteId, $newLangIds[0]);
        }
    }
}
