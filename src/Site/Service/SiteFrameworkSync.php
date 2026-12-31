<?php

declare(strict_types=1);

namespace OCI\Site\Service;

use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Banner\Service\TemplateApplyService;
use OCI\Compliance\Repository\PrivacyFrameworkRepositoryInterface;
use OCI\Site\Repository\SiteRepositoryInterface;

/**
 * Store a site's privacy frameworks and bring its banners in line with them.
 *
 * The frameworks decide the banner display: GDPR (gdpr or eprivacy_directive),
 * CCPA (ccpa_cpra) or both. Used by the dashboard's framework page
 * ({@see \OCI\Site\Controller\SiteFrameworksHandler}) and the Shopify setup
 * wizard's frameworks step, so both change a site the same way. The edit window
 * of the site list uses {@see addMissingBanner()}. The caller rebuilds the
 * script.
 */
final class SiteFrameworkSync
{
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly PrivacyFrameworkRepositoryInterface $frameworkRepo,
        private readonly BannerRepositoryInterface $bannerRepo,
    ) {}

    /**
     * The banner display a set of frameworks gives: gdpr, ccpa or gdpr_ccpa.
     *
     * @param list<string> $frameworkIds
     */
    public static function displayFor(array $frameworkIds): string
    {
        $hasGdpr = \in_array('gdpr', $frameworkIds, true)
            || \in_array('eprivacy_directive', $frameworkIds, true);
        $hasCcpa = \in_array('ccpa_cpra', $frameworkIds, true);

        return match (true) {
            $hasGdpr && $hasCcpa => 'gdpr_ccpa',
            $hasCcpa && !$hasGdpr => 'ccpa',
            default => 'gdpr',
        };
    }

    /**
     * Save the frameworks, then sync the banners. Returns the new display.
     *
     * @param list<string> $frameworkIds
     */
    public function setFrameworks(int $siteId, array $frameworkIds): string
    {
        $this->frameworkRepo->setFrameworksForSite($siteId, $frameworkIds);

        return $this->syncBanners($siteId, $frameworkIds);
    }

    /**
     * Ensure banner template and settings are compatible with the frameworks.
     *
     * - For gdpr_ccpa: ensures two site_banner records exist (one per consent model)
     * - Switches banner template when current one doesn't match the new display type
     * - Disables IAB support when GDPR is removed
     *
     * @param list<string> $frameworkIds
     */
    public function syncBanners(int $siteId, array $frameworkIds): string
    {
        $hasGdpr = \in_array('gdpr', $frameworkIds, true)
            || \in_array('eprivacy_directive', $frameworkIds, true);
        $newDisplay = self::displayFor($frameworkIds);

        // Keep oci_sites in sync — reset template since it may not match new frameworks
        $this->siteRepo->updateSiteSettings($siteId, [
            'display_banner_type' => $newDisplay,
            'template_applied' => null,
        ]);

        $banners = $this->bannerRepo->getSiteBannerSettings($siteId);
        if (empty($banners)) {
            return $newDisplay;
        }

        // For gdpr_ccpa: ensure both GDPR and CCPA banner records exist
        if ($newDisplay === 'gdpr_ccpa') {
            $this->ensureBothBannersExist($siteId, $banners);
            // Re-fetch after potential creation
            $banners = $this->bannerRepo->getSiteBannerSettings($siteId);
        }

        // When moving away from gdpr_ccpa, remove banners that no longer match
        // the active display type instead of switching their template (which leaves
        // them with stripped-down content settings).
        if ($newDisplay !== 'gdpr_ccpa' && \count($banners) > 1) {
            $kept = false;
            foreach ($banners as $banner) {
                $bannerId = (int) $banner['id'];
                $templateId = (int) ($banner['banner_template_id'] ?? 0);
                $templateLaw = $this->getTemplateLaw($this->getTemplate($templateId));

                // Keep the first banner that matches the target display type,
                // or the first banner if none match (it will be template-switched below).
                if (!$kept && ($templateLaw === $newDisplay || $templateLaw === 'gdpr')) {
                    $kept = true;
                    continue;
                }

                // Delete orphaned banners from the other consent type
                if ($templateLaw !== $newDisplay) {
                    $this->bannerRepo->deleteSiteBanner($bannerId);
                    continue;
                }

                // Duplicate of the target type — keep only the first
                if ($kept) {
                    $this->bannerRepo->deleteSiteBanner($bannerId);
                }
            }

            // Re-fetch after cleanup
            $banners = $this->bannerRepo->getSiteBannerSettings($siteId);
        }

        foreach ($banners as $banner) {
            $bannerId = (int) $banner['id'];
            $templateId = (int) ($banner['banner_template_id'] ?? 0);
            $generalSetting = json_decode((string) ($banner['general_setting'] ?? '{}'), true) ?: [];
            $updates = [];

            // Switch template if the current one doesn't support the new display type
            $needsTemplateSwitch = false;
            if ($newDisplay === 'ccpa' || $newDisplay === 'gdpr') {
                $templateLaw = $this->getTemplateLaw($this->getTemplate($templateId));
                $needsTemplateSwitch = $templateLaw !== $newDisplay;
            }

            if ($needsTemplateSwitch) {
                $newTemplate = $this->bannerRepo->findTemplateForLaw($newDisplay);
                if ($newTemplate !== null) {
                    $updates['banner_template_id'] = (int) $newTemplate['id'];
                }
            }

            // Disable IAB support when GDPR is removed
            if (!$hasGdpr && !empty($generalSetting['iab_support'])) {
                $generalSetting['iab_support'] = 0;
                $updates['general_setting'] = json_encode($generalSetting, JSON_THROW_ON_ERROR);
            }

            if (!empty($updates)) {
                $this->bannerRepo->updateBannerSetting($bannerId, $updates);
            }
        }

        return $newDisplay;
    }

    /**
     * Give a site that chose a US opt-out law its US banner when it has none.
     * Without one the script says "US banner" and holds no text for it.
     *
     * Unlike {@see syncBanners()} this never deletes a banner, and it leaves
     * the applied template alone when the site keeps its GDPR banner. The site
     * list's edit window sends the frameworks along with every save, a new
     * name too, so a site that lacks nothing must come out unchanged.
     *
     * @param array<string> $frameworkIds
     */
    public function addMissingBanner(int $siteId, array $frameworkIds): void
    {
        $frameworkIds = array_values($frameworkIds);
        $display = self::displayFor($frameworkIds);
        if ($display === 'gdpr') {
            return;
        }

        $banners = $this->bannerRepo->getSiteBannerSettings($siteId);
        if ($banners === []) {
            return;
        }

        if ($display === 'gdpr_ccpa') {
            $this->ensureBothBannersExist($siteId, $banners);

            return;
        }

        foreach ($banners as $banner) {
            if ($this->getTemplateLaw($this->getTemplate((int) ($banner['banner_template_id'] ?? 0))) === 'ccpa') {
                return;
            }
        }

        // US law only: the site's one banner becomes the US banner
        $this->syncBanners($siteId, $frameworkIds);
    }

    /**
     * For gdpr_ccpa display mode, ensure the site has both a GDPR and a CCPA
     * banner record. Creates the missing one by cloning settings from the existing banner.
     *
     * @param array<int, array<string, mixed>> $banners Existing site banners
     */
    private function ensureBothBannersExist(int $siteId, array $banners): void
    {
        $hasGdprBanner = false;
        $hasCcpaBanner = false;

        foreach ($banners as $banner) {
            $law = $this->getTemplateLaw($this->getTemplate((int) ($banner['banner_template_id'] ?? 0)));

            if ($law === 'gdpr') {
                $hasGdprBanner = true;
            } elseif ($law === 'ccpa') {
                $hasCcpaBanner = true;
            }
        }

        if (!$hasGdprBanner) {
            $this->createBannerForLaw($siteId, 'gdpr');
        }
        if (!$hasCcpaBanner) {
            $this->createBannerForLaw($siteId, 'ccpa');
        }
    }

    /**
     * Create a new site banner record for a given law type with default settings.
     */
    private function createBannerForLaw(int $siteId, string $law): void
    {
        $template = $this->bannerRepo->findTemplateForLaw($law);
        if ($template === null) {
            return;
        }

        $templateId = (int) $template['id'];

        $generalSetting = [
            'geo_target' => 'all',
            'google_additional_consent' => 1,
        ];

        // GDPR: the free Basic template's buttons, as a new site gets them
        // (SiteCreationService). CCPA keeps its opt-out default.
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

        $siteBannerId = $this->bannerRepo->createSiteBanner([
            'site_id' => $siteId,
            'banner_template_id' => $templateId,
            'layout_key' => $law === 'ccpa' ? 'ccpa/classic' : null,
            'general_setting' => json_encode($generalSetting, JSON_THROW_ON_ERROR),
            'layout_setting' => null,
            'content_setting' => json_encode($contentSetting, JSON_THROW_ON_ERROR),
            'color_setting' => json_encode(['light' => []], JSON_THROW_ON_ERROR),
        ]);

        // Site languages are not accessible here — use English (1) as the
        // base language for default translations. Users can customize via the UI.
        $this->bannerRepo->copyDefaultBannerTranslations($siteBannerId, $templateId, 1);
    }

    /**
     * Resolve the cookie_laws of a template to a simple string ('gdpr' or 'ccpa').
     *
     * @param array<string, mixed>|null $templateRow
     */
    private function getTemplateLaw(?array $templateRow): string
    {
        if ($templateRow === null) {
            return 'gdpr';
        }

        $raw = (string) ($templateRow['cookie_laws'] ?? '');

        // Plain string: 'gdpr' or 'ccpa'
        if (\in_array($raw, ['gdpr', 'ccpa'], true)) {
            return $raw;
        }

        // JSON format: {"gdpr":1,"ccpa":0}
        $decoded = json_decode($raw, true);
        if (\is_array($decoded)) {
            if (!empty($decoded['ccpa'])) {
                return 'ccpa';
            }
            if (!empty($decoded['gdpr'])) {
                return 'gdpr';
            }
        }

        return 'gdpr';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getTemplate(int $templateId): ?array
    {
        if ($templateId <= 0) {
            return null;
        }

        foreach ($this->bannerRepo->getAllBannerTemplates() as $t) {
            if ((int) $t['id'] === $templateId) {
                return $t;
            }
        }

        return null;
    }
}
