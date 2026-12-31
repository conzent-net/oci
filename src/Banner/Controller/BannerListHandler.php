<?php

declare(strict_types=1);

namespace OCI\Banner\Controller;

use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Banner\Service\BannerColors;
use OCI\Banner\Service\BannerContentService;
use OCI\Banner\Service\BannerSettingsService;
use OCI\Banner\Service\LayoutService;
use OCI\Compliance\Repository\PrivacyFrameworkRepositoryInterface;
use OCI\Compliance\Service\PrivacyFrameworkService;
use OCI\Compliance\Service\TcfVendorCatalog;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Monetization\Service\PricingService;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Site\Repository\LanguageRepositoryInterface;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\SiteActor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * GET /banners — Banner configuration for the current site.
 *
 * Mirrors legacy: consent_banner_setting.php
 * - Full settings form with General, Layout, Content, Color sections
 * - Site selector for multi-site users
 * - Banner template info
 * - Site language list for content editing
 *
 * The site is resolved here (query, cookie, first own site); how the banner
 * settings and texts are read is {@see BannerSettingsService} and
 * {@see BannerContentService}, shared with the Shopify admin's API.
 */
final class BannerListHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly BannerRepositoryInterface $bannerRepo,
        private readonly LanguageRepositoryInterface $languageRepo,
        private readonly LayoutService $layoutService,
        private readonly TwigEnvironment $twig,
        private readonly PrivacyFrameworkRepositoryInterface $frameworkRepo,
        private readonly PrivacyFrameworkService $frameworkService,
        private readonly BannerSettingsService $settings,
        private readonly BannerContentService $content,
        private readonly ?PricingService $pricingService = null,
        private readonly ?SubscriptionService $subscriptionService = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var array<string, mixed>|null $user */
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::redirect('/login');
        }

        $userId = (int) $user['id'];
        $queryParams = $request->getQueryParams();
        $cookies = $request->getCookieParams();

        // Resolve site
        $sites = $this->siteRepo->findAllByUser($userId);

        if ($sites === []) {
            return ApiResponse::redirect('/sites');
        }

        $siteIds = array_map(static fn(array $s): int => (int) $s['id'], $sites);
        $siteId = 0;

        if (isset($queryParams['site_id'])) {
            $siteId = (int) $queryParams['site_id'];
        } elseif (isset($cookies['site_id']) && \in_array((int) $cookies['site_id'], $siteIds, true)) {
            $siteId = (int) $cookies['site_id'];
        }

        if (!\in_array($siteId, $siteIds, true)) {
            $siteId = $siteIds[0];
        }

        $currentSite = $this->siteRepo->findById($siteId);
        $templates = $this->bannerRepo->getAllBannerTemplates();
        $siteLanguages = $this->languageRepo->getSiteLanguages($siteId);

        // The site's banners and the selected one's settings, read flat by the
        // service the Shopify admin's API reads them with.
        $read = $this->settings->read($siteId, (int) ($queryParams['banner_id'] ?? 0), SiteActor::dashboardUser($userId));
        $banners = $read['banners'];
        $bannerRows = $read['bannerRows'];
        $bannerSettings = $read['bannerSettings'];
        $siteBannerId = $read['siteBannerId'];
        $templateId = $read['templateId'];

        // Determine banner type from site — prefer frameworks over legacy column
        $siteFrameworkIds = $this->frameworkRepo->getFrameworksForSite($siteId);
        $siteFrameworkNames = [];
        if ($siteFrameworkIds !== []) {
            foreach ($siteFrameworkIds as $fwId) {
                $fw = $this->frameworkService->getFramework($fwId);
                if ($fw !== null) {
                    $siteFrameworkNames[] = $fw['name'];
                }
            }
        }
        $bannerType = $this->deriveBannerType($siteFrameworkIds, (string) ($currentSite['banner_type'] ?? 'gdpr'));

        // Which sections the page shows follows the banner being edited, not
        // the site: on a two-law site the GDPR row has no opt-out centre and
        // the CCPA row has no preference centre. With one row the site's own
        // type still decides, so a gdpr_ccpa site on a single banner keeps
        // every section it has today.
        if (\count($bannerRows) > 1) {
            $bannerType = $read['selectedLaw'] ?? $bannerType;
        }

        $defaultLang = $this->languageRepo->getDefaultLanguage($siteId);
        $defaultLangId = $defaultLang !== null ? (int) $defaultLang['lang_id'] : 0;

        // Field groups and the values of every site language, pre-loaded for
        // instant tab switching. The IAB TCF texts come with TCF: without it
        // their group is marked locked and the page shows it as a paid row.
        $planFeatures = $this->settings->planFeatures($siteId, SiteActor::dashboardUser($userId));
        $texts = $this->content->texts(
            $siteBannerId,
            $templateId,
            array_map(static fn (array $lang): int => (int) $lang['id'], $siteLanguages),
            $planFeatures['tcf'],
        );
        $fieldGroups = $texts['fieldGroups'];
        $allLangValues = $texts['values'];

        // Parse disable_on_pages JSON into newline-separated text for textarea
        $disableOnPagesText = '';
        $disableOnPagesRaw = (string) ($currentSite['disable_on_pages'] ?? '');
        if ($disableOnPagesRaw !== '') {
            $pages = json_decode($disableOnPagesRaw, true);
            if (\is_array($pages)) {
                $disableOnPagesText = implode("\n", array_filter($pages));
            }
        }

        // Parse allowed_scripts JSON into newline-separated text for textarea
        $allowedScriptsText = '';
        $allowedScriptsRaw = (string) ($currentSite['allowed_scripts'] ?? '');
        if ($allowedScriptsRaw !== '') {
            $scripts = json_decode($allowedScriptsRaw, true);
            if (\is_array($scripts)) {
                $allowedScriptsText = implode("\n", array_filter($scripts));
            }
        }

        // Whether the branding toggle is offered at all. Same predicate as the
        // save and script generation, so the control a customer sees and the
        // banner they actually get cannot disagree — an agency-managed site
        // showing a disabled toggle while its script already drops the
        // branding would be a support ticket with no obvious cause.
        $canRemoveBranding = $read['canRemoveBranding'];

        $html = $this->twig->render('pages/banners/index.html.twig', [
            'title' => 'Banner Settings',
            'user' => $user,
            'sites' => $sites,
            'currentSite' => $currentSite,
            'siteId' => $siteId,
            'banners' => $banners,
            'bannerSettings' => $bannerSettings,
            'bannerType' => $bannerType,
            'siteFrameworkNames' => $siteFrameworkNames,
            'templates' => $templates,
            'siteLanguages' => $siteLanguages,
            'siteBannerId' => $siteBannerId,
            'fieldGroups' => $fieldGroups,
            'defaultLangId' => $defaultLangId,
            'allLangValues' => $allLangValues,
            'disableOnPagesText' => $disableOnPagesText,
            'allowedScriptsText' => $allowedScriptsText,
            'websiteKey' => (string) ($currentSite['website_key'] ?? ''),
            'customLayouts' => $this->layoutService->getCustomLayouts($siteId),
            'systemLayouts' => $this->layoutService->getSystemLayouts('gdpr'),
            'canRemoveBranding' => $canRemoveBranding,
            'gpcHonoured' => $read['gpcHonoured'],
            'gppOn' => $read['gpp'],
            'planFeatures' => $planFeatures,
            // One row per law when a site has more than one; the page edits
            // the selected one, or every one at once.
            'bannerRows' => $bannerRows,
            'selectedBannerId' => $siteBannerId,
            // What the generator fills an unsaved color with, so the color tab
            // shows the banner as it will actually render.
            'colorDefaults' => BannerColors::pageDefaults(),
            // The TCF vendor selection as stored; empty is every vendor.
            'tcfVendorSelection' => [
                'vendors' => TcfVendorCatalog::normaliseIds($bannerSettings['general']['allowed_vendors'] ?? []),
                'google' => TcfVendorCatalog::normaliseIds($bannerSettings['general']['allowed_google_vendors'] ?? []),
            ],
        ]);

        return ApiResponse::html($html);
    }

    /**
     * The law a banner row is for; the rule is {@see BannerSettingsService::rowLaw()}.
     *
     * @param array<string, mixed> $row
     */
    private static function rowLaw(array $row): string
    {
        return BannerSettingsService::rowLaw($row);
    }

    /**
     * Derive display_banner_type from selected frameworks for backward compat.
     *
     * @param list<string> $frameworkIds
     */
    private function deriveBannerType(array $frameworkIds, string $fallback): string
    {
        if ($frameworkIds === []) {
            return $fallback;
        }

        $hasGdpr = \in_array('gdpr', $frameworkIds, true) || \in_array('eprivacy_directive', $frameworkIds, true);
        $hasCcpa = \in_array('ccpa_cpra', $frameworkIds, true);

        if ($hasGdpr && $hasCcpa) {
            return 'gdpr_ccpa';
        }
        if ($hasCcpa) {
            return 'ccpa';
        }

        return 'gdpr';
    }
}
