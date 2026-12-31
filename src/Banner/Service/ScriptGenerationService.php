<?php

declare(strict_types=1);

namespace OCI\Banner\Service;

use Doctrine\DBAL\Connection;
use OCI\Compliance\Repository\PrivacyFrameworkRepositoryInterface;
use OCI\Infrastructure\Filesystem\OwnedFile;
use OCI\Compliance\Service\CanadaRegistration;
use OCI\Compliance\Service\PrivacyFrameworkService;
use OCI\Compliance\Service\TcfVendorCatalog;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\PricingService;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Policy\Service\PolicyService;
use OCI\Site\Repository\SiteConfigRepository;
use Psr\Log\LoggerInterface;

/**
 * Generates the per-site consent script (script.js).
 *
 * This is a faithful port of legacy ProcessSite::generate().
 * The generated output MUST be byte-identical to the legacy system.
 *
 * Pipeline:
 *   1. Load site info, plan, languages, banners
 *   2. For each banner type (gdpr/ccpa): build config JSON + HTML template
 *   3. Load JS template, replace ~33 placeholders
 *   4. Minify with MatthiasMullie\Minify
 *   5. Write to public/sites_data/{website_key}/script.js
 */
final class ScriptGenerationService
{
    /**
     * Conzent Cloud's own registered IAB CMP ID. Used only when CMP_ID is
     * unset; self-hosters must register with IAB Europe and set their own,
     * because this value is encoded into every TC string the install issues.
     */
    private const DEFAULT_CMP_ID      = 446;
    private const DEFAULT_CMP_VERSION = 3;

    /** IAB reserves 0 and 1, so a real CMP ID is always >= 2. */
    private const MIN_CMP_ID = 2;

    /**
     * Payment gateway hosts that are never held before consent. A checkout
     * that loads its payment window from one of these must be able to take
     * the payment without the visitor accepting anything: the script is
     * strictly necessary to the service the visitor asked for. Held, it was
     * replayed as marketing, so the shop stopped at the gateway's "please
     * wait" page until marketing cookies were accepted.
     *
     * Matched as substrings of the script or iframe URL, like every other
     * whitelist entry, so each one is written as //host/: a bare host would
     * also let through a tracker on www.paypal.com.example. Add a host only
     * after checking that it serves the gateway's script.
     */
    private const PAYMENT_GATEWAY_HOSTS = [
        '//ssl.ditonlinebetalingssystem.dk/', // ePay payment window
        '//static.bambora.com/', '//v1.checkout.bambora.com/', // Bambora / Worldline Online Checkout
        '//js.stripe.com/', '//m.stripe.network/',
        '//www.paypal.com/', '//www.paypalobjects.com/',
        '//js.klarna.com/', '//x.klarnacdn.net/',
        '//checkout.dibspayment.eu/', // Nexi / Nets Easy
        '//payment.quickpay.net/',
        '//js.mollie.com/',
        '//checkoutshopper-live.adyen.com/',
        '//js.braintreegateway.com/',
        '//web.squarecdn.com/',
        '//cdn.checkout.com/',
        '//js.authorize.net/',
        '//pay.google.com/', // Google Pay
        '//applepay.cdn-apple.com/', // Apple Pay
        '//checkout.vipps.no/', // Vipps MobilePay
    ];

    /**
     * Bot checks a form needs before it can be sent. Held, the widget never
     * rendered for a visitor who had not chosen yet, the form went out without
     * a token, and the form's server rejected it as spam. The check exists to
     * deliver the form the visitor is filling in, so it is strictly necessary.
     *
     * Written like the gateways, anchored on the host, and on the path where
     * the host serves other things too (reCAPTCHA lives on www.google.com).
     */
    private const BOT_CHALLENGE_HOSTS = [
        '//challenges.cloudflare.com/', // Cloudflare Turnstile
        '//www.google.com/recaptcha/', '//www.gstatic.com/recaptcha/', '//www.recaptcha.net/recaptcha/',
        '//js.hcaptcha.com/', '//newassets.hcaptcha.com/', // hCaptcha script and widget frame
    ];

    /**
     * Libraries and shop platform files a page's own code depends on. Held,
     * everything written against them fails ("$ is not defined") for a visitor
     * who has not chosen yet.
     *
     * jQuery is matched by file name in every form it ships in: versioned
     * (jquery-3.6.0.min.js), slim (jquery.slim.min.js), and its UI and migrate
     * builds (jquery-ui.min.js). The two bare names stay for URLs that carry
     * the name without a leading slash. code.jquery.com serves nothing else.
     *
     * The loaders carry this list and the two below themselves
     * (public/c/consent.js, public/cmp/conzent-cmp.js), so these scripts are
     * never held, not even until version.json arrives: a script that is held
     * and released later has lost its place in the page's order.
     * tests/js/builtin-whitelist.test.mjs fails when the copies differ.
     */
    private const LIBRARY_SCRIPTS = [
        'jquery.min.js', 'jquery.js', '/jquery.', '/jquery-', '//code.jquery.com/',
        'shopify.js', 'doofinder.com',
    ];

    /** oci_configuration key of the switch {@see self::idOnChoice()} reads. */
    private const ID_ON_CHOICE_KEY = 'consent_id_on_choice';

    /** oci_configuration key of the switch {@see self::usOptOut()} reads. */
    private const US_OPT_OUT_KEY = 'us_opt_out';

    /** oci_configuration key of the switch {@see self::gpp()} reads. */
    private const GPP_KEY = 'gpp';

    /**
     * oci_configuration key of what the site's own `us_opt_out` row held
     * before {@see self::setGpp()} turned it on; empty is no row.
     */
    private const GPP_US_OPT_OUT_BEFORE_KEY = 'gpp_us_opt_out_before';

    /** oci_configuration key of the id {@see self::gppMspaId()} reads. */
    private const GPP_MSPA_ID_KEY = 'gpp_mspa_id';

    private string $basePath;
    private string $resourcePath;
    private string $outputPath;
    private string $webRoot;
    private int $cmpId;
    private int $cmpVersion;
    /** The vendor list reader the TCF count uses, for the basePath it was made for. */
    private ?TcfVendorCatalog $tcfCatalog = null;
    private ?string $tcfCatalogBase = null;

    public function __construct(
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
        private readonly CachePurgeService $cachePurge,
        private readonly LayoutService $layoutService,
        private readonly PrivacyFrameworkService $frameworkService,
        private readonly PrivacyFrameworkRepositoryInterface $frameworkRepo,
        private readonly ?PricingService $pricingService = null,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?BrandingPolicy $brandingPolicy = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
    ) {
        $this->basePath = \dirname(__DIR__, 3);
        $this->resourcePath = $this->basePath . '/resources/consent';
        $this->outputPath = $this->basePath . '/public/sites_data';
        $this->webRoot = rtrim($_ENV['APP_URL'] ?? 'http://localhost:8098', '/') . '/';
        $this->cmpId = $this->resolveCmpId();
        $this->cmpVersion = $this->resolveCmpVersion();
    }

    /**
     * The CMP ID baked into every TC string this install issues.
     *
     * Was hardcoded to Conzent Cloud's ID, which meant self-hosters silently
     * signed their TC strings as Conzent. Now honours CMP_ID, falling back to
     * the Conzent Cloud ID only when nothing is configured.
     *
     * Registration is not verified here — an unregistered ID is logged loudly
     * but still used, because refusing to generate would take a running
     * install offline over a registry lookup.
     */
    private function resolveCmpId(): int
    {
        $configured = trim((string) ($_ENV['CMP_ID'] ?? ''));

        if ($configured === '' || $configured === '0') {
            return self::DEFAULT_CMP_ID;
        }

        if (!ctype_digit($configured) || (int) $configured < self::MIN_CMP_ID) {
            // [CNCMPID] is substituted into bare JS expression positions and the
            // CmpApi constructor throws on a non-integer, so a bad value here
            // would emit a broken script for every TCF site.
            $this->logger->error(
                "CMP_ID \"{$configured}\" is not a valid IAB CMP ID (expected an integer >= "
                . self::MIN_CMP_ID . '). Falling back to ' . self::DEFAULT_CMP_ID . '.',
            );

            return self::DEFAULT_CMP_ID;
        }

        $cmpId = (int) $configured;

        if ($cmpId !== self::DEFAULT_CMP_ID) {
            $this->logger->info("Generating TCF scripts with CMP ID {$cmpId}.");
        }

        return $cmpId;
    }

    private function resolveCmpVersion(): int
    {
        $configured = trim((string) ($_ENV['CMP_VERSION'] ?? ''));

        if ($configured === '' || !ctype_digit($configured) || (int) $configured < 1) {
            return self::DEFAULT_CMP_VERSION;
        }

        return (int) $configured;
    }

    /**
     * Delete the generated script files for a site and purge caches.
     */
    public function deleteScriptFiles(string $websiteKey, string $domain = ''): void
    {
        $dir = $this->outputPath . '/' . $websiteKey;

        if (is_dir($dir)) {
            $files = glob($dir . '/*');
            if ($files !== false) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
            @rmdir($dir);
        }

        $this->cachePurge->purgeForSite($websiteKey, $domain);
        $this->logger->info('Script files deleted for site', ['website_key' => $websiteKey]);
    }

    /**
     * The part of a site's row the bundle carries as `CNZ_config.user_site`.
     *
     * Only what the runtime reads. The bundle is public, downloaded by every
     * visitor of the site, and it used to carry the whole row minus a few
     * timestamps: the owner's user id, legacy ids, the suspension reason, the
     * compliance status and the rest.
     *
     * @param array<string, mixed> $site
     * @return array{domain: string, status: int, disable_on_pages: list<string>, consent_sharing_enabled: int}
     */
    public static function publicSiteInfo(array $site): array
    {
        // Legacy scripts read 1 = active, 0 = anything else.
        $status = $site['status'] ?? 0;
        $status = \is_int($status) ? $status : ($status === 'active' ? 1 : 0);

        $pages = $site['disable_on_pages'] ?? null;
        if (\is_string($pages) && $pages !== '') {
            $pages = json_decode($pages, true);
        }
        $pages = \is_array($pages) ? array_values(array_filter($pages, 'is_string')) : [];

        return [
            'domain' => (string) ($site['domain'] ?? ''),
            'status' => $status,
            'disable_on_pages' => $pages,
            'consent_sharing_enabled' => (int) ($site['consent_sharing_enabled'] ?? 1),
        ];
    }

    /**
     * Generate the consent script for a site.
     */
    public function generate(int $siteId): bool
    {
        $websiteKey = '';
        try {
            $site = $this->loadSite($siteId);
            if ($site === null) {
                return false;
            }

            $websiteKey = (string) $site['website_key'];
            $this->ensureOutputDir($websiteKey);
            $scriptPath = $this->outputPath . '/' . $websiteKey . '/script.js';

            // If site is not active (status != 1 in legacy, != 'active' in OCI), write empty script
            if ($this->isSiteDisabled($site)) {
                @file_put_contents($scriptPath, '');
                // The empty file gets a version of its own, or returning
                // visitors keep the banner from their cached script.js?v=.
                // No CMP is coming, so no tcf or gpp flag: the loader takes
                // its stubs down. Its blocker stays on.
                $this->writeVersionFile($websiteKey, $scriptPath, false, $this->buildAllowedScripts($site, $websiteKey), false, false, self::newVersionSalt());
                // Purge even here: otherwise a suspended site keeps serving its
                // banner from the edge, and when it is reactivated the edge keeps
                // serving this empty file instead.
                $this->cachePurge->purgeForSite($websiteKey, (string) ($site['domain'] ?? ''));
                return true;
            }

            $userId = (int) $site['user_id'];

            // ── Plan & Feature checks ──────────────────────────
            $planData = $this->loadPlanData($userId, $siteId);

            // A plan that could not be read must not publish a downgraded
            // bundle: the paid gates fail closed, so a paying site would go
            // live without its ad platform consent and custom CSS until the
            // next build. Keep the last good bundle; the next trigger builds.
            if ($this->keepsLastBundle($planData, $scriptPath)) {
                $this->logger->warning('Plan could not be read: last bundle kept, not rebuilt', [
                    'site_id' => $siteId,
                    'user_id' => $userId,
                ]);
                return false;
            }

            $planFeatures = $planData['features'];
            $isPaidPlan = $planData['is_paid'];

            // Branding is resolved ONCE per render, here, and threaded through
            // as a boolean. It used to be six separate `custom_branding` feature
            // checks across the GDPR and CCPA branches; an agency-managed site
            // now clears them all together or none of them, which is the only
            // way "no Conzent branding" can be a coherent state rather than a
            // banner with the logo gone but the revisit icon still ours.
            $canRemoveBranding = $this->brandingPolicy !== null
                ? $this->brandingPolicy->canRemoveBrandingForSite($siteId, $userId, $this->checkFeature('custom_branding', $planFeatures))
                : $this->checkFeature('custom_branding', $planFeatures);

            // ── Site metadata ──────────────────────────────────
            $siteDomain = (string) $site['domain'];
            // Strip protocol (safety net for legacy data) and port for JS domain matching
            $siteDomain = (string) preg_replace('#^https?://#i', '', $siteDomain);
            $siteDomain = explode('/', $siteDomain)[0]; // strip path
            $siteDomainHostname = preg_replace('#:\d+$#', '', $siteDomain);
            // The consent cookie is scoped to this host, so a "www." prefix must
            // never survive. A cookie on ".www.example.com" is rejected outright
            // by the browser when the visitor is on the apex (www is a CHILD of
            // the apex, not a parent), which silently breaks consent persistence
            // and re-shows the banner on every page load. Scoping to the apex is
            // correct in both directions, because ".example.com" is sent to
            // www.example.com as well. Stored data is left untouched; this is
            // normalised at generation so existing www-registered sites are
            // fixed by a regenerate alone.
            $siteDomainHostname = self::stripWwwPrefix((string) $siteDomainHostname);
            $debugMode = $site['debug_mode'] ?? 0;
            $blockIframe = $site['block_iframe'] ?? 0;
            $allowCrossDomain = $site['cross_domain_enabled'] ?? ($site['allow_cross_domain'] ?? 0);
            $defaultPrivacyPolicyUrl = $this->normalizeUrl($site['privacy_policy_url'] ?? ($site['privacy_policy'] ?? ''));
            $consentSharing = (int) ($site['consent_sharing_enabled'] ?? ($site['consent_sharing'] ?? 0));
            $rootDomain = $consentSharing === 1 ? $siteDomainHostname : '';
            $bannerDisplay = $this->resolveBannerDisplay($siteId, (string) ($site['display_banner_type'] ?? ($site['display_banner'] ?? 'gdpr')));
            $supportGcm = $site['gcm_enabled'] ?? ($site['support_gcm'] ?? 0);
            [
                'meta_consent_enabled' => $supportMetaConsent,
                'uet_enabled' => $supportUet,
                'clarity_enabled' => $supportClarity,
                'amazon_consent_enabled' => $supportAmazonConsent,
            ] = $this->adPlatformSignals($site, $planData);
            ['gtmContainerId' => $gtmContainerId, 'gtmDataLayer' => $gtmDataLayer] = GtmSettings::configOf($site);
            // Advanced Consent Mode only on a plan that carries it; otherwise
            // basic mode (Google tags wait for consent). The stored choice is
            // kept, so an upgrade brings it back.
            $allowTagFire = FreePlanRules::tagFire(
                (int) ($site['tag_fire_enabled'] ?? ($site['allow_tag_fire'] ?? 0)),
                $this->checkFeature(FreePlanRules::ADVANCED_CONSENT_MODE, $planFeatures),
            );
            $renewConsent = !empty($site['renew_user_consent_at'])
                ? strtotime((string) $site['renew_user_consent_at'])
                : (!empty($site['renew_user_consent'])
                    ? strtotime((string) $site['renew_user_consent'])
                    : strtotime((string) ($site['created_at'] ?? $site['created_date'] ?? 'now')));
            $siteLogo = $site['site_logo'] ?? '';
            $iconLogo = $site['icon_logo'] ?? '';
            $includeAllLang = (int) ($site['include_all_languages'] ?? ($site['include_all_lang'] ?? 0));
            $bannerDelay = (int) ($site['banner_delay_ms'] ?? ($site['banner_delay'] ?? 100));
            if ($bannerDelay === 0) {
                $bannerDelay = 100;
            }

            // ── Publisher country ──────────────────────────────
            $publisherCountry = $this->loadPublisherCountry($userId);

            // ── Languages ──────────────────────────────────────
            $defaultLang = $this->loadDefaultSiteLang($siteId);
            $defaultLangCode = $defaultLang['lang_code'] ?? 'en';
            $defaultLangId = (int) ($defaultLang['lang_id'] ?? 1);

            $defaultMainLang = $this->loadDefaultUserLang($userId);
            $defaultMainCode = $defaultMainLang['lang_code'] ?? $defaultLangCode;
            $defaultMainId = (int) ($defaultMainLang['id'] ?? $defaultLangId);

            $allLangs = $this->loadAllLanguages(
                $siteId,
                $planData['max_lang'] ?? 0,
                $includeAllLang,
                $planFeatures,
                // Only the free plan cuts what is served; an existing paid
                // plan keeps serving the languages it has today.
                ($planData['is_free'] ?? false) ? (int) ($planData['max_lang'] ?? 0) : 0,
            );

            // ── Block providers ────────────────────────────────
            $providerBlockLists = $this->loadBlockProviders($siteId, $userId);

            // ── Allowed domains ────────────────────────────────
            $allowedDomains = [$siteDomainHostname];
            // Keyed by the full normalised host, NOT by getDomainOnly(): that
            // helper keeps only the last two labels, so an associated domain on
            // a subdomain (test.example.com) collapsed onto the primary's key
            // and overwrote its policy URL, and example.co.uk collapsed to
            // co.uk. The runtime looks these up by hostname, so full hosts are
            // also the only keys that can ever match.
            $policyList = [$siteDomainHostname => $defaultPrivacyPolicyUrl];
            $associatedDomains = $this->loadAssociatedDomains($siteId, $userId);
            foreach ($associatedDomains as $ad) {
                $associatedHost = self::stripWwwPrefix((string) preg_replace('#:\d+$#', '', (string) $ad['domain']));
                $allowedDomains[] = $associatedHost;

                // The per-domain privacy policy is optional. When it is blank,
                // inherit the site's own policy rather than storing an empty
                // string, so an associated domain always has a working link.
                $associatedPolicy = $this->normalizeUrl($ad['privacy_policy'] ?? '');
                $policyList[$associatedHost] = $associatedPolicy !== ''
                    ? $associatedPolicy
                    : $defaultPrivacyPolicyUrl;
            }

            // ── Load banners ───────────────────────────────────
            $bannerList = $this->loadBanners($siteId, $bannerDisplay);

            $directSetting = json_encode([
                'allowed_categories' => ['necessary'],
                'allowed_scripts' => [],
                'allowed_cookies' => [],
                'cookieTypes' => [],
                'beaconsList' => [],
                'cookiesList' => [],
                'shortCodes' => new \stdClass(),
                'allowedVendors' => [],
                'allowedGoogleVendors' => [],
                'policy_list' => new \stdClass(),
                'themeSettings' => new \stdClass(),
                'css_content' => '',
                'html' => '',
                'cookie_audit_table' => '',
                'cookie_policy_html' => '',
                'privacy_policy_html' => '',
                'banner_type' => 'popup',
                'banner_position' => '-center',
                'geo_target_selected' => [],
            ], JSON_THROW_ON_ERROR);
            $directCcpaSetting = '[]';
            $geoTarget = '';
            $isIab = 0;
            $siteCookies = [];
            $cookiesCategory = [];
            $cookiesCategoryList = [];
            $preferedLangs = [];
            $placeholderText = [];
            $necessaryCookies = [];
            $siteinfo = self::publicSiteInfo($site);

            // ── Banner categories (all categories) ─────────────
            $allCats = $this->loadBannerCategories();

            // The TCF banner's vendor selection, for the built vendor count.
            $iabVendorSelection = [[], []];
            foreach ($bannerList as $bannerinfo) {
                if (!$bannerinfo) {
                    continue;
                }

                $langList = [];
                $beacons = [];
                $cookies = [];
                $trans = [];
                $catItems = [];
                $cookieTypes = [];
                $translations = [];
                $siteLanguages = [];

                // Build language list
                foreach ($allLangs as $val) {
                    $langList[(int) $val['id']] = $val['lang_code'];
                    $siteLanguages[] = $val['lang_code'];
                }
                // Ensure at least the default language is present
                if ($langList === []) {
                    $langList[$defaultLangId] = $defaultLangCode;
                    $siteLanguages[] = $defaultLangCode;
                }
                // Ensure default language is first so fallback lookups work
                $preferedLangs = $langList;
                if (isset($preferedLangs[$defaultLangId])) {
                    $preferedLangs = [$defaultLangId => $preferedLangs[$defaultLangId]] + $preferedLangs;
                }

                // ── Decode banner settings ─────────────────────
                $cookieLaws = $bannerinfo['consent_type'] ?? 'gdpr';
                $userBannerId = (int) ($bannerinfo['id'] ?? 0);
                $defaultBannerId = (int) ($bannerinfo['banner_id'] ?? $bannerinfo['template_id'] ?? 0);

                // Color config from default template
                $consentColorConfig = $this->loadConsentBannerSetting($defaultBannerId, 'color_setting');
                $consentColorConfig['option_value'] = json_decode($consentColorConfig['option_value'] ?? '{}', true) ?: [];

                // OCI stores settings in separate columns; legacy uses single option_value JSON
                if (isset($bannerinfo['option_value']) && \is_string($bannerinfo['option_value']) && $bannerinfo['option_value'] !== '') {
                    $optionsVal = json_decode($bannerinfo['option_value'], true) ?: [];
                } else {
                    // Reconstruct from OCI separate columns
                    $colorData = \is_string($bannerinfo['color_setting'] ?? null) ? (json_decode($bannerinfo['color_setting'], true) ?: []) : ($bannerinfo['color_setting'] ?? []);
                    $activeTheme = $colorData['_activeTheme'] ?? null;
                    $optionsVal = [
                        'general' => \is_string($bannerinfo['general_setting'] ?? null) ? (json_decode($bannerinfo['general_setting'], true) ?: []) : ($bannerinfo['general_setting'] ?? []),
                        'layout' => \is_string($bannerinfo['layout_setting'] ?? null) ? (json_decode($bannerinfo['layout_setting'], true) ?: []) : ($bannerinfo['layout_setting'] ?? []),
                        'content' => \is_string($bannerinfo['content_setting'] ?? null) ? (json_decode($bannerinfo['content_setting'], true) ?: []) : ($bannerinfo['content_setting'] ?? []),
                        'colors' => $colorData,
                        'custom_css' => $bannerinfo['custom_css'] ?? '',
                        'color_theme' => $activeTheme ?? $bannerinfo['color_theme'] ?? 'dark',
                        'base_theme' => $activeTheme ?? $bannerinfo['base_theme'] ?? 'dark',
                    ];
                }

                $catNames = [];
                $cookieTypesList = [];
                $cookieDesc = [];
                $cookieDuration = [];
                $catSlugs = [];
                $showRespectGpc = 0;
                $googlePrivacyPolicy = '';
                $globalPrivacyPolicy = '';
                $showMoreText = '';
                $showLessText = '';
                $doNotSellCheckbox = '';
                $categoryOnFirstLayer = 0;

                // Build category slug map
                foreach ($allCats as $catItem) {
                    $catSlugs[(int) $catItem['id']] = $catItem['slug'];
                }

                // ── Load cookie categories per language ────────
                foreach ($preferedLangs as $langIdKey => $langCode) {
                    $userCatList = $this->loadUserCookieCategories($userId, $siteId, $langIdKey);
                    $catListArr = [];
                    foreach ($userCatList as $ccVal) {
                        $catListArr[$ccVal['slug']][$langCode] = $ccVal;
                    }

                    $defaultCats = $this->loadDefaultCookieCategories($langIdKey);
                    foreach ($defaultCats as $valItem) {
                        $val = $catListArr[$valItem['slug']][$langCode] ?? $valItem;

                        $cookieTypesList[$val['slug']]['type'][$langCode] = $val['name'];
                        $cookieTypesList[$val['slug']]['name'][$langCode] = $val['name'];
                        $cookieTypesList[$val['slug']]['value'] = $val['slug'];
                        $cookieTypesList[$val['slug']]['description'][$langCode] = $val['description'];
                        $translations['conzent_preference_' . $val['slug'] . '_title'][$langCode] = $val['name'];
                        $translations['conzent_preference_' . $val['slug'] . '_description'][$langCode] = $val['description'];

                        $catItems[(int) $val['id']] = [
                            'slug' => $val['slug'],
                            'website_id' => $siteId,
                            'default_consent' => $val['default_consent'] ?? 0,
                        ];
                        $catNames[(int) $val['id']]['name'][$langCode] = $val['name'];
                        $catNames[(int) $val['id']]['description'][$langCode] = $val['description'];
                    }
                }

                // Merge names/descriptions into catItems
                foreach ($catItems as $ckey => $cval) {
                    if (isset($catNames[$ckey])) {
                        $catItems[$ckey]['name'] = $catNames[$ckey]['name'];
                        $catItems[$ckey]['description'] = $catNames[$ckey]['description'];
                    }
                }

                // Convert cookieTypes to indexed array
                foreach ($cookieTypesList as $cval) {
                    $cookieTypes[] = $cval;
                }

                // ── Load banner content/translations per language
                $cookiesArr = [];
                $iabTranslations = [];
                $cookieDescription = [];

                foreach ($preferedLangs as $langIdKey => $langCode) {
                    $contentsRaw = $this->loadUserBannerContent($siteId, $langIdKey, $userBannerId);
                    $defaultContent = $this->loadDefaultBannerContent($langIdKey, $cookieLaws);
                    if (empty($defaultContent)) {
                        $defaultContent = $this->loadDefaultBannerContent($defaultMainId, $cookieLaws);
                    }

                    // Index user overrides by field_name for reliable lookup
                    $contentsByField = [];
                    foreach ($contentsRaw as $row) {
                        $fn = $row['field_name'] ?? '';
                        if ($fn !== '') {
                            $contentsByField[$fn] = $row;
                        }
                    }

                    foreach ($defaultContent as $key => $val) {
                        $langItem = $val;
                        // Use banner field category_key (cookie_notice, preference_center, etc.)
                        // NOT cookie category slugs — these are different taxonomies
                        $fieldCategoryKey = $langItem['category_key'] ?? '';
                        $fieldName = $langItem['field_name'] ?? '';
                        $fieldValue = $langItem['trans_value'] ?? $langItem['default_value'] ?? '';

                        if (isset($contentsByField[$fieldName])) {
                            $userValue = $contentsByField[$fieldName]['u_field_value'] ?? '';
                            if ($userValue !== '') {
                                $fieldValue = $userValue;
                            }
                        }

                        // For critical UI fields (buttons, labels), fall back to the
                        // default language translation if the current language is empty.
                        if ($fieldValue === '' && $langCode !== $defaultLangCode) {
                            $translationKey = str_starts_with($fieldName, 'iab_')
                                ? 'conzent_' . $fieldName
                                : 'conzent_' . $fieldCategoryKey . '_' . $fieldName;
                            $fieldValue = $translations[$translationKey][$defaultLangCode]
                                ?? $translations[$translationKey][$defaultMainCode]
                                ?? '';
                        }

                        if ($fieldName === 'cookie_policy_url') {
                            if ($fieldValue === '') {
                                $fieldValue = $defaultPrivacyPolicyUrl;
                            } else {
                                $fieldValue = $this->normalizeUrl($fieldValue);
                            }
                            $policyList[$this->getDomainOnly($siteDomain)] = $fieldValue;
                        }
                        if ($fieldName === 'google_privacy_url') {
                            if ($fieldValue === '') {
                                $fieldValue = 'https://business.safety.google/privacy';
                            }
                        }
                        if ($fieldName === 'alt_text_blocked_content') {
                            $placeholderText[$langCode] = $fieldValue;
                        }
                        if (str_starts_with($fieldName, 'iab_')) {
                            $iabTranslations['conzent_' . $fieldName][$langCode] = $fieldValue;
                        } else {
                            $translations['conzent_' . $fieldCategoryKey . '_' . $fieldName][$langCode] = $fieldValue;
                        }
                    }

                    // Load cookies
                    $items = $this->loadSiteCookies($userId, $siteId, $langIdKey);
                    if (empty($items) && $defaultLangId !== $langIdKey) {
                        $items = $this->loadSiteCookies($userId, $siteId, $defaultLangId);
                    }

                    foreach ($items as $rows) {
                        $catName = $catItems[(int) ($rows['category_id'] ?? 0)]['slug'] ?? '';
                        $expiryDate = $rows['duration'] ?? '';
                        $cookieName = $rows['cookie_name'] ?? $rows['name'] ?? '';

                        $siteCookies[$cookieName] = [
                            'name' => $cookieName,
                            'domain' => $rows['cookie_domain'] ?? $rows['domain'] ?? '',
                            'category' => $catName,
                        ];
                        $cookiesArr[$cookieName] = [
                            'name' => $cookieName,
                            'category' => $catName,
                            'domain' => $rows['cookie_domain'] ?? $rows['domain'] ?? '',
                            'description' => $rows['description'] ?? '',
                            'expire' => $expiryDate,
                        ];
                        $cookieDescription[$cookieName]['description'][$langCode] = $rows['description'] ?? '';
                        $cookieDuration[$cookieName]['duration'][$langCode] = $expiryDate;

                        if ($catName === 'necessary' || $catName === 'functional') {
                            if (!\in_array($cookieName, $necessaryCookies, true)) {
                                $necessaryCookies[] = $cookieName;
                            }
                        }
                    }
                }

                // Merge multilingual descriptions/durations into cookies
                foreach ($cookiesArr as $ckey => $cval) {
                    $cookiesArr[$ckey]['duration'] = $cookieDuration[$ckey]['duration'] ?? [];
                    $cookiesArr[$ckey]['description'] = $cookieDescription[$ckey]['description'] ?? [];
                    $cookies[$cval['category']][] = $cookiesArr[$ckey];
                    $cookiesCategoryList[] = $cval['category'];
                }

                // Load beacons
                $beaconsArr = $this->loadBeacons($siteId);
                foreach ($beaconsArr as $rows) {
                    if (isset($catItems[(int) ($rows['category_id'] ?? 0)])) {
                        $beacons[] = [
                            'category' => $catItems[(int) $rows['category_id']]['slug'],
                            'url' => $rows['url'],
                        ];
                    }
                }

                // ── Build banner config (extracted for A/B variant reuse) ──
                $configCtx = [
                    'cookieLaws' => $cookieLaws,
                    'consentColorConfig' => $consentColorConfig,
                    'planFeatures' => $planFeatures,
                    'canRemoveBranding' => $canRemoveBranding,
                    'customCssAllowed' => $this->customCssAllowed($canRemoveBranding, $planData),
                    'siteLogo' => $siteLogo,
                    'iconLogo' => $iconLogo,
                    'siteDomain' => $siteDomain,
                    'cookieTypes' => $cookieTypes,
                    'translations' => $translations,
                    'iabTranslations' => $iabTranslations,
                    'cookies' => $cookies,
                    'beacons' => $beacons,
                    'necessaryCookies' => $necessaryCookies,
                    'allowTagFire' => (int) $allowTagFire,
                    'supportGcm' => (int) $supportGcm,
                    'supportMetaConsent' => (int) $supportMetaConsent,
                    'supportUet' => (int) $supportUet,
                    'supportClarity' => (int) $supportClarity,
                    'supportAmazonConsent' => (int) $supportAmazonConsent,
                    'gtmContainerId' => $gtmContainerId,
                    'gtmDataLayer' => $gtmDataLayer,
                    'renewConsent' => $renewConsent,
                    'bannerDelay' => $bannerDelay,
                    'websiteKey' => $websiteKey,
                    'policyList' => $policyList,
                    'rootDomain' => $rootDomain,
                    'siteId' => $siteId,
                    'userBannerId' => $userBannerId,
                    'site' => $site,
                    // What the theme editor's quick settings need in the
                    // bundle: Shopify stores only.
                ];

                $bannerResult = $this->buildBannerConfig($optionsVal, $bannerinfo, $configCtx);
                $configArray = $bannerResult['configArray'];
                $geoTarget = $bannerResult['geoTarget'];
                $isIab = max($isIab, $bannerResult['isIab']);
                if ($bannerResult['isIab'] === 1) {
                    $iabVendorSelection = $bannerResult['tcfVendors'];
                }

                // ── Bundle slimming: translations leave the bundle ──
                // shortCodes and the per-category texts carry every site
                // language (up to 86) while a visitor uses exactly one — that
                // was ~50-60% of the bundle. Keep only the main language
                // inline; every other language becomes a lazy side file the
                // runtime fetches when the page language differs (and falls
                // back to the main language when it can't).
                $split = $this->splitTranslationsByLanguage($configArray, $defaultMainCode);
                $configArray = $split['config'];
                $configArray['_i18n'] = $this->writeI18nFiles($websiteKey, $cookieLaws, $split['i18n']);

                // Save context for A/B variant building (first banner pass wins)
                if (!isset($abConfigCtx)) {
                    $abConfigCtx = $configCtx;
                    $abControlOptionsVal = $optionsVal;
                    $abControlConfig = $configArray;
                    $abControlBannerRow = $bannerinfo;
                }

                // Write config JSON
                $configJsonPath = $this->outputPath . '/' . $websiteKey . '/' . $cookieLaws . '_config.json';
                $scriptContent = json_encode($configArray, JSON_THROW_ON_ERROR);
                $scriptContent = str_replace('[WEBSITE_KEY]', $websiteKey, $scriptContent);
                $scriptContent = str_replace('[API_PATH]', $this->webRoot . 'api/v1', $scriptContent);
                $scriptContent = str_replace('[WEB_PATH]', $this->webRoot, $scriptContent);

                if ($bannerDisplay !== 'gdpr_ccpa') {
                    $directSetting = $scriptContent;
                } else {
                    if ($cookieLaws === 'ccpa') {
                        $directCcpaSetting = $scriptContent;
                    }
                    if ($cookieLaws === 'gdpr') {
                        $directSetting = $scriptContent;
                    }
                    @file_put_contents($configJsonPath, $scriptContent);
                    $geoTarget = '';
                }
            }
            // ── End banner loop ────────────────────────────────

            // ── IAB2 support ───────────────────────────────────
            $IAB2_STUB = '';
            $IAB2_SCRIPT = '';
            $IAB2LOADTCF = '';
            $SAVE_TCF = '';
            $APPEND_FIELD_TCF = '';
            $UPDATE_TCF = '';
            $Load_elements = '';
            $iab_replace_tags = '';
            $iab_replace_count = '';

            if ($isIab === 1) {
                $IAB2_STUB = (string) file_get_contents($this->resourcePath . '/js/stub.js');
                $IAB2_SCRIPT = (string) file_get_contents($this->resourcePath . '/js/iab-script.js');
                $IAB2LOADTCF = "\nif(CNZ_config.settings.iab_support == 1){\n\tloadIabtcf();\n}\n";
                $SAVE_TCF = "\nif(CNZ_config.settings.iab_support == 1){\n\tsaveTcf(b_action,law_type);\n}";
                // The answer of a visitor asked on IAB Canada's terms is not a
                // TC string; the record has it in gpp_string.
                $APPEND_FIELD_TCF = "\nif(CNZ_config.settings.iab_support == 1){\n\tparams_form.append(\"tcf_data\", cz._tcfCanada ? \"\" : cz._cnzStore._tcStringValue);\n\tparams_form.append(\"gacm_data\", cz._addtlConsent);\n}";
                $UPDATE_TCF = "\nif(CNZ_config.settings.iab_support == 1){\n\tupdateTcf(b_action);\n}";
                $Load_elements = "\nif(CNZ_config.settings.iab_support == 1){\n\tloadIabelements();\n}";

                // The banner is drawn before the vendor list has arrived
                // (cz._tcfReady === false): the purpose and vendor sections are
                // left as empty slots that iab-script.js fills when it lands.
                $iab_replace_tags = "if(CNZ_config.settings.iab_support == 1){\n"
                    . "\t\t\t\t\t\t\t\t\tvar iab_tabs = cz._tcfReady === false ? cnzIabSlots() : createPnfTabs(),iab_vendors = cz._tcfReady === false ? iab_tabs : createVendorTabs();\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('{{count}}',total_vendors);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('{vendor_count}',total_vendors);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_PURPOSES]',iab_tabs['purposes']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_PURPOSES_COUNT]',iab_tabs['purposes_count']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_PURPOSES_TOGGLE]',iab_tabs['purposes_toggle']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_SPECIAL_PURPOSES]',iab_tabs['special_purposes']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_SPECIAL_PURPOSES_COUNT]',iab_tabs['special_purposes_count']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_SPECIAL_PURPOSES_TOGGLE]',iab_tabs['special_purposes_toggle']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_FEATURES]',iab_tabs['features']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_FEATURES_COUNT]',iab_tabs['features_count']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_FEATURES_TOGGLE]',iab_tabs['features_toggle']);\n"
                    // TCF 2.4 Features standard text. The `|| ''` guards against a
                    // site still serving a cached pre-2.4 bundle, where the key is
                    // absent and replaceAll would print the word "undefined".
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_FEATURES_STANDARD_TEXT]',iab_tabs['features_standard_text'] || '');\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_SPECIAL_FEATURES]',iab_tabs['special_features']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_SPECIAL_FEATURES_COUNT]',iab_tabs['special_features_count']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_SPECIAL_FEATURES_TOGGLE]',iab_tabs['special_features_toggle']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_VENDORS_THIRDPARTY]',iab_vendors['third_party']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_VENDORS_THIRDPARTY_COUNT]',iab_vendors['third_party_count']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_VENDORS_THIRDPARTY_TOGGLE]',iab_vendors['third_party_toggle']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_VENDORS_GOOGLE_AD]',iab_vendors['google_ad']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_VENDORS_GOOGLE_AD_COUNT]',iab_vendors['google_ad_count']);\n"
                    . "\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('[IAB_VENDORS_GOOGLE_AD_TOGGLE]',iab_vendors['google_ad_toggle']);\n"
                    . "\t\t\t\t\t\t\t\t}";

                // Before the vendor list arrives the count comes from the list
                // on disk when this script was built, wrapped so iab-script.js
                // can set the exact figure once the list it describes is loaded.
                $builtVendorCount = $this->iabDisclosedVendorCount(...$iabVendorSelection);
                $iab_replace_count = "if(CNZ_config.settings.iab_support == 1){\n"
                    . "\t\t\t\t\t\t\t\t\t\tvar total_vendors = " . ($builtVendorCount !== null ? (string) $builtVendorCount : "''") . ";\n"
                    . "\t\t\t\t\t\t\t\t\t\tif(cz._thirdPartyLists){ \n"
                    . "\t\t\t\t\t\t\t\t\t\t\ttotal_vendors = (cz._thirdPartyLists[0].sublist.length + cz._thirdPartyLists[1].sublist.length);\n"
                    . "\t\t\t\t\t\t\t\t\t\t}\n"
                    . "\t\t\t\t\t\t\t\t\t\tif(cz._tcfReady === false){ total_vendors = '<span class=\"cnz-iab-vendor-count\">' + total_vendors + '</span>'; }\n"
                    . "\t\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('{{count}}',total_vendors);\n"
                    . "\t\t\t\t\t\t\t\t\t\tcookieNotice = cookieNotice.replaceAll('{vendor_count}',total_vendors);\n"
                    . "\t\t\t\t\t\t\t\t\t}";
            }

            // ── Show ads ───────────────────────────────────────
            $showAds = 'showInfo();';
            /*if ($isPaidPlan) {
                $showAds = '';
            }*/

            // ── Main script template replacement ───────────────
            $mainScript = (string) file_get_contents($this->resourcePath . '/js/conzent.script.js');

            // IAB stub/script are already minified — use unique string tokens so we
            // can inject them AFTER minification (the minifier chokes on re-minifying
            // the 100 KB IAB bundle, producing truncated output).
            // Tokens are string literals that survive minification (comments get stripped).
            $iabStubToken = '"__IAB2_STUB_TOKEN__"';
            $iabScriptToken = '"__IAB2_SCRIPT_TOKEN__"';
            $mainScript = str_replace('[IAB2_STUB]', $IAB2_STUB !== '' ? $iabStubToken : '', $mainScript);
            $mainScript = str_replace('[IAB2_SCRIPT]', $IAB2_SCRIPT !== '' ? $iabScriptToken : '', $mainScript);
            $mainScript = str_replace('[IAB2LOADTCF]', $IAB2LOADTCF, $mainScript);
            $mainScript = str_replace('[SAVE_TCF]', $SAVE_TCF, $mainScript);
            $mainScript = str_replace('[UPDATE_TCF]', $UPDATE_TCF, $mainScript);
            $mainScript = str_replace('[APPEND_FIELD_TCF]', $APPEND_FIELD_TCF, $mainScript);
            $mainScript = str_replace('[IAB_LOADELEMENT]', $Load_elements, $mainScript);
            $mainScript = str_replace('[IAB_REPLACE_TAGS]', $iab_replace_tags, $mainScript);
            $mainScript = str_replace('[IAB_REPLACE_COUNT]', $iab_replace_count, $mainScript);

            // IAB GPP: the __gpp API, only in the bundle of a site that has it
            // on and whose plan carries it.
            $gpp = $this->gppServed($siteId, $planData);
            $mainScript = str_replace('[GPP_API]', $gpp ? (string) file_get_contents($this->resourcePath . '/js/gpp-api.js') : '', $mainScript);
            $mainScript = str_replace('[GPP_MSPA_ID]', (string) ($gpp ? $this->gppMspaId($siteId) : 0), $mainScript);
            $mainScript = str_replace('[GPP_CA_CMP_ID]', (string) ($gpp ? $this->gppCanadaCmpId() : 0), $mainScript);

            // Advanced vs Basic Consent Mode: whitelist Google hosts only in Advanced mode
            // Token is a string literal to survive minification (brackets get stripped).
            $googleHostsWhitelist = (int) $allowTagFire === 1
                ? '["www.googletagmanager.com","googletagmanager.com","www.google-analytics.com","google-analytics.com","www.googleadservices.com","googleads.g.doubleclick.net","pagead2.googlesyndication.com"]'
                : '[]';
            $mainScript = str_replace('"__GOOGLE_HOSTS__"', $googleHostsWhitelist, $mainScript);

            // Core replacements
            $mainScript = str_replace('[CNCMPID]', (string) $this->cmpId, $mainScript);
            $mainScript = str_replace('[CNCMPVERSION]', (string) $this->cmpVersion, $mainScript);
            $mainScript = str_replace('[WEBSITE_KEY]', $websiteKey, $mainScript);
            $mainScript = str_replace('[DISPLAY_BANNER]', $bannerDisplay, $mainScript);
            $mainScript = str_replace('[SITE_DOMAIN]', $siteDomainHostname, $mainScript);
            $mainScript = str_replace('[API_PATH]', $this->webRoot . 'api/v1', $mainScript);
            $mainScript = str_replace('[WEB_PATH]', $this->webRoot, $mainScript);
            $mainScript = str_replace('[SETTINGS]', $directSetting, $mainScript);
            $mainScript = str_replace('[CCPA_SETTINGS]', $directCcpaSetting, $mainScript);
            $mainScript = str_replace('[DEBUG_MODE]', (string) $debugMode, $mainScript);
            $mainScript = str_replace('[BLOCK_IFRAMES]', (string) $blockIframe, $mainScript);
            $mainScript = str_replace('[CROSS_DOMAINS]', (string) $allowCrossDomain, $mainScript);
            $mainScript = str_replace('[ID_ON_CHOICE]', $this->idOnChoice($siteId) ? '1' : '0', $mainScript);
            $mainScript = str_replace('[US_OPT_OUT]', $this->usOptOut($siteId) ? '1' : '0', $mainScript);
            $mainScript = str_replace('[PUBLISHER_COUNTRY]', $publisherCountry, $mainScript);
            $mainScript = str_replace('[USER_SITE]', json_encode($siteinfo, JSON_THROW_ON_ERROR), $mainScript);
            $mainScript = str_replace('[PLACEHOLDER_TRANS]', json_encode($placeholderText, JSON_THROW_ON_ERROR), $mainScript);
            $mainScript = str_replace('[DEFAULT_LANG]', $defaultLangCode, $mainScript);
            $mainScript = str_replace('[MAIN_LANG]', $defaultMainCode, $mainScript);
            $mainScript = str_replace('[PREFERED_LANGS]', json_encode($siteLanguages ?? array_values($preferedLangs), JSON_THROW_ON_ERROR), $mainScript);
            $mainScript = str_replace('[PLACEHOLDER_TEXT]', '[conzent_alt_text_blocked_content]', $mainScript);
            $mainScript = str_replace('[SHOW_ADS]', $showAds, $mainScript);

            // Cookie categories and site cookies
            if (!empty($cookiesCategoryList)) {
                $uniqueCats = array_unique($cookiesCategoryList);
                foreach ($uniqueCats as $ckval) {
                    $cookiesCategory[] = ['slug' => $ckval];
                }
            }
            if (!empty($siteCookies)) {
                $siteCookiesArr = [];
                foreach ($siteCookies as $ckval) {
                    $siteCookiesArr[$ckval['category']][] = ['name' => $ckval['name'], 'domain' => $ckval['domain']];
                }
                $siteCookies = $siteCookiesArr;
            }

            $mainScript = str_replace('[COOKIES_CATEGORIES]', json_encode($cookiesCategory, JSON_THROW_ON_ERROR), $mainScript);
            $mainScript = str_replace('[SITE_COOKIES_LIST]', json_encode($siteCookies, JSON_THROW_ON_ERROR), $mainScript);
            $mainScript = str_replace('[PROVIDERS_BLOCKED]', json_encode($providerBlockLists, JSON_THROW_ON_ERROR), $mainScript);
            $mainScript = str_replace('[BLOCKED_COOKIE_PATTERNS]', json_encode($this->loadBlockedCookiePatterns(), JSON_THROW_ON_ERROR), $mainScript);

            // Privacy framework rules map (geo-aware behaviour)
            $frameworkRules = $this->buildFrameworkRulesMap($siteId);
            $mainScript = str_replace('[FRAMEWORK_RULES]', json_encode($frameworkRules, JSON_THROW_ON_ERROR), $mainScript);

            // Geo target and location lookup: one decision, see geoPlaceholders()
            $geo = self::geoPlaceholders($geoTarget, $bannerDisplay, $isIab);
            $mainScript = str_replace('[GEO_TARGET]', $geo['geoTarget'], $mainScript);

            $mainScript = str_replace('[ALLOWED_DOMAINS]', json_encode($allowedDomains, JSON_THROW_ON_ERROR), $mainScript);

            $mainScript = str_replace('[LOAD_LOCATION]', $geo['loadLocation'], $mainScript);

            // Load config / direct load / ready load
            if ($bannerDisplay === 'gdpr_ccpa' || $isIab === 1) {
                $scriptCode = '';
                if (!($bannerDisplay === 'gdpr' || $bannerDisplay === 'ccpa') || $isIab !== 1) {
                    $scriptCode = "\n\t\t\t\t\t\t\t//await load_config(config_json);\n\t\t\t\t\t\t\t//waitforload(1000);\n\t\t\t\t\t\t\t";
                }

                if ($isIab === 1) {
                    // For TCF: loadIabtcf() handles Conzent.init() after vendor list loads (iab-script.js:2608).
                    // Do NOT call Conzent.init() in $directLoad — vendor data isn't ready yet.
                    // But loadInit() (GCM, GTM inject, consent listeners) must still run.
                    $readyScript = "\n\t\t\t\t\t\t_resolveActiveConfig();\n\t\t\t\t\t\tloadInit();\n\t\t\t\t\t\t\"complete\" === document.readyState ? scanCookie() : window.addEventListener(\"load\", scanCookie);";
                    $directLoad = '';
                } else {
                    $readyScript = '';
                    $directLoad = "\n\t\t\t\t\t\t_resolveActiveConfig();\n\t\t\t\t\t\tvar show_banner_new = _showBanner();\n\t\t\t\t\t\tif(show_banner_new){\n\t\t\t\t\t\t\t_cnzDebug('show','Conzent.init() called — rendering banner');\n\t\t\t\t\t\t\tConzent.init();\n\t\t\t\t\t\t} else {\n\t\t\t\t\t\t\t_cnzDebug('hide','Conzent.init() skipped — _showBanner() returned 0');\n\t\t\t\t\t\t\t_showDebugState();\n\t\t\t\t\t\t}\n\t\t\t\t\t\tloadInit();\n\t\t\t\t\t\t\n\t\t\t\t\t\t\"complete\" === document.readyState ? scanCookie() : window.addEventListener(\"load\", scanCookie);\n\t\t\t\t\t\t";
                }

                $mainScript = str_replace('[LOAD_CONFIG]', $scriptCode, $mainScript);
                $mainScript = str_replace('[DIRECT_LOAD]', $directLoad, $mainScript);
                $mainScript = str_replace('[READY_LOAD]', $readyScript, $mainScript);
            } else {
                $directLoad = "\n\t\t\t\t\t_resolveActiveConfig();\n\t\t\t\t\tvar show_banner_new = _showBanner();\n\t\t\t\t\tif(show_banner_new){\n\t\t\t\t\t\t_cnzDebug('show','Conzent.init() called — rendering banner');\n\t\t\t\t\t\tConzent.init();\n\t\t\t\t\t} else {\n\t\t\t\t\t\t_cnzDebug('hide','Conzent.init() skipped — _showBanner() returned 0');\n\t\t\t\t\t\t_showDebugState();\n\t\t\t\t\t}\n\t\t\t\t\tloadInit();\n\t\t\t\t\t";
                $mainScript = str_replace('[LOAD_CONFIG]', '', $mainScript);
                $mainScript = str_replace('[DIRECT_LOAD]', $directLoad, $mainScript);
                $mainScript = str_replace('[READY_LOAD]', '', $mainScript);
            }

            // ── A/B variant configs ─────────────────────────────
            $abVariants = $this->loadABVariants(
                $siteId,
                $abControlConfig ?? [],
                $abControlOptionsVal ?? [],
                $abControlBannerRow ?? [],
                $abConfigCtx ?? [],
                $defaultMainCode,
                $planFeatures,
            );
            $mainScript = str_replace('[AB_VARIANTS]', json_encode($abVariants, JSON_THROW_ON_ERROR), $mainScript);

            // ── Write, minify, then inject pre-minified IAB code ─
            $versionSalt = $this->versionSalt($websiteKey, $scriptPath); // reads the files this build replaces
            $written = file_put_contents($scriptPath, $mainScript);
            if ($written === false) {
                throw new \RuntimeException('Failed to write script: ' . $scriptPath);
            }
            $cacheDisabled = filter_var($_ENV['DISABLE_CACHE'] ?? 'false', FILTER_VALIDATE_BOOLEAN);

            if (!$cacheDisabled) {
                $this->minifyScript($scriptPath);
            }

            // Inject pre-minified IAB stub/script after minification
            if ($IAB2_STUB !== '' || $IAB2_SCRIPT !== '') {
                $minified = (string) file_get_contents($scriptPath);
                $minified = str_replace($iabStubToken, $IAB2_STUB, $minified);
                $minified = str_replace($iabScriptToken, $IAB2_SCRIPT, $minified);
                // The IAB script uses placeholders that need replacing after injection
                $minified = str_replace('[CNCMPID]', (string) $this->cmpId, $minified);
                $minified = str_replace('[CNCMPVERSION]', (string) $this->cmpVersion, $minified);
                $minified = str_replace('[WEB_PATH]', $this->webRoot, $minified);
                file_put_contents($scriptPath, $minified);
            }

            // ── Shopify stores: the Customer Privacy bridge rides in the bundle ──
            // A store installed through the Shopify app loads one tag (the app
            // embed), so the bundle carries public/c/shopify.js itself: one
            // request less, and the bridge always matches the runtime.
            // Hand installs keep the separate /c/shopify.js tag; the bridge runs once either way.
            if ($this->siteEntitlement !== null && $this->siteEntitlement->isShopifySite($siteId)) {
                $bridge = @file_get_contents($this->basePath . '/public/c/shopify.js');
                if (\is_string($bridge) && $bridge !== '') {
                    file_put_contents($scriptPath, self::withShopifyBridge((string) file_get_contents($scriptPath), $bridge));
                }
            }

            // ── Cache-busting version file ────────────────────
            // Pass the full script whitelist (built-in defaults + user
            // entries) so the early blocker skips them pre-consent.
            $this->writeVersionFile($websiteKey, $scriptPath, $cacheDisabled, $this->buildAllowedScripts($site, $websiteKey), $isIab === 1, $gpp, $versionSalt);

            // ── Purge caches ──────────────────────────────────
            // Always, whatever DISABLE_CACHE says. That flag only makes the
            // version hash unique per generation, which keeps the *versioned*
            // URL fresh. The bare sites_data/<key>/script.js is still cached at
            // the edge for up to an hour plus a day of stale-while-revalidate,
            // and the loader's fallback path fetches exactly that URL. Skipping
            // the purge here left Shopify stores on the pre-fix runtime after
            // the 13.01 deploy on 2026-09-13, so rejected shoppers' baskets kept
            // emptying until Cloudflare was purged by hand.
            $this->cachePurge->purgeForSite($websiteKey, $siteDomain);

            $this->logger->info('Script generated', ['site_id' => $siteId, 'key' => $websiteKey]);
            return true;

        } catch (\Throwable $e) {
            $this->logger->error('Script generation failed', [
                'site_id' => $siteId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        } finally {
            // Whatever was written, on every way out of this method.
            $this->handOver($websiteKey);
        }
    }

    /**
     * Regenerate scripts for all active sites of a user.
     */
    public function generateForUser(int $userId): void
    {
        $sites = $this->db->fetchAllAssociative(
            'SELECT id FROM oci_sites WHERE user_id = :uid AND status = :s AND deleted_at IS NULL',
            ['uid' => $userId, 's' => 'active'],
        );

        foreach ($sites as $site) {
            $this->generate((int) $site['id']);
        }
    }

    // ═══════════════════════════════════════════════════════════
    //  DATA LOADING METHODS
    // ═══════════════════════════════════════════════════════════

    private function loadSite(int $siteId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM oci_sites WHERE id = :id',
            ['id' => $siteId],
        );

        return $row !== false ? $row : null;
    }

    /**
     * The bundle of a Shopify store, with the Customer Privacy bridge in
     * front: its listeners must be on the document before the runtime can
     * announce a stored choice, which it may do while the bundle is still
     * running (a page that finished loading before the bundle arrived).
     */
    public static function withShopifyBridge(string $bundle, string $bridge): string
    {
        return rtrim($bridge) . ";\n" . $bundle;
    }

    /**
     * Does this site's script create conzent_id and lastRenewedDate only when
     * the visitor chooses, instead of on the first page view?
     *
     * A switch on our side. It is off unless oci_configuration holds '1' for
     * {@see self::ID_ON_CHOICE_KEY}; the site's own row (scope 'site') wins
     * over the one for all sites (scope 'global', no scope_id). Turning it on
     * or off takes effect when the site's script is generated again. When it
     * cannot be read it is off.
     */
    private function idOnChoice(int $siteId): bool
    {
        return $this->siteSwitch(self::ID_ON_CHOICE_KEY, $siteId);
    }

    /**
     * Whether a US visitor's opt-out decides every consent signal of the
     * site's script, a click on the box and the browser's Global Privacy
     * Control signal alike (US-OPT-OUT-START in conzent.script.js). On by
     * default: Version20261230_001_UsOptOutDefault stores the row
     * `us_opt_out` = `1` for all sites. `0` there turns it off, and a site's
     * own row wins. When it cannot be read it is off.
     */
    public function usOptOut(int $siteId): bool
    {
        return $this->siteSwitch(self::US_OPT_OUT_KEY, $siteId);
    }

    /**
     * Whether the site's script carries the IAB GPP page API. The row `gpp` =
     * `1` with scope `site` turns it on, one site at a time: a row for all
     * sites does nothing. This is the stored choice; what a bundle gets is
     * {@see self::gppServed()}.
     */
    public function gpp(int $siteId): bool
    {
        return $this->siteSwitch(self::GPP_KEY, $siteId, false);
    }

    /**
     * Whether this build carries GPP: the site has it on and its plan carries
     * it. A plan that could not be read carries none.
     *
     * @param array<string, mixed> $planData from {@see self::loadPlanData()}
     */
    private function gppServed(int $siteId, array $planData): bool
    {
        return $this->planCarries($planData, FreePlanRules::GPP) && $this->gpp($siteId);
    }

    /**
     * What decides whether a site's visitors get a GPP string, for the
     * diagnostics page: the stored switch, the plan as a build reads it, the
     * US opt-out, whether the site has a US law or the US banner, and the CMP
     * ids the script answers with. Reads only.
     *
     * @param array<string, mixed> $site oci_sites row
     *
     * @return array{on: bool, plan_allows: bool, us_opt_out: bool, us_law: bool, cmp_ids: list<int>}
     */
    public function gppStatus(int $siteId, array $site): array
    {
        $display = $this->resolveBannerDisplay($siteId, (string) ($site['display_banner_type'] ?? 'gdpr'));
        $usLaw = str_contains($display, 'ccpa');
        foreach (array_keys((array) $this->buildFrameworkRulesMap($siteId)) as $place) {
            $usLaw = $usLaw || $place === 'US' || str_starts_with((string) $place, 'US:');
        }

        return [
            'on' => $this->gpp($siteId),
            'plan_allows' => $this->planCarries($this->loadPlanData((int) ($site['user_id'] ?? 0), $siteId), FreePlanRules::GPP),
            'us_opt_out' => $this->usOptOut($siteId),
            'us_law' => $usLaw,
            'cmp_ids' => array_values(array_filter([$this->cmpId, $this->gppCanadaCmpId()])),
        ];
    }

    /**
     * Turn IAB GPP on or off for one site; true when that changed something.
     * The caller has checked the plan, and generates the script afterwards.
     *
     * GPP passes on the US opt-out, so turning it on turns that on for the
     * site too. What the site's own `us_opt_out` row held is remembered once,
     * and turning GPP off puts it back.
     */
    public function setGpp(int $siteId, bool $on): bool
    {
        $config = new SiteConfigRepository($this->db);
        $wasOn = $config->get($siteId, self::GPP_KEY) === '1';
        $optOut = $config->get($siteId, self::US_OPT_OUT_KEY);

        if ($on) {
            if ($wasOn && $optOut === '1') {
                return false;
            }
            // The opt-out first: GPP is never on without it.
            if ($optOut !== '1') {
                $config->setOnce($siteId, self::GPP_US_OPT_OUT_BEFORE_KEY, (string) $optOut);
                $config->set($siteId, self::US_OPT_OUT_KEY, '1');
            }
            $config->set($siteId, self::GPP_KEY, '1');

            return true;
        }

        $before = $config->get($siteId, self::GPP_US_OPT_OUT_BEFORE_KEY);
        if (!$wasOn && $before === null) {
            return false;
        }

        $config->remove($siteId, [self::GPP_KEY]);
        if ($before === '') {
            $config->remove($siteId, [self::US_OPT_OUT_KEY]);
        } elseif ($before !== null) {
            $config->set($siteId, self::US_OPT_OUT_KEY, $before);
        }
        $config->remove($siteId, [self::GPP_US_OPT_OUT_BEFORE_KEY]);

        return true;
    }

    /**
     * The MSPA signatory id of the site's owner, which GPP's US National
     * section carries: the row `gpp_mspa_id` with scope `site`. A row for all
     * sites does nothing, as each signatory has an id of its own. 0, and so no
     * US National section, for anything but a number that fits the section's
     * 14 bits.
     */
    private function gppMspaId(int $siteId): int
    {
        $value = $this->siteValue(self::GPP_MSPA_ID_KEY, $siteId, false);
        if ($value === null) {
            return 0;
        }
        if (preg_match('/^[1-9]\d{0,4}$/D', $value) !== 1 || (int) $value > 16383) {
            $this->logger->warning('The MSPA id of a site is not valid, its script goes without the US National section', ['site_id' => $siteId]);

            return 0;
        }

        return (int) $value;
    }

    /**
     * The operator's CMP id at IAB Canada, which GPP's Canada section carries;
     * 0, and so no Canada section, without a registration of their own.
     */
    private function gppCanadaCmpId(): int
    {
        if (CanadaRegistration::isRefused()) {
            $this->logger->warning('CMP_ID_CANADA is not a CMP id that can be used, scripts go without the Canada section');
        }

        return CanadaRegistration::cmpId();
    }

    /** A switch in oci_configuration, off without a row: {@see self::siteValue()}. */
    private function siteSwitch(string $key, int $siteId, bool $globalCounts = true): bool
    {
        return $this->siteValue($key, $siteId, $globalCounts) === '1';
    }

    /** A value in oci_configuration: the site's row wins over the global one, where that counts; null without either. */
    private function siteValue(string $key, int $siteId, bool $globalCounts): ?string
    {
        $global = $globalCounts ? "OR (scope = 'global' AND scope_id IS NULL)" : '';

        try {
            $value = $this->db->fetchOne(
                "SELECT config_value FROM oci_configuration
                 WHERE config_key = :key
                   AND ((scope = 'site' AND scope_id = :siteId) {$global})
                 ORDER BY CASE scope WHEN 'site' THEN 0 ELSE 1 END, id
                 LIMIT 1",
                ['key' => $key, 'siteId' => $siteId],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Could not read a script switch', ['key' => $key, 'site_id' => $siteId, 'error' => $e->getMessage()]);

            return null;
        }

        return \is_scalar($value) && $value !== false ? (string) $value : null;
    }

    private function isSiteDisabled(array $site): bool
    {
        // Legacy: status != 1 means disabled
        // OCI: status != 'active' means disabled
        $status = $site['status'] ?? '';
        if ($status === 'active' || $status === '1' || $status === 1) {
            return false;
        }
        return true;
    }

    /**
     * The Meta, Microsoft UET, Microsoft Clarity and Amazon consent values the
     * bundle is built with: the site's stored choice (with the old defaults:
     * Meta and UET on, Clarity and Amazon off) when the plan carries
     * {@see FreePlanRules::AD_PLATFORM_CONSENT}, off otherwise. The stored
     * values are not touched, so an upgrade brings them back.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $planData from {@see self::loadPlanData()}
     *
     * @return array{meta_consent_enabled: int, uet_enabled: int, clarity_enabled: int, amazon_consent_enabled: int}
     */
    private function adPlatformSignals(array $site, array $planData): array
    {
        $allowed = $this->planCarries($planData, FreePlanRules::AD_PLATFORM_CONSENT);
        $defaults = ['meta_consent_enabled' => 1, 'uet_enabled' => 1, 'clarity_enabled' => 0, 'amazon_consent_enabled' => 0];

        $values = [];
        foreach ($defaults as $key => $default) {
            $values[$key] = FreePlanRules::adPlatformConsent((int) ($site[$key] ?? $default), $allowed);
        }

        /** @var array{meta_consent_enabled: int, uet_enabled: int, clarity_enabled: int, amazon_consent_enabled: int} */
        return $values;
    }

    /**
     * Does the plan carry this paid feature? Unlike
     * {@see self::checkFeature()} this fails closed: a plan that could not be
     * read carries none. Unrestricted are an enterprise account and an
     * edition without billing wired (self-hosted).
     *
     * @param array<string, mixed> $planData
     */
    private function planCarries(array $planData, string $feature): bool
    {
        if (!empty($planData['is_enterprise']) || $this->subscriptionService === null || $this->pricingService === null) {
            return true;
        }

        $planKey = $planData['plan_key'] ?? null;

        return \is_string($planKey)
            && $this->pricingService->hasFeature($planKey, $feature);
    }

    /**
     * May the bundle serve the site's custom CSS? Only when the site may
     * remove the branding (same predicate as the save) and, unlike the
     * branding check, only when the plan could be read: a plan lookup that
     * failed serves no custom CSS. Unrestricted are an enterprise account and
     * an edition without billing wired (self-hosted).
     *
     * @param array<string, mixed> $planData from {@see self::loadPlanData()}
     */
    private function customCssAllowed(bool $canRemoveBranding, array $planData): bool
    {
        if (!empty($planData['is_enterprise']) || $this->subscriptionService === null || $this->pricingService === null) {
            return $canRemoveBranding;
        }

        return $canRemoveBranding && \is_string($planData['plan_key'] ?? null);
    }

    /**
     * Should this build stop and leave the published bundle as it is? Only
     * when the plan lookup failed on a site the gates would restrict (not
     * enterprise, billing wired) and a bundle is already published. A site
     * without a bundle yet is built as before. A plan that was read and lacks
     * a key still fails closed in the gates.
     *
     * @param array<string, mixed> $planData from {@see self::loadPlanData()}
     */
    private function keepsLastBundle(array $planData, string $scriptPath): bool
    {
        if (empty($planData['unread']) || !empty($planData['is_enterprise'])) {
            return false;
        }
        if ($this->subscriptionService === null || $this->pricingService === null) {
            return false;
        }

        clearstatcache(true, $scriptPath);

        return is_file($scriptPath) && (int) @filesize($scriptPath) > 0;
    }

    private function loadPlanData(int $userId, int $siteId = 0): array
    {
        $result = [
            'features' => [],
            'is_paid' => false,
            'is_enterprise' => false,
            'max_lang' => 0,
            'is_free' => false,
            // The plan the site resolved to; null when it could not be read.
            'plan_key' => null,
            // True when a lookup threw: the plan is unknown, not free.
            'unread' => false,
        ];

        try {
            // A Shopify-billed site answers from its own Shopify plan only: not
            // the owner's Stripe plan, not enterprise, and never a view limit.
            $isShopifySite = $siteId > 0
                && $this->siteEntitlement !== null
                && $this->siteEntitlement->isShopifySite($siteId);

            // Enterprise check
            $isEnterprise = $isShopifySite ? false : $this->db->fetchOne(
                'SELECT is_enterprise FROM oci_users WHERE id = :uid',
                ['uid' => $userId],
            );
            if ($isEnterprise !== false && (int) $isEnterprise > 0) {
                $result['is_enterprise'] = true;
                $result['is_paid'] = true;
            }

            // Use new pricing system (PricingService + SubscriptionService)
            if ($this->subscriptionService !== null && $this->pricingService !== null) {
                $planKey = $isShopifySite
                    ? $this->siteEntitlement->planKeyForSite($siteId, $userId)
                    : $this->subscriptionService->getPlanKey($userId);

                // No live subscription is the free plan, never an empty
                // bundle: the banner and the consent signals never stop at a
                // cancellation, a failed payment or an expired trial. Which
                // domains may be active is decided where sites are created
                // and when an account falls back, not here.
                if ($planKey === null && !$result['is_enterprise']) {
                    $planKey = PricingService::FREE_PLAN;
                    $result['is_free'] = true;
                }

                if ($planKey !== null) {
                    $result['plan_key'] = $planKey;
                    $result['is_paid'] = $planKey !== PricingService::FREE_PLAN;
                    $result['max_lang'] = $this->pricingService->getLimit($planKey, 'max_languages');

                    // Convert feature keys to the array format that checkFeature() expects
                    $featureKeys = $this->pricingService->getFeatureKeys($planKey);
                    $result['features'] = array_map(
                        static fn(string $key): array => ['feature_key' => $key],
                        $featureKeys,
                    );
                } elseif ($result['is_enterprise']) {
                    // Enterprise: all features unlocked
                    $result['features'] = [];
                }

                return $result;
            }

            // Fallback: legacy tables (oci_*_legacy)
            // This path is used only during migration or in self-hosted editions
            $result['features'] = [];

        } catch (\Throwable $e) {
            $result['unread'] = true;
            $this->logger->warning('Plan data load failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    private function loadPublisherCountry(int $userId): string
    {
        try {
            $country = $this->db->fetchOne(
                'SELECT country_code FROM oci_user_companies WHERE user_id = :uid LIMIT 1',
                ['uid' => $userId],
            );
            if ($country !== false && $country !== '' && $country !== null) {
                return (string) $country;
            }
        } catch (\Throwable) {
        }

        return 'AA';
    }

    private function loadDefaultSiteLang(int $siteId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT sl.language_id AS lang_id, l.lang_code FROM oci_site_languages sl INNER JOIN oci_languages l ON l.id = sl.language_id WHERE sl.site_id = :sid AND sl.is_default = 1 LIMIT 1',
            ['sid' => $siteId],
        );

        if ($row !== false) {
            return $row;
        }

        // Fallback: first language
        $fallback = $this->db->fetchAssociative(
            'SELECT sl.language_id AS lang_id, l.lang_code FROM oci_site_languages sl INNER JOIN oci_languages l ON l.id = sl.language_id WHERE sl.site_id = :sid LIMIT 1',
            ['sid' => $siteId],
        );

        return $fallback !== false ? $fallback : null;
    }

    private function loadDefaultUserLang(int $userId): ?array
    {
        // In legacy: $userSite->defaultUserLang() — gets the user's default lang from their first site
        try {
            $siteId = $this->db->fetchOne(
                "SELECT id FROM oci_sites WHERE user_id = :uid AND status = 'active' AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
                ['uid' => $userId],
            );
            if ($siteId !== false) {
                return $this->loadDefaultSiteLang((int) $siteId);
            }
        } catch (\Throwable) {
            // ignore
        }

        return ['lang_code' => 'en', 'id' => 1, 'lang_id' => 1];
    }

    /**
     * @param int $servedCap the free plan's language allowance: only that
     *                       many of the site's languages are served, default
     *                       first, and the rest stay stored. 0 = no cut.
     */
    private function loadAllLanguages(int $siteId, int $maxLang, int $includeAllLang, array $planFeatures, int $servedCap = 0): array
    {
        $allLangsList = $this->db->fetchAllAssociative(
            'SELECT * FROM oci_languages ORDER BY lang_name ASC',
        );

        $siteLangs = $this->db->fetchAllAssociative(
            'SELECT l.*, sl.is_default FROM oci_site_languages sl INNER JOIN oci_languages l ON l.id = sl.language_id WHERE sl.site_id = :sid ORDER BY sl.is_default DESC, l.lang_name ASC',
            ['sid' => $siteId],
        );

        if ($servedCap > 0 && $siteLangs !== []) {
            $served = array_map(
                static fn (array $l): string => (string) $l['lang_code'],
                FreePlanRules::servedLanguages($siteLangs, $servedCap),
            );

            return array_values(array_filter(
                $allLangsList,
                static fn (array $lg): bool => \in_array($lg['lang_code'], $served, true),
            ));
        }

        $siteLangCodes = array_map(static fn(array $l) => $l['lang_code'], $siteLangs);

        if ($maxLang > 0 || !$includeAllLang) {
            // Filter all langs to only include site langs and default
            $filtered = [];
            foreach ($allLangsList as $lg) {
                if (($lg['is_default'] ?? 0) == 1 || \in_array($lg['lang_code'], $siteLangCodes, true)) {
                    $filtered[] = $lg;
                }
            }
            return $filtered;
        }

        // Include all languages
        return $allLangsList;
    }

    private function loadBlockProviders(int $siteId, int $userId): array
    {
        $providers = [];

        try {
            // Default block providers
            $defaults = $this->db->fetchAllAssociative(
                'SELECT provider_url, default_action, default_category FROM oci_block_providers',
            );
            foreach ($defaults as $row) {
                if (($row['provider_url'] ?? '') !== '') {
                    // The runtime blocker only acts on providers with a non-empty
                    // category match, so an empty list would never block anything.
                    $providers[] = [
                        'url' => $row['provider_url'],
                        'categories' => [!empty($row['default_category']) ? $row['default_category'] : 'marketing'],
                    ];
                }
            }

            // Site-specific block providers
            $siteProviders = $this->db->fetchAllAssociative(
                'SELECT bp.provider_url, bp.default_category FROM oci_site_block_providers sbp
                 INNER JOIN oci_block_providers bp ON bp.id = sbp.provider_id
                 WHERE sbp.site_id = :sid AND sbp.enabled = 1',
                ['sid' => $siteId],
            );
            foreach ($siteProviders as $row) {
                if (($row['provider_url'] ?? '') !== '') {
                    $providers[] = [
                        'url' => $row['provider_url'],
                        'categories' => [!empty($row['default_category']) ? $row['default_category'] : 'marketing'],
                    ];
                }
            }
        } catch (\Throwable) {
        }

        return $providers;
    }

    /**
     * Load cookie-name patterns for the document.cookie interceptor.
     * Returns [{p: "regex", c: "category"}, ...] for the JS early blocker.
     */
    private function loadBlockedCookiePatterns(): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT cookie_pattern, category FROM oci_blocked_cookie_names WHERE enabled = 1',
            );

            $patterns = [];
            foreach ($rows as $row) {
                if (($row['cookie_pattern'] ?? '') !== '') {
                    $patterns[] = [
                        'p' => $row['cookie_pattern'],
                        'c' => $row['category'] ?? 'marketing',
                    ];
                }
            }

            return $patterns;
        } catch (\Throwable) {
            // Table may not exist yet — return hardcoded defaults
            return [
                ['p' => '^(_fbp|_fbc|fr)$', 'c' => 'marketing'],
                ['p' => '^(_gcl_au|_gcl_aw|_gcl_dc|_gcl_gb|_gcl_gs|_gcl_ha|_gcl_gf)$', 'c' => 'marketing'],
                ['p' => '^(_ga|_ga_|_gid|_gat|__utm)', 'c' => 'analytics'],
                ['p' => '^(_tt_|_ttp)$', 'c' => 'marketing'],
                ['p' => '^(_uet|_uetsid|_uetvid|MUID)$', 'c' => 'marketing'],
                ['p' => '^(_clck|_clsk)$', 'c' => 'analytics'],
                ['p' => '^(_scid|_sctr|sc_at)$', 'c' => 'marketing'],
                ['p' => '^(_pin_unauth|_pinterest_)$', 'c' => 'marketing'],
                ['p' => '^(_rdt_uuid|_rdt_cid)$', 'c' => 'marketing'],
                ['p' => '^(IDE|test_cookie|DSID)$', 'c' => 'marketing'],
                ['p' => '^(_hjid|_hjSession)', 'c' => 'analytics'],
                ['p' => '^(mp_|amplitude_id)', 'c' => 'analytics'],
                ['p' => '^(ajs_anonymous_id|ajs_user_id)', 'c' => 'analytics'],
                ['p' => '^(_li_ss|li_sugr|bcookie|lidc|UserMatchHistory)$', 'c' => 'marketing'],
                ['p' => '^(muc_ads|personalization_id|guest_id)$', 'c' => 'marketing'],
                ['p' => '^(cto_bundle|cto_bidid|cto_lwid)$', 'c' => 'marketing'],
                ['p' => '^(t_gid|t_pt_gid|taboola_)', 'c' => 'marketing'],
                ['p' => '^(__hs|hubspotutk|__hstc|__hssc|__hssrc)', 'c' => 'marketing'],
            ];
        }
    }

    /**
     * Build the country→framework rules map for embedding in script.js.
     *
     * Returns a compact map that the client-side script uses to determine
     * blocking, consent model, and required buttons per visitor country.
     * Falls back to empty object if framework services are unavailable.
     *
     * @return array<string, mixed>
     */
    /**
     * Derive banner display type from selected frameworks, falling back to the DB column.
     */
    private function resolveBannerDisplay(int $siteId, string $fallback): string
    {
        try {
            $fwIds = $this->frameworkRepo->getFrameworksForSite($siteId);
            if ($fwIds === []) {
                return $fallback;
            }

            $hasGdpr = \in_array('gdpr', $fwIds, true) || \in_array('eprivacy_directive', $fwIds, true);
            $hasCcpa = \in_array('ccpa_cpra', $fwIds, true);

            if ($hasGdpr && $hasCcpa) {
                return 'gdpr_ccpa';
            }
            if ($hasCcpa) {
                return 'ccpa';
            }

            return 'gdpr';
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /**
     * The visitor's location is looked up whenever the script has to choose by
     * country: a GDPR and CCPA site (GDPR for the EU, EEA and UK, CCPA for
     * everyone else), a TCF site, or any geo target other than "all".
     *
     * The script's _loadLocation() skips the lookup while currentTarget is
     * "all", so when the lookup is wanted with geo target "all" the
     * placeholder is left empty; the country the lookup returns fills it.
     *
     * @return array{geoTarget: string, loadLocation: string}
     */
    private static function geoPlaceholders(string $geoTarget, string $bannerDisplay, int $isIab): array
    {
        if ($geoTarget !== 'all') {
            return ['geoTarget' => $geoTarget, 'loadLocation' => 'await _loadLocation();'];
        }

        if ($bannerDisplay === 'gdpr_ccpa' || $isIab === 1) {
            return ['geoTarget' => '', 'loadLocation' => 'await _loadLocation();'];
        }

        return ['geoTarget' => 'all', 'loadLocation' => ''];
    }

    private function buildFrameworkRulesMap(int $siteId): array|object
    {
        try {
            $frameworkIds = $this->frameworkRepo->getFrameworksForSite($siteId);

            if ($frameworkIds === []) {
                return new \stdClass();
            }

            return $this->frameworkService->getCountryToFrameworkMap($frameworkIds);
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to build framework rules map', [
                'site_id' => $siteId,
                'error' => $e->getMessage(),
            ]);

            return new \stdClass();
        }
    }

    private function loadAssociatedDomains(int $siteId, int $userId): array
    {
        try {
            return $this->db->fetchAllAssociative(
                'SELECT domain, privacy_policy_url AS privacy_policy FROM oci_associated_sites WHERE site_id = :sid',
                ['sid' => $siteId],
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function loadBanners(int $siteId, string $bannerDisplay): array
    {
        $baseSql = 'SELECT sb.*, bt.cookie_laws AS consent_type, bt.id AS template_id
                FROM oci_site_banners sb
                LEFT JOIN oci_banner_templates bt ON bt.id = sb.banner_template_id
                WHERE sb.site_id = :siteId';

        $params = ['siteId' => $siteId];

        // cookie_laws may be stored as JSON (e.g. {"gdpr":1,"ccpa":0}) or plain string
        $sql = $baseSql;
        if ($bannerDisplay === 'gdpr') {
            $sql .= " AND (bt.cookie_laws IS NULL OR bt.cookie_laws LIKE '%\"gdpr\":1%' OR bt.cookie_laws = 'gdpr')";
        } elseif ($bannerDisplay === 'ccpa') {
            $sql .= " AND (bt.cookie_laws LIKE '%\"ccpa\":1%' OR bt.cookie_laws = 'ccpa')";
        }

        $banners = $this->db->fetchAllAssociative($sql, $params);

        // Fallback: if no template matches the framework filter, load any banner
        // assigned to the site. Override consent_type to match the target display
        // so the correct layout is used even with a mismatched template.
        $isFallback = false;
        if ($banners === [] && $sql !== $baseSql) {
            $banners = $this->db->fetchAllAssociative($baseSql, $params);
            $isFallback = true;
        }

        // Normalize consent_type from JSON to simple string
        foreach ($banners as &$b) {
            if ($isFallback) {
                // Force consent_type to target display type for mismatched templates
                $b['consent_type'] = $bannerDisplay === 'gdpr_ccpa' ? 'gdpr' : $bannerDisplay;
            } else {
                $b['consent_type'] = $this->normalizeCookieLaws($b['consent_type'] ?? '', $bannerDisplay);
            }
        }
        unset($b);

        return $banners;
    }

    /**
     * Convert cookie_laws from JSON format ({"gdpr":1,"ccpa":0}) to simple string ('gdpr'/'ccpa').
     */
    private function normalizeCookieLaws(string $raw, string $fallback): string
    {
        if ($raw === '' || $raw === null) {
            return $fallback === 'gdpr_ccpa' ? 'gdpr' : $fallback;
        }

        // Already a simple string
        if (\in_array($raw, ['gdpr', 'ccpa', 'gdpr_ccpa'], true)) {
            return $raw;
        }

        // JSON format: {"gdpr":1,"ccpa":0}
        $decoded = json_decode($raw, true);
        if (\is_array($decoded)) {
            $hasGdpr = !empty($decoded['gdpr']);
            $hasCcpa = !empty($decoded['ccpa']);

            if ($hasGdpr && $hasCcpa) {
                return 'gdpr_ccpa';
            }
            if ($hasGdpr) {
                return 'gdpr';
            }
            if ($hasCcpa) {
                return 'ccpa';
            }
        }

        return $fallback === 'gdpr_ccpa' ? 'gdpr' : $fallback;
    }

    /**
     * Normalise flat OCI layout_setting into nested structure expected by config builder.
     *
     * Flat format (from BannerUpdateHandler):
     *   {"banner_type":"banner","position":"bottom","preference_display":"center","category_on_first_layer":false,...}
     *
     * Nested format (expected by config builder):
     *   {"cookie_notice":{"display_mode":"banner","position":"bottom"},"preference":{"display_mode":"center"},...}
     */
    private function normaliseLayoutSetting(array $layout): array
    {
        // Already nested? Return as-is.
        if (isset($layout['cookie_notice']) || isset($layout['preference'])) {
            return $layout;
        }

        if ($layout === []) {
            return $layout;
        }

        // Map flat → nested
        $cookieNotice = [];
        $preference = [];
        $optOutCenter = [];
        $notice = [];

        // Banner display mode: "box", "banner", "popup"
        if (isset($layout['banner_type'])) {
            $cookieNotice['display_mode'] = $layout['banner_type'];
        }

        // Banner position: "bottom", "top", "bottom_left", "bottom_right", "top_left", "top_right", "center"
        if (isset($layout['position'])) {
            $cookieNotice['position'] = $layout['position'];
        }

        // Preference center display mode
        if (isset($layout['preference_display'])) {
            $preference['display_mode'] = $layout['preference_display'];
        }
        if (isset($layout['preference_position'])) {
            $preference['position'] = $layout['preference_position'];
        }

        // Opt-out center (CCPA)
        if (isset($layout['optout_display'])) {
            $optOutCenter['display_mode'] = $layout['optout_display'];
        }
        if (isset($layout['optout_position'])) {
            $optOutCenter['position'] = $layout['optout_position'];
        }

        // Show categories on first layer
        if (!empty($layout['category_on_first_layer'])) {
            $notice['category_on_first_layer'] = 1;
        }

        return [
            'cookie_notice' => $cookieNotice,
            'preference' => $preference,
            'opt_out_center' => $optOutCenter,
            'notice' => $notice,
        ];
    }

    /**
     * Normalise flat OCI content_setting into nested structure expected by buildGdprNotice/buildCcpaNotice.
     *
     * Flat format (from BannerUpdateHandler):
     *   {"accept_all_button": true, "reject_all_button": true, "floating_button": true, ...}
     *
     * Nested format (expected by builder):
     *   {"gdpr": {"cookie_notice": {"accept_all_button": "1", ...}, "preference_center": {...}, ...}}
     */
    private function normaliseContentSetting(array $content, string $cookieLaws): array
    {
        // If empty, return as-is (builders handle defaults).
        if ($content === []) {
            return $content;
        }

        // Nested, wrapped in gdpr/ccpa, or a mix of those with flat keys.
        //
        // This used to return anything with a gdpr or ccpa key as it was,
        // taking the wrapper for the whole story. Applying a settings template
        // over content the banner page saved flat leaves exactly such a mix:
        // the template's gdpr wrapper beside the page's flat disable_branding,
        // custom_logo and revisit_custom_icon, so the banner showed Conzent
        // branding, no logo and the default revisit icon while the banner page
        // showed the settings correctly. Every law the banner shows now gets
        // its sections resolved the way the page resolves them, from any shape.
        if (BannerContent::isNested($content)) {
            $laws = match ($cookieLaws) {
                'ccpa' => ['ccpa'],
                'gdpr_ccpa' => ['gdpr', 'ccpa'],
                default => ['gdpr'],
            };
            $resolved = [];
            foreach ($laws as $law) {
                $resolved[$law] = BannerContent::sectionsFor($content, $law);
            }

            return $resolved;
        }

        // Map flat keys → nested structure
        $cookieNotice = [];
        $preferenceCenter = [];
        $cookieList = [];
        $revisitConsentButton = [];

        // cookie_policy_link (frontend toggle) → cookie_policy_label (legacy key used by builder)
        if (isset($content['cookie_policy_link'])) {
            $content['cookie_policy_label'] = $content['cookie_policy_link'];
            unset($content['cookie_policy_link']);
        }

        $noticeKeys = [
            'accept_all_button', 'reject_all_button', 'customize_button',
            'close_button', 'cookie_policy_label', 'disable_branding', 'custom_logo',
        ];
        $buttonOrderKeys = ['accept_all', 'reject_all', 'customize'];

        foreach ($noticeKeys as $key) {
            if (isset($content[$key]) && $content[$key]) {
                $cookieNotice[$key] = \is_bool($content[$key]) ? '1' : $content[$key];
            }
        }

        // Button ordering
        if (isset($content['button_order']) && \is_array($content['button_order'])) {
            $cookieNotice['button_order'] = $content['button_order'];
        } else {
            $cookieNotice['button_order'] = [
                'accept_all' => $content['accept_all_order'] ?? 'right',
                'reject_all' => $content['reject_all_order'] ?? 'center',
                'customize' => $content['customize_order'] ?? 'left',
            ];
        }

        // Preference center
        if (!empty($content['show_google_privacy_policy'])) {
            $preferenceCenter['show_google_privacy_policy'] = '1';
        }

        // Cookie list
        if (!empty($content['show_cookie_on_banner'])) {
            $cookieList['show_cookie_on_banner'] = '1';
        }

        // Revisit consent button
        if (!empty($content['floating_button'])) {
            $revisitConsentButton['floating_button'] = '1';
        }
        $revisitConsentButton['button_position'] = $content['button_position'] ?? 'left';
        if (isset($content['revisit_custom_icon'])) {
            $revisitConsentButton['custom_icon'] = $content['revisit_custom_icon'];
        }

        // Respect GPC
        if (!empty($content['respect_global_privacy_control'])) {
            $preferenceCenter['respect_global_privacy_control'] = '1';
        }

        $nested = [
            'cookie_notice' => $cookieNotice,
            'preference_center' => $preferenceCenter,
            'cookie_list' => $cookieList,
            'revisit_consent_button' => $revisitConsentButton,
        ];

        if ($cookieLaws === 'ccpa') {
            return ['ccpa' => $nested];
        }

        $result = ['gdpr' => $nested];

        if ($cookieLaws === 'gdpr_ccpa') {
            $result['ccpa'] = $nested;
        }

        return $result;
    }

    /**
     * The generator's default palette. Lives in BannerColors so the banner
     * page shows the same colors the banner is filled with.
     */
    private static function defaultColorPalette(): array
    {
        return BannerColors::palette();
    }

    /**
     * Stored colors in the nested section shape buildNoticeConfig() reads.
     * The banner page saves them flat (element → theme → field); imported v1
     * banners store them nested already.
     *
     * Colours come out of here into style attributes and the stylesheet,
     * unescaped, so every stored value passes ColorValue on the way,
     * whatever was saved and by which path.
     */
    private function normaliseColorSetting(array $colors): array
    {
        $sections = array_unique(array_column(BannerColors::ELEMENTS, 0));
        if (array_intersect(array_keys($colors), $sections) !== []) {
            return ColorValue::sanitizeTree($colors);
        }

        $nested = BannerColors::nest($colors);

        return $nested !== [] ? ColorValue::sanitizeTree($nested) : self::defaultColorPalette();
    }

    private function loadBannerCategories(): array
    {
        try {
            return $this->db->fetchAllAssociative(
                'SELECT id, slug FROM oci_cookie_categories WHERE is_active = 1 ORDER BY sort_order ASC',
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function loadUserCookieCategories(int $userId, int $siteId, int $langId): array
    {
        try {
            return $this->db->fetchAllAssociative(
                'SELECT cc.id, cc.slug, cc.default_consent,
                        COALESCE(scct.name, cct.name, cc.slug) AS name,
                        COALESCE(scct.description, cct.description, \'\') AS description
                 FROM oci_site_cookie_categories scc
                 INNER JOIN oci_cookie_categories cc ON cc.id = scc.category_id
                 LEFT JOIN oci_site_cookie_category_translations scct ON scct.site_cookie_category_id = scc.id AND scct.language_id = :langId
                 LEFT JOIN oci_cookie_category_translations cct ON cct.category_id = cc.id AND cct.language_id = :langId2
                 WHERE scc.site_id = :sid
                 ORDER BY cc.sort_order ASC',
                ['sid' => $siteId, 'langId' => $langId, 'langId2' => $langId],
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function loadDefaultCookieCategories(int $langId): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT c.id, c.slug, c.default_consent, ct.name, ct.description
                 FROM oci_cookie_categories c
                 INNER JOIN oci_cookie_category_translations ct ON c.id = ct.category_id
                 WHERE c.is_active = 1 AND ct.language_id = :langId
                 ORDER BY c.sort_order ASC',
                ['langId' => $langId],
            );

            if (!empty($rows)) {
                return $rows;
            }

            // Fallback to English (language_id = 1)
            return $this->db->fetchAllAssociative(
                'SELECT c.id, c.slug, c.default_consent, ct.name, ct.description
                 FROM oci_cookie_categories c
                 INNER JOIN oci_cookie_category_translations ct ON c.id = ct.category_id
                 WHERE c.is_active = 1 AND ct.language_id = 1
                 ORDER BY c.sort_order ASC',
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The texts the customer saved for ONE banner, in one language.
     *
     * A site with two laws has two banners, and both templates have fields
     * with the same key (message, cookie_policy_label, ...). The caller indexes
     * these rows by key, so loading the whole site's rows let the other
     * banner's text win. A field of the banner's own template sorts last and so
     * takes precedence over a same-named field of the other template stored on
     * the same banner (the policy link is written under both).
     */
    private function loadUserBannerContent(int $siteId, int $langId, int $bannerId): array
    {
        try {
            return $this->db->fetchAllAssociative(
                'SELECT sbft.*, bf.field_key AS field_name, sbft.value AS u_field_value
                 FROM oci_site_banner_field_translations sbft
                 INNER JOIN oci_banner_fields bf ON bf.id = sbft.field_id
                 INNER JOIN oci_banner_field_categories bfc ON bfc.id = bf.field_category_id
                 INNER JOIN oci_site_banners sb ON sb.id = sbft.site_banner_id
                 WHERE sb.site_id = :siteId AND sbft.language_id = :langId
                   AND sb.id = :bannerId
                 ORDER BY (bfc.template_id = sb.banner_template_id) ASC, bf.sort_order ASC',
                ['siteId' => $siteId, 'langId' => $langId, 'bannerId' => $bannerId],
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function loadDefaultBannerContent(int $langId, string $cookieLaws): array
    {
        try {
            // Determine which template to load fields for
            $templateId = $cookieLaws === 'ccpa' ? 2 : 1;

            return $this->db->fetchAllAssociative(
                'SELECT bf.id, bf.field_key AS field_name, bfc.id AS category_id,
                        bfc.category_key,
                        COALESCE(bft.label, bf.default_value, \'\') AS trans_value
                 FROM oci_banner_fields bf
                 INNER JOIN oci_banner_field_categories bfc ON bfc.id = bf.field_category_id
                 LEFT JOIN oci_banner_field_translations bft ON bft.field_id = bf.id AND bft.language_id = :langId
                 WHERE bfc.template_id = :templateId
                 ORDER BY bfc.sort_order ASC, bf.sort_order ASC',
                ['langId' => $langId, 'templateId' => $templateId],
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function loadSiteCookies(int $userId, int $siteId, int $langId): array
    {
        try {
            return $this->db->fetchAllAssociative(
                'SELECT sc.id, sc.cookie_name, sc.cookie_domain, sc.category_id,
                        sc.default_duration AS duration,
                        COALESCE(sct.description, \'\') AS description
                 FROM oci_site_cookies sc
                 LEFT JOIN oci_site_cookie_translations sct ON sc.id = sct.site_cookie_id AND sct.language_id = :langId
                 WHERE sc.site_id = :sid AND sc.cookie_name <> \'\'
                 ORDER BY sc.cookie_name ASC',
                ['sid' => $siteId, 'langId' => $langId],
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function loadBeacons(int $siteId): array
    {
        try {
            return $this->db->fetchAllAssociative(
                "SELECT id AS category_id, beacon_url AS url FROM oci_beacons WHERE site_id = :sid AND beacon_url <> ''",
                ['sid' => $siteId],
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function loadConsentBannerSetting(int $bannerId, string $optionName): array
    {
        try {
            // Try OCI site_banner_settings table
            $row = $this->db->fetchAssociative(
                'SELECT setting_value AS option_value FROM oci_site_banner_settings WHERE site_banner_id = :bid AND setting_key = :oname LIMIT 1',
                ['bid' => $bannerId, 'oname' => $optionName],
            );
            return $row !== false ? $row : ['option_value' => '{}'];
        } catch (\Throwable) {
            return ['option_value' => '{}'];
        }
    }

    // ═══════════════════════════════════════════════════════════
    //  BUILDER METHODS
    // ═══════════════════════════════════════════════════════════

    private function buildGdprNotice(
        array &$notice,
        array &$preferenceCenter,
        array &$revisitConsentButton,
        array &$alttextBlockedContent,
        array $contentSetting,
        array $colorSetting,
        string $themeMode,
        array $planFeatures,
        bool $canRemoveBranding,
        string $siteLogo,
        string $iconLogo,
        string $siteDomain,
        string &$showMoreText,
        string &$showLessText,
        int &$showCookieOnBanner,
        string &$googlePrivacyPolicy,
        string &$disableBranding,
        string &$revisitButtonHtml,
        string &$noticeCustomLogo,
        string &$revisitCustomIcon,
        int $categoryOnFirstLayer,
    ): void {
        $gdpr = $contentSetting['gdpr'] ?? [];
        $siteUrl = 'https://' . $siteDomain;

        $acceptButtonStatus = isset($gdpr['cookie_notice']['accept_all_button']) ? 1 : 0;
        $closeButtonStatus = isset($gdpr['cookie_notice']['close_button']) ? 1 : 0;
        if (!$this->checkFeature('banner_close_button', $planFeatures)) {
            $closeButtonStatus = 1;
        }
        $rejectButtonStatus = isset($gdpr['cookie_notice']['reject_all_button']) ? 1 : 0;
        $customizeButtonStatus = isset($gdpr['cookie_notice']['customize_button']) ? 1 : 0;

        $acceptButtonOrder = $gdpr['cookie_notice']['button_order']['accept_all'] ?? 'right';
        $rejectButtonOrder = $gdpr['cookie_notice']['button_order']['reject_all'] ?? 'center';
        $customizeButtonOrder = $gdpr['cookie_notice']['button_order']['customize'] ?? 'left';

        $showCookieOnBanner = isset($gdpr['cookie_list']['show_cookie_on_banner']) ? 1 : 0;
        $showGooglePrivacyPolicy = isset($gdpr['preference_center']['show_google_privacy_policy']) ? 1 : 0;

        if ($showGooglePrivacyPolicy) {
            $googlePrivacyPolicy = '[conzent_preference_center_google_privacy_message]<a href="[conzent_preference_center_google_privacy_url]" rel="nofollow" target="_blank">[conzent_preference_center_google_privacy_label]</a>';
        }

        $showMoreButton = '[conzent_preference_center_show_more_button]';
        $showLessButton = '[conzent_preference_center_show_less_button]';

        // Buttons
        $cn = $colorSetting['cookie_notice'][$themeMode] ?? [];
        $acceptButton = $this->buildButton($acceptButtonStatus, '[conzent_cookie_notice_accept_all_button]', 'cookieAccept', 'button', $cn['accept_all_button'] ?? []);
        $closeButton = $this->buildButton($closeButtonStatus, '[conzent_close_button]', 'closeIcon', 'link', []);
        $rejectButton = $this->buildButton($rejectButtonStatus, '[conzent_cookie_notice_reject_all_button]', 'cookieReject', 'button', $cn['reject_all_button'] ?? []);
        $customizeButton = $this->buildButton($customizeButtonStatus, '[conzent_cookie_notice_customize_button]', 'cookieSettings', 'button', $cn['customize_button'] ?? []);

        // Button ordering
        $notice['buttons'] = $this->orderButtons(
            $acceptButton, $rejectButton, $customizeButton,
            $acceptButtonOrder, $rejectButtonOrder, $customizeButtonOrder,
            $planFeatures,
        );
        $notice['buttons']['close_button'] = $closeButton;

        // Cookie policy
        $cookiePolicyStatus = isset($gdpr['cookie_notice']['cookie_policy_label']) ? 1 : 0;
        $notice['cookie_policy'] = [
            'status' => $cookiePolicyStatus,
            'label' => '[conzent_cookie_notice_cookie_policy_label]',
            'link' => '[conzent_cookie_notice_cookie_policy_url]',
        ];

        // Logos
        // Both links end up in <img src='…'> in the runtime; see BannerImageUrl.
        // The own logo and icon are on the plan that may remove the branding;
        // a link stored before a downgrade stays stored but is not served.
        $noticeCustomLogo = $canRemoveBranding ? BannerImageUrl::sanitize($gdpr['cookie_notice']['custom_logo'] ?? '') : '';
        $revisitCustomIcon = $canRemoveBranding ? BannerImageUrl::sanitize($gdpr['revisit_consent_button']['custom_icon'] ?? '') : '';

        if ($noticeCustomLogo === '' && $canRemoveBranding && $siteLogo !== '') {
            $noticeCustomLogo = $this->webRoot . 'files/' . $siteLogo;
        }
        if ($revisitCustomIcon === '' && $canRemoveBranding && $iconLogo !== '') {
            $revisitCustomIcon = $this->webRoot . 'files/' . $iconLogo;
        }

        $notice['custom_logo'] = $noticeCustomLogo;

        // Branding
        $brandingHtml = $this->brandingLine();
        if (isset($gdpr['cookie_notice']['disable_branding']) && $canRemoveBranding) {
            $brandingHtml = '';
        }
        $notice['branding'] = $brandingHtml;
        $disableBranding = $brandingHtml;

        // Banner style
        $notice['banner'] = [
            'style' => [
                'background' => $cn['banner']['background'] ?? '',
                'border' => $cn['banner']['border'] ?? '',
                'title' => $cn['banner']['title'] ?? '',
                'message' => $cn['banner']['message'] ?? '',
            ],
        ];

        // Preference center
        $pc = $colorSetting['preference_center'][$themeMode] ?? [];
        $preferenceCenter['buttons'] = [
            'reject_button' => $rejectButton,
            'save_preferences' => $this->buildButton(1, '[conzent_preference_center_save_preferences]', 'cookieSavePreferences', 'button', $pc['save_preference_button'] ?? []),
            'accept_button' => $acceptButton,
        ];

        $preferenceCenter['toggle_switch'] = [
            'style' => [
                'enabled_state' => $pc['toggle_switch']['enabled_state'] ?? '',
                'disabled_state' => $pc['toggle_switch']['style']['disabled_state'] ?? $pc['toggle_switch']['disabled_state'] ?? '',
            ],
        ];

        $showMoreText = '<span id="cookieOptShowMore">' . $showMoreButton . '</span>';
        $showLessText = '<span id="cookieOptShowLess">' . $showLessButton . '</span>';

        // Revisit button
        $revisitConsentButton = [
            'style' => ['background' => $colorSetting['revisit_consent_button'][$themeMode]['floating_button']['background'] ?? ''],
        ];

        $alttextBlockedContent = [
            'style' => [
                'background' => $colorSetting['alttext_blocked_content'][$themeMode]['button']['background'] ?? '',
                'border' => $colorSetting['alttext_blocked_content'][$themeMode]['button']['border'] ?? '',
                'text' => $colorSetting['alttext_blocked_content'][$themeMode]['button']['text'] ?? '',
            ],
        ];

        $revisitButtonPosition = $gdpr['revisit_consent_button']['button_position'] ?? 'left';
        $revisitButtonStatus = isset($gdpr['revisit_consent_button']['floating_button']) ? 1 : 0;

        $revisitButtonHtml = '';
        if ($revisitButtonStatus) {
            $styles = [];
            // Offset support — override default CSS positioning
            $offsetBottom = $gdpr['revisit_consent_button']['offset_bottom'] ?? '';
            $offsetSide = $gdpr['revisit_consent_button']['offset_side'] ?? '';
            if ($offsetBottom !== '') {
                $styles[] = 'bottom:' . ((int) $offsetBottom) . 'px';
            }
            if ($offsetSide !== '') {
                $sideProperty = $revisitButtonPosition === 'right' ? 'right' : 'left';
                $styles[] = $sideProperty . ':' . ((int) $offsetSide) . 'px';
            }
            if (($revisitConsentButton['style']['background'] ?? '') !== '') {
                $styles[] = 'background-color:' . $revisitConsentButton['style']['background'];
            }
            $revisitStyle = !empty($styles) ? ' style="' . implode(';', $styles) . '"' : '';
            $revisitButtonHtml = '<div class="cnz-btn-revisit-wrapper cnz-revisit-hide conzent-revisit-bottom-' . $revisitButtonPosition . '"' . $revisitStyle . ' data-tooltip="[conzent_revisit_consent_button_text_on_hover]"> <span class="conzent-revisit" id="revisitBtn" role="button" tabindex="0" title="[conzent_revisit_consent_button_text_on_hover]" aria-label="[conzent_revisit_consent_button_text_on_hover]">[conzent_revisit_icon]</span> </div>';
        }
    }

    private function buildCcpaNotice(
        array &$notice,
        array &$optOutCenter,
        array &$revisitConsentButton,
        array &$alttextBlockedContent,
        array $contentSetting,
        array $colorSetting,
        string $themeMode,
        array $planFeatures,
        bool $canRemoveBranding,
        string $siteLogo,
        string $iconLogo,
        string $siteDomain,
        string &$showMoreText,
        string &$showLessText,
        int &$showCookieOnBanner,
        int &$showRespectGpc,
        string &$globalPrivacyPolicy,
        string &$doNotSellCheckbox,
        string &$disableBranding,
        string &$revisitButtonHtml,
        string &$noticeCustomLogo,
        string &$revisitCustomIcon,
    ): void {
        $ccpa = $contentSetting['ccpa'] ?? [];
        $siteUrl = 'https://' . $siteDomain;
        $cn = $colorSetting['cookie_notice'][$themeMode] ?? [];

        $optOutCenter['show_respect_gpc'] = isset($ccpa['opt_out_center']['respect_global_privacy_control']) ? 1 : 0;
        $showRespectGpc = $optOutCenter['show_respect_gpc'];
        $globalPrivacyPolicy = $showRespectGpc
            ? '<div class="gpc-notice"><p>We respect the <a href="https://globalprivacycontrol.org/" target="_blank" rel="noopener noreferrer">Global Privacy Control</a> (GPC) signal. If your browser sends a GPC signal, we will treat it as a valid opt-out request.</p></div>'
            : '';
        $showCookieOnBanner = 0;

        $doNotSellLink = '[conzent_cookie_notice_do_not_sell_link]';

        $showMoreText = '<span id="cookieOptShowMore">[conzent_opt_out_center_show_more_button]</span>';
        $showLessText = '<span id="cookieOptShowLess">[conzent_opt_out_center_show_less_button]</span>';

        // Notice banner style
        $notice['banner'] = [
            'style' => [
                'background' => $cn['banner']['background'] ?? '',
                'border' => $cn['banner']['border'] ?? '',
                'title' => $cn['banner']['title'] ?? '',
                'message' => $cn['banner']['message'] ?? '',
            ],
        ];

        $closeButton = $this->buildButton(1, '[conzent_close_button]', 'closeIcon', 'link', []);
        $notice['buttons'] = ['close_button' => $closeButton];

        $notice['do_not_sell_link'][] = [
            'status' => 1,
            'label' => $doNotSellLink,
            'tagId' => 'donotselllink',
            'link' => '',
            'type' => 'link',
            'style' => [
                'background' => '',
                'border' => '',
                'text' => $cn['do_not_sell_link']['text'] ?? '',
            ],
        ];

        $doNotSellCheckbox = '<div class="donotsell_checkbox_line"><input type="checkbox" class="cnz-custom-checkbox" value="1" id="donotsell_checkbox" name="donotsell_checkbox">&nbsp;&nbsp;<label for="donotsell_checkbox">' . $doNotSellLink . '</label></div>';

        // Opt out center buttons. Unset colors were filled from
        // BannerColors::palette() before this point, like every other button.
        $oc = $colorSetting['opt_out_center'][$themeMode] ?? [];
        $saveBtnStyle = $oc['save_preference_button'] ?? [];
        $cancelBtnStyle = $oc['cancel_button'] ?? [];
        $optOutCenter['buttons'] = [
            'save_preferences' => $this->buildButton(1, '[conzent_opt_out_center_save_preferences]', 'cookieOptSavePreferences', 'button', $saveBtnStyle),
            'cancel_button' => $this->buildButton(1, '[conzent_opt_out_center_cancel_button]', 'cookieOptCancel', 'link', $cancelBtnStyle),
        ];

        $optOutCenter['checkbox'] = [
            'style' => [
                'enabled_state' => $oc['checkbox']['enabled_state'] ?? '',
                'disabled_state' => $oc['checkbox']['disabled_state'] ?? '',
            ],
        ];

        // Cookie policy
        $ccpaCookiePolicyStatus = isset($ccpa['opt_out_center']['cookie_policy_label']) ? 1 : 0;
        $notice['cookie_policy'] = [
            'status' => $ccpaCookiePolicyStatus,
            'label' => '[conzent_opt_out_center_cookie_policy_label]',
            'link' => '[conzent_opt_out_center_cookie_policy_url]',
        ];

        // Logos
        // Both links end up in <img src='…'> in the runtime; see BannerImageUrl.
        // The own logo and icon are on the plan that may remove the branding;
        // a link stored before a downgrade stays stored but is not served.
        $noticeCustomLogo = $canRemoveBranding ? BannerImageUrl::sanitize($ccpa['cookie_notice']['custom_logo'] ?? '') : '';
        $revisitCustomIcon = $canRemoveBranding ? BannerImageUrl::sanitize($ccpa['revisit_consent_button']['custom_icon'] ?? '') : '';

        if ($noticeCustomLogo === '' && $canRemoveBranding && $siteLogo !== '') {
            $noticeCustomLogo = $this->webRoot . 'files/' . $siteLogo;
        }
        if ($revisitCustomIcon === '' && $canRemoveBranding && $iconLogo !== '') {
            $revisitCustomIcon = $this->webRoot . 'files/' . $iconLogo;
        }

        // Branding
        $disableBranding = 'Powered by&nbsp;<a href="https://getconzent.com" target="_blank" rel="nofollow"><img alt="Conzent" src="' . $this->webRoot . 'media/branding_logo.png"></a>';
        if (isset($ccpa['cookie_notice']['disable_branding']) && $canRemoveBranding) {
            $disableBranding = '';
        }

        // Revisit button
        $revisitConsentButton = [
            'style' => ['background' => $colorSetting['revisit_consent_button'][$themeMode]['floating_button']['background'] ?? ''],
        ];
        $alttextBlockedContent = [
            'style' => [
                'background' => $colorSetting['alttext_blocked_content'][$themeMode]['button']['background'] ?? '',
                'border' => $colorSetting['alttext_blocked_content'][$themeMode]['button']['border'] ?? '',
                'text' => $colorSetting['alttext_blocked_content'][$themeMode]['button']['text'] ?? '',
            ],
        ];

        $revisitButtonPosition = $ccpa['revisit_consent_button']['button_position'] ?? 'left';
        $revisitButtonStatus = isset($ccpa['revisit_consent_button']['floating_button']) ? 1 : 0;

        $revisitButtonHtml = '';
        if ($revisitButtonStatus) {
            $revisitStyle = '';
            if (isset($revisitConsentButton['style']['background']) && $revisitConsentButton['style']['background'] !== '') {
                $revisitStyle = ' style="background-color:' . $revisitConsentButton['style']['background'] . '"';
            }
            $revisitButtonHtml = '<div class="cnz-btn-revisit-wrapper cnz-revisit-hide conzent-revisit-bottom-' . $revisitButtonPosition . '"' . $revisitStyle . ' data-tooltip="[conzent_revisit_consent_button_text_on_hover]"> <span class="conzent-revisit" id="revisitBtn" role="button" tabindex="0" aria-label="[conzent_revisit_consent_button_text_on_hover]">[conzent_revisit_icon]</span> </div>';
        }
    }

    private function buildButton(int $status, string $label, string $tagId, string $type, array $style): array
    {
        return [
            'status' => $status,
            'label' => $label,
            'tagId' => $tagId,
            'link' => '',
            'type' => $type,
            'style' => [
                'background' => $style['background'] ?? '',
                'border' => $style['border'] ?? '',
                'text' => $style['text'] ?? '',
            ],
        ];
    }

    private function orderButtons(
        array $acceptButton,
        array $rejectButton,
        array $customizeButton,
        string $acceptOrder,
        string $rejectOrder,
        string $customizeOrder,
        array $planFeatures,
    ): array {
        $default = [
            'customize_button' => $customizeButton,
            'reject_button' => $rejectButton,
            'accept_button' => $acceptButton,
        ];

        if (!$this->checkFeature('change_button_order', $planFeatures)) {
            return $default;
        }

        // Build ordered array based on left/center/right positions
        $ordered = [];
        $buttons = [
            'accept_button' => [$acceptButton, $acceptOrder],
            'reject_button' => [$rejectButton, $rejectOrder],
            'customize_button' => [$customizeButton, $customizeOrder],
        ];

        // Sort by position: left first, center second, right third
        $positionOrder = ['left' => 0, 'center' => 1, 'right' => 2];
        uasort($buttons, static function ($a, $b) use ($positionOrder) {
            return ($positionOrder[$a[1]] ?? 1) <=> ($positionOrder[$b[1]] ?? 1);
        });

        foreach ($buttons as $key => [$button]) {
            $ordered[$key] = $button;
        }

        return $ordered;
    }

    private function loadHtmlTemplate(string $cookieLaws, array $generalOption, array $bannerRow = [], int $siteId = 0): string
    {
        $isIab = ($generalOption['iab_support'] ?? 0) === 1 && $cookieLaws === 'gdpr';

        $layoutKey = $bannerRow['layout_key'] ?? null;
        $customLayoutId = isset($bannerRow['custom_layout_id']) ? (int) $bannerRow['custom_layout_id'] : null;

        // A layout written for the other law is never drawn: a CCPA layout on a
        // GDPR banner shows raw placeholders and no Accept or Reject button.
        // The law's default layout is used instead.
        $bannerLaw = $cookieLaws === 'ccpa' ? 'ccpa' : 'gdpr';
        if (!LayoutLaw::fits(\is_string($layoutKey) ? $layoutKey : null, $bannerLaw)) {
            $layoutKey = null;
        }
        if ($customLayoutId !== null && $customLayoutId > 0) {
            $customLayout = $this->layoutService->getCustomLayout($customLayoutId);
            if (!LayoutLaw::fits((string) ($customLayout['base_layout_key'] ?? ''), $bannerLaw)) {
                $customLayoutId = null;
            }
        }

        if ($customLayoutId !== null && $customLayoutId > 0) {
            // Custom layout from database — flat HTML but still has {{ }} Twig placeholders
            $html = $this->layoutService->getLayoutHtml(null, $customLayoutId, $siteId);
            if ($html === '') {
                // Fall through to system layout
                $customLayoutId = null;
            }
        }

        if ($customLayoutId === null || $customLayoutId <= 0) {
            // Default layout based on cookie law type
            if ($layoutKey === null || $layoutKey === '') {
                $layoutKey = $cookieLaws === 'ccpa' ? 'ccpa/classic' : 'gdpr/classic';
            }

            $html = $this->layoutService->getLayoutHtml($layoutKey, null, $siteId);
            if ($html === '') {
                throw new \RuntimeException("Layout template not found: {$layoutKey}");
            }
        }

        return $this->layoutService->renderForScript($html, [
            'banner_type' => '[banner_type]',
            'display_position' => '[display_position]',
            'preference_type' => '[preference_type]',
            'preference_position' => '[preference_position]',
            'colors' => [
                'notice_bg' => '[notice_background_color]',
                'notice_border' => '[notice_border_color]',
                'notice_title' => '[notice_title_color]',
                'notice_description' => '[notice_description_color]',
            ],
            'buttons_html' => '[button_wrap]',
            'pref_buttons_html' => '[preference_button_wrap]',
            'revisit_html' => '[conzent_revisit_html]',
            'cookie_categories_html' => '[conzent_cookie_categories]',
            'branding_html' => '[conzent_branding]',
            'logo_html' => '[conzent_logo]',
            'close_button_html' => '[conzent_close_button]',
            'privacy_policy_link' => '[privacy_policy_link]',
            'banner_cookie_list' => '[banner_cookie_list]',
            'google_privacy_policy' => '[google_privacy_policy]',
            'opt_notice_buttons_html' => '[opt_notice_button_wrap]',
            'opt_center_buttons_html' => '[opt_center_button_wrap]',
            'do_not_sell_checkbox' => '[do_not_sell_checkbox]',
            'global_privacy_policy' => '[global_privacy_policy]',
            'overlay' => true,
            'iab' => $isIab,
        ]);
    }

    /**
     * Load generated policy HTML for a site (cookie or privacy).
     * Returns the stored policy_content or empty string.
     */
    private function loadPolicyContent(int $siteId, string $type): string
    {
        $table = $type === 'cookie' ? 'oci_cookie_policies' : 'oci_privacy_policies';

        try {
            $content = $this->db->fetchOne(
                "SELECT policy_content FROM {$table} WHERE site_id = :siteId LIMIT 1",
                ['siteId' => $siteId],
            );

            if ($content === false) {
                return '';
            }

            // A cookie policy generated before the information mode existed
            // carries the bare table. It is still the policy Conzent
            // generated, so it gets the information mode too, without the
            // customer having to run the wizard again (public issue 18).
            return $type === 'cookie'
                ? str_replace(PolicyService::COOKIE_TABLE_BARE, PolicyService::COOKIE_TABLE_INFO, (string) $content)
                : (string) $content;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * One accordion per cookie category.
     *
     * `$suffix` disambiguates a second rendering of the same list. Three
     * layouts — dialog, tabcard and wall — show the categories on the first
     * layer AND inherit the preference center that shows them again, so this
     * markup lands in the document twice. With identical ids on both copies
     * that was never merely cosmetic:
     *
     * - `aria-controls` on both buttons resolved to the first body, so a
     *   screen reader was told the wrong region belonged to the control.
     * - The runtime toggled, filled and ticked by id, and `querySelector`
     *   returns the first match — so opening a category in the preference
     *   center expanded the banner's copy, and the preference center's
     *   cookie tables were never filled at all.
     *
     * The suffix fixes the identity half. The runtime no longer resolves any
     * of this by id — it uses `data-cnz-category` and the clicked element's
     * own subtree — so the ids exist for assistive technology and nothing
     * else depends on their shape.
     */
    private function buildCategoryHtml(array $cookieTypes, string $suffix = ''): string
    {
        $html = '';
        foreach ($cookieTypes as $val) {
            $slug = $val['value'] ?? '';
            // role="switch" + a localized aria-label give the bare checkbox an
            // accessible name; the placeholder pipeline resolves the category
            // title per language, so the label is always the visible title.
            if ($slug === 'necessary') {
                $btnText = '<div class="conzent-switch">'
                    . '<input type="checkbox" name="gdprPrefItem" value="necessary" class="sliding-switch" role="switch" aria-label="[conzent_preference_necessary_title]" checked="checked" disabled="disabled" data-compulsory="on">'
                    . '</div>';
            } else {
                $btnText = '<div class="conzent-switch">'
                    . "\n\t\t\t\t\t\t\t\t\t\t  <input type=\"checkbox\" id=\"gdprPrefItem{$slug}{$suffix}\" value=\"{$slug}\" name=\"gdprPrefItem\" class=\"sliding-switch\" role=\"switch\" aria-label=\"[conzent_preference_{$slug}_title]\" data-compulsory=\"off\">"
                    . "\n\t\t\t\t\t\t\t\t\t\t</div>";
            }
            $html .= "\n\t\t\t\t\t\t\t\t\t\t<div class=\"conzent-accordion\" id=\"cnzCategory{$slug}{$suffix}\" data-cnz-category=\"{$slug}\">"
                . "\n\t\t\t\t\t\t\t\t\t\t  <div class=\"conzent-accordion-item\">"
                . "\n\t\t\t\t\t\t\t\t\t\t\t<div class=\"conzent-accordion-arrow\"><i class=\"cnz-arrow-right\"></i></div>"
                . "\n\t\t\t\t\t\t\t\t\t\t\t<div class=\"conzent-accordion-header-wrapper\">"
                . "\n\t\t\t\t\t\t\t\t\t\t\t  <div class=\"conzent-accordion-header\">"
                . "\n\t\t\t\t\t\t\t\t\t\t\t\t<button type=\"button\" class=\"conzent-accordion-btn\" data-cookie-category=\"{$slug}\" aria-expanded=\"false\" aria-controls=\"cnzCategoryBody{$slug}{$suffix}\" style=\"color:[notice_description_color]!important;\">[conzent_preference_{$slug}_title]</button>"
                . "\n\t\t\t\t\t\t\t\t\t\t\t\t{$btnText}</div>"
                . "\n\t\t\t\t\t\t\t\t\t\t\t  <div class=\"conzent-accordion-header-des\" style=\"color:[notice_description_color]\">[conzent_preference_{$slug}_description]</div>"
                . "\n\t\t\t\t\t\t\t\t\t\t\t</div>"
                . "\n\t\t\t\t\t\t\t\t\t\t  </div>"
                . "\n\t\t\t\t\t\t\t\t\t\t  <div class=\"conzent-accordion-body\" id=\"cnzCategoryBody{$slug}{$suffix}\">"
                . "\n\t\t\t\t\t\t\t\t\t\t\t<div class=\"conzent-cookie-table\"></div>"
                . "\n\t\t\t\t\t\t\t\t\t\t  </div>"
                . "\n\t\t\t\t\t\t\t\t\t\t</div>";
        }
        return $html;
    }

    /**
     * Fill every `[conzent_cookie_categories]` slot, one at a time.
     *
     * `str_replace` put byte-identical markup — ids and all — into every
     * slot. Each rendering after the first now gets its own id suffix; see
     * {@see self::buildCategoryHtml()} for what the collision actually broke.
     * The first keeps the unsuffixed ids, so anything outside this file that
     * still refers to `#cnzCategoryanalytics` addresses what it always did.
     *
     * @param array<int, array<string, mixed>> $cookieTypes
     */
    private function insertCategoryHtml(string $html, array $cookieTypes): string
    {
        $placeholder = '[conzent_cookie_categories]';
        $copy = 0;
        $offset = 0;

        while (($pos = strpos($html, $placeholder, $offset)) !== false) {
            ++$copy;
            $markup = $this->buildCategoryHtml($cookieTypes, $copy > 1 ? '-' . $copy : '');
            $html = substr_replace($html, $markup, $pos, \strlen($placeholder));
            // Past what was just written: the markup cannot contain the
            // placeholder, but starting the next search at $pos would rescan
            // it for nothing.
            $offset = $pos + \strlen($markup);
        }

        return $html;
    }

    private function replaceHtmlPlaceholders(
        string $html,
        array $notice,
        string $cookieLaws,
        array $cookieTypes,
        string $revisitButtonHtml,
        string $disableBranding,
        string $globalPrivacyPolicy,
        string $googlePrivacyPolicy,
        string $doNotSellCheckbox,
        array $preferenceCenter = [],
        array $optOutCenter = [],
    ): string {
        // Render buttons HTML
        $noticeButtons = $this->renderButtonsHtml($notice['buttons'] ?? []);

        // Privacy link
        if (($notice['cookie_policy']['status'] ?? 0) === 1) {
            $privacyLink = '<a href="' . ($notice['cookie_policy']['link'] ?? '') . '" rel="nofollow" target="_blank" class="cnz-privacy-policy">' . ($notice['cookie_policy']['label'] ?? '') . '</a>';
            $html = str_replace('[privacy_policy_link]', $privacyLink, $html);
        } else {
            $html = str_replace('[privacy_policy_link]', '', $html);
        }

        $html = str_replace('[button_wrap]', $noticeButtons, $html);
        $prefButtons = $this->renderButtonsHtml($preferenceCenter['buttons'] ?? []);
        $html = str_replace('[preference_button_wrap]', $prefButtons, $html);
        $optCenterButtons = $cookieLaws === 'ccpa'
            ? $this->renderButtonsHtml($optOutCenter['buttons'] ?? [])
            : '';
        $html = str_replace('[opt_center_button_wrap]', $optCenterButtons, $html);
        $html = str_replace('[opt_notice_button_wrap]', $this->renderDoNotSellHtml($notice['do_not_sell_link'] ?? []), $html);

        if ($cookieLaws === 'ccpa') {
            $html = str_replace('[conzent_cookie_categories]', '', $html);
        } else {
            $html = $this->insertCategoryHtml($html, $cookieTypes);
        }

        $html = str_replace('[conzent_revisit_html]', $revisitButtonHtml, $html);
        $html = str_replace('[conzent_branding]', $disableBranding, $html);
        $html = str_replace('[global_privacy_policy]', $globalPrivacyPolicy, $html);
        $html = str_replace('[google_privacy_policy]', $googlePrivacyPolicy !== '' ? "<div class='dma-content'>" . $googlePrivacyPolicy . "</div>" : '', $html);
        $html = str_replace('[do_not_sell_checkbox]', $doNotSellCheckbox, $html);

        // Accessible name for the preference-center close button. English on
        // purpose: there is no translatable "close" field in the content
        // model, and a stable English aria-label beats a leaked placeholder.
        $html = str_replace('[conzent_close_label]', 'Close', $html);

        // Color replacements
        $html = str_replace('[notice_background_color]', $notice['banner']['style']['background'] ?? '', $html);
        $html = str_replace('[notice_border_color]', $notice['banner']['style']['border'] ?? '', $html);
        $html = str_replace('[notice_title_color]', $notice['banner']['style']['title'] ?? '', $html);
        $html = str_replace('[notice_description_color]', $notice['banner']['style']['message'] ?? '', $html);

        // Remove line breaks
        $html = str_replace("\r\n", '', $html);

        return $html;
    }

    private function renderButtonsHtml(array $buttons): string
    {
        $html = '';
        foreach ($buttons as $val) {
            if (($val['status'] ?? 0) !== 1) {
                continue;
            }
            $style = $this->buildButtonStyle($val['style'] ?? []);

            if ($val['type'] === 'button') {
                $html .= '<button type="button" id="' . $val['tagId'] . '" style="' . $style . '" class="cnz-btn btn-' . $val['tagId'] . '">' . $val['label'] . '</button>';
            } elseif ($val['link'] === '') {
                // An empty link means the control is an action (close, cancel),
                // not navigation — a real <button>, not <a href="javascript:">,
                // so keyboard and screen-reader users get button semantics.
                $html .= '<button type="button" id="' . $val['tagId'] . '" style="' . $style . '" class="cnz-btn btn-' . $val['tagId'] . '">' . $val['label'] . '</button>';
            } else {
                $html .= '<a href="' . $val['link'] . '" id="' . $val['tagId'] . '" rel="nofollow" style="' . $style . '" class="cnz-btn btn-' . $val['tagId'] . '">' . $val['label'] . '</a>';
            }
        }
        return $html;
    }

    private function renderDoNotSellHtml(array $links): string
    {
        $html = '';
        foreach ($links as $val) {
            if (($val['status'] ?? 0) !== 1) {
                continue;
            }
            $style = $this->buildButtonStyle($val['style'] ?? []);
            $lnk = (string) ($val['link'] ?? '');

            if ($val['type'] === 'button' || $lnk === '') {
                $html .= '<button type="button" id="' . $val['tagId'] . '" style="' . $style . '" class="cnz-btn btn-' . $val['tagId'] . '">' . $val['label'] . '</button>';
            } else {
                $html .= '<a href="' . $lnk . '" id="' . $val['tagId'] . '" rel="nofollow" style="' . $style . '" class="cnz-btn btn-' . $val['tagId'] . '">' . $val['label'] . '</a>';
            }
        }
        return $html;
    }

    private function buildButtonStyle(array $style): string
    {
        $css = '';
        if (($style['background'] ?? '') !== '') {
            $css .= 'background-color:' . $style['background'] . '!important;';
        }
        if (($style['border'] ?? '') !== '') {
            $css .= 'border:1px solid ' . $style['border'] . '!important;';
        }
        if (($style['text'] ?? '') !== '') {
            $css .= 'color:' . $style['text'] . '!important;';
        }
        return $css;
    }

    // ═══════════════════════════════════════════════════════════
    //  UTILITY METHODS
    // ═══════════════════════════════════════════════════════════

    /**
     * A worker, the scheduler or a command run by hand may be root, while the
     * dashboard is not. A site folder born as root's is read-only to the
     * dashboard, and every later banner save fails with "Permission denied".
     * So a root process gives the folder to whoever owns the output directory.
     */
    private function handOver(string $websiteKey): void
    {
        if ($websiteKey === '') {
            return;
        }
        OwnedFile::adopt($this->outputPath . '/' . $websiteKey, $this->outputPath, true);
    }

    private function ensureOutputDir(string $websiteKey): void
    {
        $dir = $this->outputPath . '/' . $websiteKey;
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $this->handOver($websiteKey);
        // Ensure directory and existing files are writable.
        // Fixes CLI (root) vs FPM (www-data) ownership mismatch.
        if (!is_writable($dir)) {
            @chmod($dir, 0777);
        }
        $scriptFile = $dir . '/script.js';
        if (is_file($scriptFile) && !is_writable($scriptFile)) {
            @chmod($scriptFile, 0666);
        }
    }

    /**
     * The vendor count the TCF notice states, as the browser will compute it
     * from the vendor list: vendors without a deletedDate plus Google's ATP
     * providers, each narrowed to the site's selection when it has one (an
     * empty selection is the whole list). The list is cached until the file
     * changes: the generator runs in a long-lived worker and the list
     * refreshes daily.
     *
     * Null when the list cannot be read. The banner then starts without a
     * figure and iab-script.js fills it in when the list arrives.
     *
     * @param list<int> $allowedVendors
     * @param list<int> $allowedGoogleVendors
     */
    private function iabDisclosedVendorCount(array $allowedVendors = [], array $allowedGoogleVendors = []): ?int
    {
        if ($this->tcfCatalog === null || $this->tcfCatalogBase !== $this->basePath) {
            $this->tcfCatalog = new TcfVendorCatalog($this->basePath);
            $this->tcfCatalogBase = $this->basePath;
        }

        return $this->tcfCatalog->disclosedCount($allowedVendors, $allowedGoogleVendors);
    }

    /**
     * The vendor selection a TCF banner is built with: the stored
     * `allowed_vendors` and `allowed_google_vendors` of its general settings
     * (checked against the vendor list when they were saved). An empty list
     * means every vendor, and is written as the empty array it always was.
     *
     * @param array<string, mixed> $generalSetting
     * @return array{0: list<int>, 1: list<int>}
     */
    private static function tcfVendorSelection(array $generalSetting): array
    {
        return [
            TcfVendorCatalog::normaliseIds($generalSetting['allowed_vendors'] ?? []),
            TcfVendorCatalog::normaliseIds($generalSetting['allowed_google_vendors'] ?? []),
        ];
    }

    private function minifyScript(string $path): void
    {
        if (!class_exists(\MatthiasMullie\Minify\JS::class)) {
            $this->logger->warning('MatthiasMullie\Minify not available — script not minified');
            return;
        }

        // Minify in memory then write with file_put_contents
        // (avoids the library's strict file permission checks)
        $minifier = new \MatthiasMullie\Minify\JS($path);
        $minified = $minifier->minify();
        file_put_contents($path, $minified);
    }

    private function checkFeature(string $featureSlug, array $features): bool
    {
        // OCI edition: when no plan features are configured, all features are unlocked
        if ($features === []) {
            return true;
        }

        foreach ($features as $f) {
            if (($f['feature_key'] ?? $f['slug'] ?? $f['feature_slug'] ?? '') === $featureSlug) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ensure a URL has a protocol prefix so the browser doesn't treat it as a relative path.
     */
    private function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        // Already has a protocol or is a relative path starting with /
        if (preg_match('#^https?://#i', $url) || str_starts_with($url, '/')) {
            return $url;
        }
        return 'https://' . $url;
    }

    /**
     * Remove a leading "www." so a host can be used as a cookie domain.
     *
     * Deliberately a www-strip and NOT a registrable-domain calculation:
     * computing the true registrable domain needs the Public Suffix List
     * (getDomainOnly's "last two labels" turns example.co.uk into co.uk), and
     * the runtime guard already suffix-walks, so nothing here needs it.
     */
    private static function stripWwwPrefix(string $host): string
    {
        return (string) preg_replace('/^www\./i', '', trim($host));
    }

    private function getDomainOnly(string $domain): string
    {
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = rtrim($domain, '/');
        $parts = explode('.', $domain);
        if (\count($parts) > 2) {
            return implode('.', \array_slice($parts, -2));
        }
        return $domain;
    }

    /**
     * Merged script whitelist: built-in always-allowed patterns, the payment
     * gateways, the form bot checks, plus the site's user-defined entries. Consumed by both the generated settings
     * (main blocker) and version.json (early blocker) so the two lists can
     * never drift apart.
     *
     * @param array<string, mixed> $site
     *
     * @return list<string>
     */
    private function buildAllowedScripts(array $site, string $websiteKey): array
    {
        $allowed = [
            ...self::LIBRARY_SCRIPTS,
            'sites_data/' . $websiteKey . '/script.js',
            ...self::PAYMENT_GATEWAY_HOSTS,
            ...self::BOT_CHALLENGE_HOSTS,
        ];

        $userAllowedRaw = (string) ($site['allowed_scripts'] ?? '');
        if ($userAllowedRaw !== '') {
            $decoded = json_decode($userAllowedRaw, true);
            if (\is_array($decoded)) {
                $allowed = array_merge($allowed, array_filter($decoded));
            }
        }

        return array_values(array_unique($allowed));
    }

    /**
     * The salt of a full bundle's version: the one its version file carries,
     * a new one when the bundle replaces an empty or missing script, else none.
     *
     * script.js?v= is cached for a year, and a visitor whose version.json is a
     * few minutes old still asks for the previous version. During a suspension
     * that stores the empty file under the old bundle's address, in the browser
     * and at the edge. So a reactivated site must not get its old version back,
     * even when the bundle is the same, and later rebuilds must keep the salt.
     */
    private function versionSalt(string $websiteKey, string $scriptPath): string
    {
        $version = json_decode((string) @file_get_contents($this->outputPath . '/' . $websiteKey . '/version.json'), true);
        if (\is_array($version) && \is_string($version['r'] ?? null) && $version['r'] !== '') {
            return $version['r'];
        }

        clearstatcache(true, $scriptPath);

        return is_file($scriptPath) && filesize($scriptPath) > 0 ? '' : self::newVersionSalt();
    }

    private static function newVersionSalt(): string
    {
        return bin2hex(random_bytes(4));
    }

    /**
     * Write a version file alongside the script for cache-busting.
     *
     * The version file contains a short hash of the script content.
     * Clients load script.js?v={hash} to bypass browser and CDN caches.
     */
    /**
     * @param list<string> $allowedScripts Full script whitelist (built-in defaults + user entries)
     * @param bool         $isIab          Site runs IAB TCF. The loader installs a
     *                                     __tcfapi stub on its first line so vendors
     *                                     find a CMP immediately, and tears it back
     *                                     down when this flag is absent — without it
     *                                     non-TCF sites would leave vendors waiting
     *                                     on a CMP that never loads.
     * @param bool         $gpp            Site runs IAB GPP. The loader installs a
     *                                     __gpp stub only where this flag is set.
     * @param string       $salt           Mixed into the hash and kept in the file
     *                                     as `r`, see {@see self::versionSalt()}.
     */
    private function writeVersionFile(string $websiteKey, string $scriptPath, bool $cacheDisabled = false, array $allowedScripts = [], bool $isIab = false, bool $gpp = false, string $salt = ''): void
    {
        if (!file_exists($scriptPath)) {
            return;
        }

        // When cache is disabled, use a unique timestamp so every browser load
        // fetches a fresh script (even if content hasn't changed).
        $hash = $cacheDisabled
            ? (string) hrtime(true)
            : substr($salt === '' ? (md5_file($scriptPath) ?: '') : md5(md5_file($scriptPath) . $salt), 0, 10);

        $versionPath = $this->outputPath . '/' . $websiteKey . '/version.json';
        $versionData = [
            'v' => $hash,
            't' => time(),
        ];

        // Include the script whitelist so the early blocker can skip them
        if ($allowedScripts !== []) {
            $versionData['a'] = $allowedScripts;
        }

        // Tells the loader to keep its synchronous __tcfapi stub alive.
        if ($isIab) {
            $versionData['tcf'] = 1;
        }

        if ($gpp) {
            $versionData['gpp'] = 1;
        }

        if ($salt !== '') {
            $versionData['r'] = $salt;
        }

        @file_put_contents($versionPath, json_encode($versionData));
    }

    /**
     * Get the versioned script URL for a site.
     */
    public function getScriptUrl(string $websiteKey): string
    {
        $base = $this->webRoot . 'sites_data/' . $websiteKey . '/script.js';
        $versionPath = $this->outputPath . '/' . $websiteKey . '/version.json';

        if (file_exists($versionPath)) {
            $data = json_decode((string) file_get_contents($versionPath), true);
            if (isset($data['v'])) {
                return $base . '?v=' . $data['v'];
            }
        }

        return $base;
    }

    /**
     * Build the banner config array from decoded options and shared context.
     *
     * Extracted from the main generate() loop to enable reuse for A/B variant
     * config pre-rendering. All parameters that don't change between variants
     * are passed in $ctx.
     *
     * @return array{configArray: array, geoTarget: string, isIab: int}
     */
    private function buildBannerConfig(array $optionsVal, array $bannerRow, array $ctx): array
    {
        $cookieLaws = $ctx['cookieLaws'];
        $consentColorConfig = $ctx['consentColorConfig'];
        $planFeatures = $ctx['planFeatures'];
        $canRemoveBranding = (bool) ($ctx['canRemoveBranding'] ?? $this->checkFeature('custom_branding', $planFeatures));
        $siteLogo = $ctx['siteLogo'];
        $iconLogo = $ctx['iconLogo'];
        $siteDomain = $ctx['siteDomain'];
        $cookieTypes = $ctx['cookieTypes'];
        $translations = $ctx['translations'];
        $iabTranslations = $ctx['iabTranslations'];
        $cookies = $ctx['cookies'];
        $beacons = $ctx['beacons'];
        $necessaryCookies = $ctx['necessaryCookies'];
        $allowTagFire = $ctx['allowTagFire'];
        $supportGcm = $ctx['supportGcm'];
        $supportMetaConsent = $ctx['supportMetaConsent'];
        $supportUet = $ctx['supportUet'] ?? 1;
        $supportClarity = $ctx['supportClarity'] ?? 0;
        $supportAmazonConsent = $ctx['supportAmazonConsent'] ?? 0;
        $gtmContainerId = $ctx['gtmContainerId'] ?? '';
        $gtmDataLayer = $ctx['gtmDataLayer'] ?? 'dataLayer';
        $renewConsent = $ctx['renewConsent'];
        $bannerDelay = $ctx['bannerDelay'];
        $websiteKey = $ctx['websiteKey'];
        $policyList = $ctx['policyList'];
        $rootDomain = $ctx['rootDomain'];
        $siteId = $ctx['siteId'];
        $userBannerId = $ctx['userBannerId'];
        $site = $ctx['site'] ?? [];

        // ── Color/theme settings ───────────────────────
        $themeMode = $optionsVal['color_theme'] ?? 'dark';
        $colorTheme = $themeMode;
        if ($themeMode === 'custom') {
            $themeMode = $optionsVal['base_theme'] ?? 'dark';
        }

        $generalSetting = $optionsVal['general'] ?? [];
        $layoutSetting = $optionsVal['layout'] ?? [];
        $contentSetting = $optionsVal['content'] ?? [];
        $colorSetting = $optionsVal['colors'] ?? [];

        // Normalise flat layout/content/color settings to nested structures
        $layoutSetting = $this->normaliseLayoutSetting($layoutSetting);
        $optionsVal['layout'] = $layoutSetting;
        $contentSetting = $this->normaliseContentSetting($contentSetting, $cookieLaws);
        $colorSetting = $this->normaliseColorSetting($colorSetting);

        if (\array_key_exists('google_additional_consent', $generalSetting)) {
            $generalSetting['additional_gcm'] = $generalSetting['google_additional_consent'];
            unset($generalSetting['google_additional_consent']);
        }

        $defaultColors = ColorValue::sanitizeTree($consentColorConfig['option_value'] ?? []);
        // Both themes of the template, before the other one is stripped below:
        // the theme editor's quick settings can switch to it.
        $templateColors = $defaultColors;
        // Custom CSS is paid: served only when the
        // site may remove the branding. Missing from the context means no.
        $customCss = !empty($ctx['customCssAllowed']) ? (string) ($optionsVal['custom_css'] ?? '') : '';
        $notice = [];
        // Flat OCI settings normalise to notice.*; legacy-nested settings carry the
        // flag under preference.* and bypass normalisation. A stored false is off.
        $categoryOnFirstLayer = !empty($layoutSetting['notice']['category_on_first_layer'])
            || !empty($layoutSetting['preference']['category_on_first_layer']) ? 1 : 0;

        // Process color settings
        // Strip opposite theme from defaults (keep only the active theme mode)
        foreach ($defaultColors as $ckey => $cVal) {
            if (\is_array($cVal)) {
                if ($themeMode === 'light') {
                    unset($defaultColors[$ckey]['dark']);
                } else {
                    unset($defaultColors[$ckey]['light']);
                }
            }
        }

        if ($colorTheme === 'custom') {
            $colorSetting = $colorSetting['custom'][$cookieLaws] ?? $colorSetting;
        }
        $userColorSetting = $colorSetting;

        // Merge: start with template defaults, overlay user's color settings on top
        if (!empty($defaultColors)) {
            foreach ($defaultColors as $section => $themes) {
                if (!\is_array($themes)) {
                    continue;
                }
                foreach ($themes as $theme => $elements) {
                    if (!\is_array($elements)) {
                        continue;
                    }
                    foreach ($elements as $element => $fields) {
                        if (!\is_array($fields)) {
                            continue;
                        }
                        foreach ($fields as $field => $value) {
                            // User's setting takes precedence; fill missing from defaults
                            if (!isset($colorSetting[$section][$theme][$element][$field])) {
                                $colorSetting[$section][$theme][$element][$field] = $value;
                            }
                        }
                    }
                }
            }
        }

        // Always fill missing color values from the built-in default palette
        $fallback = self::defaultColorPalette();
        foreach ($fallback as $section => $themes) {
            foreach ($themes as $theme => $elements) {
                foreach ($elements as $element => $fields) {
                    foreach ($fields as $field => $value) {
                        if (!isset($colorSetting[$section][$theme][$element][$field])
                            || $colorSetting[$section][$theme][$element][$field] === '') {
                            $colorSetting[$section][$theme][$element][$field] = $value;
                        }
                    }
                }
            }
        }

        // General settings defaults
        // TCF only on a plan that carries it. This one value decides both the
        // TCF banner and the TC string (and the loader's __tcfapi stub via
        // isIab), so a plan without TCF can never be left half on.
        $generalSetting['iab_support'] = FreePlanRules::iabSupport(
            (int) ($generalSetting['iab_support'] ?? 0),
            $this->checkFeature(FreePlanRules::TCF, $planFeatures),
        );
        if ($generalSetting['iab_support'] === 1 && $cookieLaws === 'ccpa') {
            $generalSetting['iab_support'] = 0;
        }
        $generalSetting['additional_gcm'] = (int) ($generalSetting['additional_gcm'] ?? 0);
        $generalSetting['reload_on'] = (int) ($generalSetting['reload_on'] ?? 0);
        $generalSetting['show_banner'] = (int) ($generalSetting['show_banner'] ?? 0);
        if ($cookieLaws === 'gdpr') {
            $generalSetting['show_banner'] = 1;
        }
        $generalSetting['geo_target_selected'] = $generalSetting['geo_target_selected'] ?? [];

        $geoTarget = $generalSetting['geo_target'] ?? '';

        $generalOption = [
            'geo_target' => $generalSetting['geo_target'] ?? '',
            'geo_target_selected' => $generalSetting['geo_target_selected'],
            // Fail-open default: an unresolved geo lookup shows the banner
            // rather than silently running tracking on possibly-EU visitors.
            'geo_fail_open' => (int) (bool) ($generalSetting['geo_fail_open'] ?? 1),
            'iab_support' => $generalSetting['iab_support'],
            'google_consent' => $supportGcm,
            'meta_consent' => $supportMetaConsent,
            'ms_consent' => (int) $supportUet,
            'clarity_consent' => (int) $supportClarity,
            'amazon_consent' => (int) $supportAmazonConsent,
            'gtm_id' => $gtmContainerId,
            'gtm_dl' => $gtmDataLayer,
            'allow_tag_fire' => $allowTagFire,
            'additional_gcm' => $generalSetting['additional_gcm'],
            // GCM advanced signals — see setup_gcm_init in the runtime
            'url_passthrough' => (int) (bool) ($generalSetting['url_passthrough'] ?? 0),
            'ads_data_redaction' => (int) (bool) ($generalSetting['ads_data_redaction'] ?? 0),
            'show_banner' => $generalSetting['show_banner'],
            'expires' => $generalSetting['consent_expiration'] ?? 365,
            'reload_on' => $generalSetting['reload_on'],
            'renew_consent' => $renewConsent,
            'cookie_samesite' => \in_array(strtolower((string) ($site['cookie_samesite'] ?? 'lax')), ['lax', 'strict', 'none'], true)
                ? strtolower((string) ($site['cookie_samesite'] ?? 'lax'))
                : 'lax',
            'advertiser_consent_mode' => (int) ($site['advertiser_consent_mode'] ?? 1),
        ];

        // ── Build notice/preference/opt-out structures ─
        $preferenceCenter = [];
        $revisitConsentButton = [];
        $alttextBlockedContent = [];
        $optOutCenter = [];
        $revisitButtonHtml = '';
        $disableBranding = '';
        $showCookieOnBanner = 0;
        $noticeCustomLogo = '';
        $revisitCustomIcon = '';
        $showMoreText = '';
        $showLessText = '';
        $showRespectGpc = 0;
        $googlePrivacyPolicy = '';
        $globalPrivacyPolicy = '';
        $doNotSellCheckbox = '';

        if ($cookieLaws === 'gdpr' || $cookieLaws === 'gdpr_ccpa') {
            $this->buildGdprNotice(
                $notice, $preferenceCenter, $revisitConsentButton, $alttextBlockedContent,
                $contentSetting, $colorSetting, $themeMode, $planFeatures, $canRemoveBranding,
                $siteLogo, $iconLogo, $siteDomain, $showMoreText, $showLessText,
                $showCookieOnBanner, $googlePrivacyPolicy, $disableBranding,
                $revisitButtonHtml, $noticeCustomLogo, $revisitCustomIcon,
                $categoryOnFirstLayer
            );
        }

        if ($cookieLaws === 'ccpa' || $cookieLaws === 'gdpr_ccpa') {
            $this->buildCcpaNotice(
                $notice, $optOutCenter, $revisitConsentButton, $alttextBlockedContent,
                $contentSetting, $colorSetting, $themeMode, $planFeatures, $canRemoveBranding,
                $siteLogo, $iconLogo, $siteDomain, $showMoreText, $showLessText,
                $showCookieOnBanner, $showRespectGpc, $globalPrivacyPolicy,
                $doNotSellCheckbox, $disableBranding, $revisitButtonHtml,
                $noticeCustomLogo, $revisitCustomIcon
            );
        }

        // ── CSS ────────────────────────────────────────
        $cssContent = (string) file_get_contents($this->resourcePath . '/css/banner.css');
        $cssContent = str_replace('/app/css/', $this->webRoot . 'css/', $cssContent);

        $additionalCss = '';
        if (isset($preferenceCenter['toggle_switch'])) {
            $enabled = $preferenceCenter['toggle_switch']['style']['enabled_state'] ?? '';
            $disabled = $preferenceCenter['toggle_switch']['style']['disabled_state'] ?? '';
            $additionalCss .= '.conzent-modal .sliding-switch, .conzent-preference .sliding-switch,.cnz-cookie-table .sliding-switch,.conzent-switch .sliding-switch{background:' . $disabled . ';}';
            $additionalCss .= '.conzent-modal .sliding-switch:checked, .conzent-preference .sliding-switch:checked,.cnz-cookie-table .sliding-switch:checked,.conzent-switch .sliding-switch:checked{background:' . $enabled . '!important;}';
        }
        if (isset($optOutCenter['checkbox'])) {
            $enabled = $optOutCenter['checkbox']['style']['enabled_state'] ?? '';
            $disabled = $optOutCenter['checkbox']['style']['disabled_state'] ?? '';
            $additionalCss .= '.conzent-modal .opt-checkbox, .conzent-preference .opt-checkbox,.cnz-cookie-table .opt-checkbox{background:' . $disabled . ';}';
            $additionalCss .= '.conzent-modal .opt-checkbox:checked, .conzent-preference .opt-checkbox:checked,.cnz-cookie-table .opt-checkbox:checked,.cnz-cookie-table .sliding-switch:checked{background:' . $enabled . ';}';
            $additionalCss .= '.cnz-custom-checkbox{background:' . $disabled . ';}';
            $additionalCss .= '.cnz-custom-checkbox:checked{background:' . $enabled . ';}';
        }
        $cssContent .= $additionalCss . $customCss;

        // ── Allowed cookies/scripts ────────────────────
        $allowedDefaultCookies = [
            'conzentConsentPrefs', 'conzentConsent', 'conzent_id',
            'lastRenewedDate', 'conzent_variant', 'euconsent', 'conzent_tcfca',
        ];
        $allowedCookies = array_merge($necessaryCookies, $allowedDefaultCookies);
        $allowedScripts = $this->buildAllowedScripts($site, $websiteKey);

        // ── HTML template ──────────────────────────────
        $htmlContent = $this->loadHtmlTemplate($cookieLaws, $generalOption, $bannerRow, $siteId);
        $isIab = 0;
        // The vendors the TCF banner discloses: the site's selection, or all
        // of them (empty lists) as before. Only a TCF banner carries one.
        $tcfVendors = [[], []];
        if ($generalOption['iab_support'] === 1 && $cookieLaws === 'gdpr') {
            $isIab = 1;
            $translations = array_merge($iabTranslations, $translations);
            $tcfVendors = self::tcfVendorSelection($generalSetting);
        }

        // Build category accordion HTML. This copy is for the config's
        // cookie_audit_table only; the ones that go into the document are
        // built per slot by insertCategoryHtml, which suffixes their ids.
        $categoryHtml = $this->buildCategoryHtml($cookieTypes);

        // Replace HTML template placeholders
        $htmlContent = $this->replaceHtmlPlaceholders(
            $htmlContent, $notice, $cookieLaws, $cookieTypes,
            $revisitButtonHtml, $disableBranding, $globalPrivacyPolicy,
            $googlePrivacyPolicy, $doNotSellCheckbox, $preferenceCenter, $optOutCenter
        );

        // ── Build config array ─────────────────────────
        $themeSetting = [
            'primaryColor' => '#115cfa',
            'darkColor' => '#2d2d2d',
            'lightColor' => '#ffffff',
            'themeMode' => 'dark',
        ];

        $configArray = [
            'banner_id' => $userBannerId,
            'default_laws' => $cookieLaws,
            'show_more_button' => $showMoreText,
            'show_less_button' => $showLessText,
            'show_cookie_on_banner' => $showCookieOnBanner,
            'themeSettings' => $themeSetting,
            'allowed_categories' => ['necessary'],
            'fullWidth' => false,
            'allCheckboxesChecked' => false,
            'blockUnspecifiedCookies' => true,
            'blockUnspecifiedBeacons' => true,
            'logoType' => 1,
            'delay' => $bannerDelay,
            'cookieTypes' => $cookieTypes,
            'shortCodes' => $translations,
            'cookiesList' => new \stdClass(), // Fetched at runtime via /api/v1/cookies
            'beaconsList' => $beacons,
            'allowed_scripts' => $allowedScripts,
            'allowed_cookies' => $allowedCookies,
            'logoUrl' => BannerImageUrl::sanitize($noticeCustomLogo),
            'revisit_logo' => BannerImageUrl::sanitize($revisitCustomIcon),
            'logoEmbedded' => '',
            'css_content' => '<style id="conzentCss">' . str_replace("\r\n", '', $cssContent) . '</style>',
            'html' => $htmlContent,
            'cookie_audit_table' => $categoryHtml,
            'cookie_policy_html' => $this->loadPolicyContent($siteId, 'cookie'),
            'privacy_policy_html' => $this->loadPolicyContent($siteId, 'privacy'),
            'category_on_first_layer' => $categoryOnFirstLayer,
            'allowedVendors' => $tcfVendors[0],
            'allowedGoogleVendors' => $tcfVendors[1],
            'default_logo' => $this->webRoot . 'media/revisit_icon.png',
            'allow_gpc' => $showRespectGpc,
            'close_button_status' => ($notice['buttons']['close_button']['status'] ?? 0),
            '_root_domain' => $rootDomain,
            'policy_list' => $policyList,
        ];

        // Banner type & position
        $configArray['banner_type'] = $optionsVal['layout']['cookie_notice']['display_mode'] ?? 'popup';
        if (isset($optionsVal['layout']['cookie_notice']['position'])) {
            $configArray['banner_position'] = '-' . str_replace('_', '-', $optionsVal['layout']['cookie_notice']['position']);
        } else {
            $configArray['banner_position'] = $configArray['banner_type'] === 'banner' ? '-bottom' : '-bottom-left';
        }
        if ($configArray['banner_type'] === 'popup') {
            $configArray['banner_position'] = '-center';
        }

        // Preference position & type
        $configArray['preference_type'] = $optionsVal['layout']['preference']['display_mode'] ?? 'center';
        $configArray['preference_position'] = isset($optionsVal['layout']['preference']['position'])
            ? '-' . str_replace('_', '-', $optionsVal['layout']['preference']['position'])
            : '';
        if ($configArray['preference_type'] === 'sidebar' && $configArray['preference_position'] === '') {
            $configArray['preference_position'] = '-right';
        }

        if ($cookieLaws === 'ccpa') {
            $configArray['preference_position'] = isset($optionsVal['layout']['opt_out_center']['position'])
                ? '-' . str_replace('_', '-', $optionsVal['layout']['opt_out_center']['position'])
                : '';
            $configArray['preference_type'] = $optionsVal['layout']['opt_out_center']['display_mode'] ?? 'center';
        }

        $configArray = array_merge($generalOption, $configArray);

        return [
            'configArray' => $configArray,
            'geoTarget' => $geoTarget,
            'isIab' => $isIab,
            'tcfVendors' => $tcfVendors,
        ];
    }

    /** The "Powered by Conzent" line of a GDPR banner. */
    private function brandingLine(): string
    {
        return 'Powered by&nbsp;<a href="https://getconzent.com" target="_blank" rel="nofollow"><img src="' . $this->webRoot . 'media/branding_logo.png" alt="Conzent"></a>';
    }

    /**
     * Load A/B variant configs for a running experiment on this site.
     * Pre-renders each variant's config by calling buildBannerConfig() and
     * computing a delta against the control config.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * Strip every non-main-language translation out of a banner config.
     *
     * shortCodes[key][lang] and cookieTypes[i].{type,name,description}[lang]
     * are the per-language payloads; everything except the main language
     * moves into per-language side files. The runtime's existing fallback
     * (missing lang → main_lang) plus the boot-time hydration/aliasing keep
     * every read site working whether the side file loads or not.
     *
     * @return array{config: array<string, mixed>, i18n: array<string, array{sc?: array<string, mixed>, ct?: array<string, array<string, mixed>>}>}
     */
    private function splitTranslationsByLanguage(array $configArray, string $mainLang): array
    {
        $i18n = [];

        if (isset($configArray['shortCodes']) && \is_array($configArray['shortCodes'])) {
            foreach ($configArray['shortCodes'] as $key => $byLang) {
                if (!\is_array($byLang)) {
                    continue;
                }
                foreach ($byLang as $lang => $value) {
                    if ($lang === $mainLang) {
                        continue;
                    }
                    $i18n[$lang]['sc'][$key] = $value;
                    unset($configArray['shortCodes'][$key][$lang]);
                }
            }
        }

        if (isset($configArray['cookieTypes']) && \is_array($configArray['cookieTypes'])) {
            foreach ($configArray['cookieTypes'] as $i => $entry) {
                $slug = (string) ($entry['value'] ?? $i);
                foreach (['type', 'name', 'description'] as $field) {
                    if (!isset($entry[$field]) || !\is_array($entry[$field])) {
                        continue;
                    }
                    foreach ($entry[$field] as $lang => $value) {
                        if ($lang === $mainLang) {
                            continue;
                        }
                        $i18n[$lang]['ct'][$slug][$field] = $value;
                        unset($configArray['cookieTypes'][$i][$field][$lang]);
                    }
                }
            }
        }

        return ['config' => $configArray, 'i18n' => $i18n];
    }

    /**
     * Write one lazy translation file per non-main language and return the
     * lang → URL map the runtime fetches from. URLs are content-hashed
     * (?v=) so they ride the immutable /sites_data/ cache rule — no purge
     * needed, a regeneration self-busts.
     *
     * @param array<string, array<string, mixed>> $i18nByLang
     * @return array<string, string>
     */
    private function writeI18nFiles(string $websiteKey, string $cookieLaws, array $i18nByLang): array
    {
        $map = [];
        foreach ($i18nByLang as $lang => $data) {
            if (!preg_match('/^[a-z]{2}(-[a-z0-9]{2,8})?$/i', (string) $lang)) {
                continue;
            }
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $file = 'i18n-' . $cookieLaws . '-' . strtolower((string) $lang) . '.json';
            @file_put_contents($this->outputPath . '/' . $websiteKey . '/' . $file, $json);
            $map[$lang] = '[WEB_PATH]sites_data/' . $websiteKey . '/' . $file . '?v=' . substr(md5($json), 0, 10);
        }

        return $map;
    }

    private function loadABVariants(
        int $siteId,
        array $controlConfig = [],
        array $controlOptionsVal = [],
        array $controlBannerRow = [],
        array $ctx = [],
        string $mainLang = 'en',
        array $planFeatures = [],
    ): array {
        // A/B testing is a paid feature. On the free
        // plan a running experiment is not served: every visitor gets the
        // main banner. Its stored status is left alone, so an upgrade serves
        // it again with nothing to restore. (No features = unrestricted.)
        if (!$this->checkFeature(FreePlanRules::AB_TESTING, $planFeatures)) {
            return [];
        }

        try {
            $experiment = $this->db->fetchAssociative(
                'SELECT id FROM oci_ab_experiments WHERE site_id = :siteId AND status = :status',
                ['siteId' => $siteId, 'status' => 'running'],
            );
        } catch (\Throwable) {
            // Table may not exist in OCI/community edition
            return [];
        }

        if ($experiment === false) {
            return [];
        }

        $variants = $this->db->fetchAllAssociative(
            'SELECT id, variant_key, variant_name, weight, is_control,
                    general_setting, layout_setting, content_setting, color_setting,
                    layout_key, custom_layout_id
             FROM oci_ab_variants
             WHERE experiment_id = :expId
             ORDER BY is_control DESC, id ASC',
            ['expId' => (int) $experiment['id']],
        );

        // If no context provided, return basic variant data
        if (empty($ctx)) {
            $configs = [];
            foreach ($variants as $v) {
                $configs[] = [
                    'id' => (int) $v['id'],
                    'key' => $v['variant_key'],
                    'w' => (int) $v['weight'],
                ];
            }

            return $configs;
        }

        $configs = [];
        foreach ($variants as $v) {
            $isControl = (int) $v['is_control'] === 1;

            if ($isControl) {
                // Control variant — no config delta needed
                $configs[] = [
                    'id' => (int) $v['id'],
                    'key' => $v['variant_key'],
                    'w' => (int) $v['weight'],
                    'cfg' => null,
                ];
                continue;
            }

            // Build merged optionsVal for this variant
            $variantOptionsVal = $controlOptionsVal;
            if ($v['general_setting'] !== null) {
                $variantOptionsVal['general'] = json_decode($v['general_setting'], true) ?: [];
            }
            if ($v['layout_setting'] !== null) {
                $variantOptionsVal['layout'] = json_decode($v['layout_setting'], true) ?: [];
            }
            if ($v['content_setting'] !== null) {
                $variantOptionsVal['content'] = json_decode($v['content_setting'], true) ?: [];
            }
            if ($v['color_setting'] !== null) {
                $variantOptionsVal['colors'] = json_decode($v['color_setting'], true) ?: [];
            }

            // Build variant banner row (for layout key override)
            $variantBannerRow = $controlBannerRow;
            if ($v['layout_key'] !== null) {
                $variantBannerRow['layout_key'] = $v['layout_key'];
                // A built-in layout picked for the variant replaces the site's
                // custom layout too. Kept, the custom layout wins in the layout
                // pick and the variant renders the control's banner.
                if ($v['custom_layout_id'] === null) {
                    $variantBannerRow['custom_layout_id'] = null;
                }
            }
            if ($v['custom_layout_id'] !== null) {
                $variantBannerRow['custom_layout_id'] = $v['custom_layout_id'];
            }

            // Build full config for this variant, slimmed the same way as the
            // control — otherwise every variant's full 86-language shortCodes
            // would diff against the control's slimmed one and explode the delta.
            $variantResult = $this->buildBannerConfig($variantOptionsVal, $variantBannerRow, $ctx);
            $variantConfig = $this->splitTranslationsByLanguage($variantResult['configArray'], $mainLang)['config'];

            // Compute delta: only include fields that differ from control
            $delta = [];
            $diffKeys = [
                'banner_type', 'banner_position', 'preference_type', 'preference_position',
                'html', 'css_content', 'cookie_audit_table', 'cookie_policy_html', 'privacy_policy_html', 'category_on_first_layer',
                'show_more_button', 'show_less_button', 'show_cookie_on_banner',
                'shortCodes', 'logoUrl', 'revisit_logo', 'allow_gpc',
                'geo_target', 'geo_target_selected', 'iab_support', 'show_banner',
                'expires', 'reload_on', 'additional_gcm',
            ];
            foreach ($diffKeys as $key) {
                if (isset($variantConfig[$key]) && isset($controlConfig[$key])
                    && $variantConfig[$key] !== $controlConfig[$key]) {
                    $delta[$key] = $variantConfig[$key];
                } elseif (isset($variantConfig[$key]) && !isset($controlConfig[$key])) {
                    $delta[$key] = $variantConfig[$key];
                }
            }

            $configs[] = [
                'id' => (int) $v['id'],
                'key' => $v['variant_key'],
                'w' => (int) $v['weight'],
                'cfg' => !empty($delta) ? $delta : null,
            ];
        }

        return $configs;
    }
}
