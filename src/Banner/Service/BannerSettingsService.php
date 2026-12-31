<?php

declare(strict_types=1);

namespace OCI\Banner\Service;

use OCI\Admin\Service\AuditLogService;
use OCI\Banner\Exception\BannerRuleException;
use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Compliance\Service\TcfVendorCatalog;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\SetupProgressService;
use OCI\Site\Service\SiteActor;

/**
 * A site's banner settings: how they are read for editing and the rules a
 * save goes through.
 *
 * Shared by the dashboard (BannerListHandler, BannerUpdateHandler) and the
 * Shopify admin's API, so a fix to a rule reaches both at once. The caller has already
 * proven the site is the actor's; this class proves everything below the
 * site: the banner id is one of the site's banners, a custom layout is one
 * of the site's own.
 *
 * The rules of a save, in order:
 *
 * 1. The logo and revisit icon links must be safe inside `<img src='…'>`.
 * 2. Branding comes off, and an own logo or revisit icon goes in, only when
 *    the site is entitled to it ({@see BrandingPolicy}); so does custom CSS.
 * 3. TCF, advanced Consent Mode, IAB GPP and the Meta, UET, Clarity and
 *    Amazon consent switches are dropped on a plan without them.
 * 4. A layout key must be a registered layout (it becomes a file path).
 * 5. A custom layout must be the site's own.
 * 6. A layout must be made for the banner's law; "both" leaves the other
 *    law's banner on its own layout.
 * 7. Colours are cleaned (they end up unescaped in markup and CSS).
 * 8. Posted content is merged with each row's own stored content.
 * 9. A save that breaks a template's promise clears the template.
 */
final class BannerSettingsService
{
    /** The site-level fields a banner editor may read and write. */
    public const SITE_FIELDS = [
        'block_iframe', 'banner_delay_ms', 'include_all_languages',
        'tag_fire_enabled', 'gcm_enabled', 'meta_consent_enabled', 'uet_enabled',
        'clarity_enabled', 'amazon_consent_enabled',
        'gtm_container_id', 'gtm_data_layer', 'disable_on_pages', 'allowed_scripts',
        'cookie_samesite', 'advertiser_consent_mode',
    ];

    /** The TCF vendor selection keys of general_setting, with the filter each goes through. */
    public const TCF_VENDOR_KEYS = [
        'allowed_vendors' => 'filterVendorIds',
        'allowed_google_vendors' => 'filterGoogleVendorIds',
    ];

    public function __construct(
        private readonly BannerRepositoryInterface $bannerRepo,
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly ScriptGenerationService $scriptService,
        private readonly AuditLogService $auditLogService,
        private readonly BrandingPolicy $brandingPolicy,
        private readonly LayoutService $layoutService,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
        private readonly ?SetupProgressService $setupProgress = null,
        private ?TcfVendorCatalog $vendorCatalog = null,
    ) {}

    /** The vendor list the selection is checked against. */
    public function tcfCatalog(): TcfVendorCatalog
    {
        return $this->vendorCatalog ??= new TcfVendorCatalog();
    }

    // ── Read ────────────────────────────────────────────────

    /**
     * The site's banners and the settings of the one being edited, in the
     * flat shape the editors work on.
     *
     * @return array{
     *     banners: list<array<string, mixed>>,
     *     bannerRows: list<array{id: int, law: string, name: string}>,
     *     selectedIndex: int,
     *     siteBannerId: int,
     *     templateId: int,
     *     selectedLaw: string|null,
     *     bannerSettings: array<string, mixed>,
     *     canRemoveBranding: bool,
     *     gpcHonoured: bool,
     *     gpp: bool
     * }
     */
    public function read(int $siteId, int $requestedBannerId, SiteActor $actor): array
    {
        $banners = $this->bannerRepo->getSiteBannerSettings($siteId);

        // A site with two laws has one banner row per law, each generating its
        // own config. The editor edits the row asked for, defaulting to the
        // first (GDPR before CCPA, as the repository orders them).
        $bannerRows = [];
        foreach ($banners as $row) {
            $bannerRows[] = [
                'id' => (int) $row['id'],
                'law' => self::rowLaw($row),
                'name' => (string) ($row['template_name'] ?? ''),
            ];
        }

        $selectedIndex = 0;
        foreach ($banners as $index => $row) {
            if ((int) $row['id'] === $requestedBannerId) {
                $selectedIndex = $index;
                break;
            }
        }

        // Parse JSON settings for the selected banner
        $bannerSettings = [];
        $siteBannerId = 0;
        $templateId = 0;
        if (!empty($banners)) {
            $banner = $banners[$selectedIndex];
            $siteBannerId = (int) $banner['id'];
            $templateId = (int) ($banner['banner_template_id'] ?? 0);
            $bannerSettings = [
                'id' => $siteBannerId,
                'template_id' => $templateId ?: null,
                'general' => self::parseJson($banner['general_setting'] ?? ''),
                'layout' => self::parseJson($banner['layout_setting'] ?? ''),
                // Flattened below, once the row's law is known.
                'content' => self::parseJson($banner['content_setting'] ?? ''),
                'colors' => BannerColors::flatten(self::parseJson($banner['color_setting'] ?? '')),
                'custom_css' => $banner['custom_css'] ?? '',
                'layout_key' => $banner['layout_key'] ?? 'gdpr/classic',
                'custom_layout_id' => $banner['custom_layout_id'] ?? null,
                'updated_at' => $banner['updated_at'] ?? '',
            ];
        }

        $selectedLaw = $bannerRows !== [] ? $bannerRows[$selectedIndex]['law'] : null;

        // The editors work on content flat; a banner imported from v1 stores it
        // nested. Without this its toggles all read as off and the next save
        // switched them off on the live banner.
        if ($bannerSettings !== []) {
            $bannerSettings['content'] = $this->withImageLinks(
                BannerContent::flatten($bannerSettings['content'], $selectedLaw === 'ccpa' ? 'ccpa' : 'gdpr'),
            );
        }

        return [
            'banners' => $banners,
            'bannerRows' => $bannerRows,
            'selectedIndex' => $selectedIndex,
            'siteBannerId' => $siteBannerId,
            'templateId' => $templateId,
            'selectedLaw' => $selectedLaw,
            'bannerSettings' => $bannerSettings,
            // Whether the branding toggle is offered at all. Same predicate as
            // the save and script generation, so the control shown and the
            // banner served cannot disagree.
            'canRemoveBranding' => $this->brandingPolicy->canRemoveBrandingForSite($siteId, $actor->userId),
            // Whether the editors say that Global Privacy Control is on: only
            // where the site's script acts on it.
            'gpcHonoured' => \in_array($selectedLaw, ['ccpa', 'gdpr_ccpa'], true) && $this->scriptService->usOptOut($siteId),
            // The site's stored IAB GPP switch, whatever its plan serves.
            'gpp' => $this->scriptService->gpp($siteId),
        ];
    }

    /**
     * The law a banner row is for. `cookie_laws` is a plain string on the
     * seeded templates and JSON ({"gdpr":1,…}) on legacy-imported ones, the
     * same two shapes ScriptGenerationService::normalizeCookieLaws() reads.
     *
     * @param array<string, mixed> $row
     */
    public static function rowLaw(array $row): string
    {
        $raw = (string) ($row['consent_type'] ?? '');
        if (\in_array($raw, ['gdpr', 'ccpa', 'gdpr_ccpa'], true)) {
            return $raw;
        }

        $decoded = json_decode($raw, true);
        if (\is_array($decoded)) {
            $hasGdpr = !empty($decoded['gdpr']);
            $hasCcpa = !empty($decoded['ccpa']);
            if ($hasGdpr && $hasCcpa) {
                return 'gdpr_ccpa';
            }
            if ($hasCcpa) {
                return 'ccpa';
            }
        }

        return 'gdpr';
    }

    // ── Save ────────────────────────────────────────────────

    /**
     * Save banner settings for one banner of the site, or every banner of
     * it when `apply_to` is `all`.
     *
     * The body takes any combination of `general_setting`, `layout_setting`,
     * `content_setting`, `color_setting` (objects), `custom_css`,
     * `layout_key`, `custom_layout_id`, `site_settings` and `apply_to`.
     *
     * @param array<string, mixed> $body
     * @return array{
     *     script_url: string,
     *     template_cleared: bool,
     *     plan_locked: list<string>,
     *     script_generated: bool,
     *     script_error: string
     * }
     *
     * @throws BannerRuleException when a rule refuses the save; nothing is written
     */
    public function update(int $siteId, int $bannerId, array $body, SiteActor $actor): array
    {
        if ($bannerId <= 0) {
            throw new BannerRuleException('Invalid banner ID', 400);
        }

        // Build update data from JSON setting sections
        $data = [];
        $settingSections = ['general_setting', 'layout_setting', 'content_setting', 'color_setting'];

        // The logo and revisit icon links end up in <img src='…'>; one that
        // could break out of it is refused, so the editor can say why instead
        // of the link silently disappearing. Checked before the plan rule
        // below, so an unsafe link is refused on every plan.
        if (isset($body['content_setting']) && is_array($body['content_setting'])) {
            foreach ([BannerImageUrl::LOGO => 'Logo URL', BannerImageUrl::REVISIT_ICON => 'Revisit icon URL'] as $key => $label) {
                if (!array_key_exists($key, $body['content_setting'])) {
                    continue;
                }
                $url = is_string($body['content_setting'][$key]) ? trim($body['content_setting'][$key]) : '';
                if (!BannerImageUrl::isSafe($url)) {
                    throw new BannerRuleException($label . ' is not a usable image link', 422, [$key => 'Use a link to an image, without spaces, quotes or brackets.']);
                }
                $body['content_setting'][$key] = $url;
            }
        }

        // Strip disable_branding unless this site is entitled to remove it —
        // by plan, or by being inside an approved agency's book. One predicate,
        // shared with the banner editor and script generation, so the toggle
        // a customer is shown and the branding they actually get can never
        // disagree.
        //
        // The own logo and the own floating button icon are behind the same
        // predicate: a plan that cannot remove the branding cannot replace the
        // Conzent logo either. A posted link is dropped and reported, the
        // stored one is kept (the save merges over it), and the script does
        // not serve it (see ScriptGenerationService).
        $planLocked = [];
        $canBrand = null;
        $brandingAllowed = function () use (&$canBrand, $siteId, $actor): bool {
            return $canBrand ??= $this->brandingPolicy->canRemoveBrandingForSite($siteId, $actor->userId);
        };
        if (isset($body['content_setting']) && is_array($body['content_setting'])) {
            if (!$brandingAllowed()) {
                unset($body['content_setting']['disable_branding']);
                foreach ([BannerImageUrl::LOGO, BannerImageUrl::REVISIT_ICON] as $key) {
                    if (!array_key_exists($key, $body['content_setting'])) {
                        continue;
                    }
                    $value = $body['content_setting'][$key];
                    unset($body['content_setting'][$key]);
                    if ($value !== '') {
                        $planLocked[] = $key;
                    }
                }
            }
        }

        // Custom CSS is paid, under the same predicate as the
        // branding: on a site that cannot remove the branding a
        // posted stylesheet is dropped (reported when it is not empty), the
        // stored one is kept for an upgrade, and the bundle does not serve it.
        if (\array_key_exists('custom_css', $body) && !$brandingAllowed()) {
            $value = $body['custom_css'];
            unset($body['custom_css']);
            if (\is_string($value) && trim($value) !== '') {
                $planLocked[] = 'custom_css';
            }
        }

        // TCF and advanced Consent Mode are paid features, and so are the two
        // settings that only work with TCF (Google Additional Consent and
        // advertiser consent from the TC string) and the
        // Meta, UET, Clarity and Amazon consent switches. A plan
        // without them cannot set them by posting: a posted value is dropped
        // from the save (reported when it asked for "on"), and the bundle is
        // built without them regardless (see ScriptGenerationService). The
        // value stored before a downgrade stays stored, so an upgrade brings
        // the customer's own choice back: the site columns are only written
        // for posted keys, and the banner's general settings get the row's
        // stored value back below.
        $lockedGeneral = [];
        $locks = [
            ['general_setting', 'iab_support', FreePlanRules::TCF],
            ['general_setting', 'google_additional_consent', FreePlanRules::TCF],
            // The TCF vendor selection goes with TCF.
            ['general_setting', 'allowed_vendors', FreePlanRules::TCF],
            ['general_setting', 'allowed_google_vendors', FreePlanRules::TCF],
            ['site_settings', 'tag_fire_enabled', FreePlanRules::ADVANCED_CONSENT_MODE],
            ['site_settings', 'advertiser_consent_mode', FreePlanRules::TCF],
            // Not a site column: a switch of its own, written below.
            ['site_settings', 'gpp', FreePlanRules::GPP],
            // Meta, Microsoft UET, Microsoft Clarity and Amazon consent: one
            // paid key for the four.
            ...array_map(
                static fn (string $key): array => ['site_settings', $key, FreePlanRules::AD_PLATFORM_CONSENT],
                FreePlanRules::AD_PLATFORM_SWITCHES,
            ),
        ];
        $allowed = [];
        foreach ($locks as [$section, $key, $feature]) {
            if (!isset($body[$section]) || !\is_array($body[$section])) {
                continue;
            }
            $allowed[$feature] ??= $this->allowsFeature($siteId, $actor, $feature);
            if ($allowed[$feature]) {
                continue;
            }
            // Whether posted or not (the page does not post a locked
            // setting), the stored general value is carried over.
            if ($section === 'general_setting') {
                $lockedGeneral[] = $key;
            }
            if (!\array_key_exists($key, $body[$section])) {
                continue;
            }
            $value = $body[$section][$key];
            unset($body[$section][$key]);
            if (!empty($value)) {
                $planLocked[] = $key;
            }
        }

        // The TCF vendor selection: only ids on the shipped vendor list are
        // kept (live IAB vendors, Google ATP providers); anything else is
        // dropped. An empty list means every vendor. The editors post general
        // settings whole, so a save that does not post the selection keeps
        // the stored one (below), rather than switching a site back to all.
        $vendorKeys = [];
        if (isset($body['general_setting']) && \is_array($body['general_setting'])) {
            foreach (self::TCF_VENDOR_KEYS as $key => $filter) {
                if (!\array_key_exists($key, $body['general_setting'])) {
                    $vendorKeys[] = $key;
                    continue;
                }
                $posted = TcfVendorCatalog::normaliseIds($body['general_setting'][$key]);
                if ($posted !== [] && !$this->tcfCatalog()->isAvailable()) {
                    throw new BannerRuleException('The vendor list is not available right now', 503, [
                        $key => 'The vendor list could not be read. Try again in a moment.',
                    ]);
                }
                $body['general_setting'][$key] = $posted === [] ? [] : $this->tcfCatalog()->{$filter}($posted);
            }
        }

        // The layout key becomes a file path when the script is generated, so
        // only a layout from the registry is stored. Null or empty clears it
        // (the page sends null when a custom layout is chosen).
        if (array_key_exists('layout_key', $body)) {
            $layoutKey = $body['layout_key'];
            if ($layoutKey === '') {
                $body['layout_key'] = null;
            } elseif ($layoutKey !== null && (!\is_string($layoutKey) || !$this->layoutService->isSystemLayoutKey($layoutKey))) {
                throw new BannerRuleException('Unknown layout', 422, ['layout_key' => 'Choose one of the listed layouts.']);
            }
        }

        // A custom layout is one of this site's own.
        $customLayoutBase = null;
        if ((int) ($body['custom_layout_id'] ?? 0) > 0) {
            $customLayout = $this->layoutService->getCustomLayout((int) $body['custom_layout_id']);
            if ($customLayout === null || (int) ($customLayout['site_id'] ?? 0) !== $siteId) {
                throw BannerRuleException::notFound('Layout');
            }
            $customLayoutBase = (string) ($customLayout['base_layout_key'] ?? '');
        }

        // A site with two laws has one banner row per law. The editor edits
        // the row asked for, or every row of the site when it is set to both.
        // Either way the id asked for must be one of this site's banners.
        $applyToAll = ($body['apply_to'] ?? 'row') === 'all';
        $targets = [];
        $bannerOfSite = false;
        foreach ($this->bannerRepo->getSiteBannerSettings($siteId) as $row) {
            if ((int) ($row['id'] ?? 0) === $bannerId) {
                $bannerOfSite = true;
            }
            if ($applyToAll || (int) ($row['id'] ?? 0) === $bannerId) {
                $targets[] = $row;
            }
        }
        if (!$bannerOfSite) {
            throw BannerRuleException::notFound('Banner');
        }

        // A layout belongs to one law. The banner being edited must get one of
        // its own law; the other law's banner, reached by "both", keeps its own
        // layout (a CCPA layout on a GDPR banner has no Accept or Reject).
        $postedLayout = array_key_exists('layout_key', $body) || array_key_exists('custom_layout_id', $body);
        $postedLayoutLaw = (int) ($body['custom_layout_id'] ?? 0) > 0
            ? LayoutLaw::ofLayoutKey($customLayoutBase)
            : LayoutLaw::ofLayoutKey(\is_string($body['layout_key'] ?? null) ? $body['layout_key'] : null);
        $layoutFits = static fn (array $row): bool => $postedLayoutLaw === null
            || $postedLayoutLaw === LayoutLaw::ofBanner((string) ($row['consent_type'] ?? ''));
        if ($postedLayout) {
            foreach ($targets as $row) {
                if ((int) ($row['id'] ?? 0) === $bannerId && !$layoutFits($row)) {
                    throw new BannerRuleException('Layout does not match this banner', 422, [
                        'layout_key' => 'Choose a layout made for this banner\'s law.',
                    ]);
                }
            }
        }

        // Colours end up unescaped in the banner's markup and stylesheet; only
        // real colour values are stored.
        if (isset($body['color_setting']) && is_array($body['color_setting'])) {
            $body['color_setting'] = ColorValue::sanitizeTree($body['color_setting']);
        }

        foreach ($settingSections as $section) {
            if (isset($body[$section]) && is_array($body[$section])) {
                $data[$section] = json_encode($body[$section], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
        }

        // custom_css is stored as a plain string column, not JSON-encoded
        if (isset($body['custom_css']) && is_string($body['custom_css'])) {
            $data['custom_css'] = $body['custom_css'];
        }

        // Layout selection
        if (array_key_exists('layout_key', $body)) {
            $data['layout_key'] = $body['layout_key'];
        }
        if (array_key_exists('custom_layout_id', $body)) {
            $data['custom_layout_id'] = $body['custom_layout_id'];
        }

        if ($data === [] && !isset($body['site_settings'])) {
            throw new BannerRuleException('No settings to update', 422);
        }

        // Save site-level settings (advanced section)
        $gppChangedTo = null;
        if (isset($body['site_settings']) && is_array($body['site_settings'])) {
            $siteData = [];
            foreach (self::SITE_FIELDS as $field) {
                if (array_key_exists($field, $body['site_settings'])) {
                    $siteData[$field] = $body['site_settings'][$field];
                }
            }

            // GTM: the rule of updateGtm() (GtmSettings), so the dashboard and
            // the Shopify app's GTM card accept the same values. An empty
            // value clears it; a refusal throws before anything is written.
            if (array_key_exists('gtm_container_id', $siteData)) {
                $siteData['gtm_container_id'] = GtmSettings::fromInput($siteData['gtm_container_id'], null)->containerId;
            }
            if (array_key_exists('gtm_data_layer', $siteData)) {
                $siteData['gtm_data_layer'] = GtmSettings::fromInput(null, $siteData['gtm_data_layer'])->dataLayer;
            }

            if (isset($siteData['cookie_samesite'])) {
                $sameSite = strtolower((string) $siteData['cookie_samesite']);
                $siteData['cookie_samesite'] = \in_array($sameSite, ['lax', 'strict', 'none'], true) ? $sameSite : 'lax';
            }

            // Handle renew_user_consent action
            if (!empty($body['site_settings']['renew_user_consent'])) {
                $siteData['renew_user_consent_at'] = date('Y-m-d H:i:s');
            }

            if ($siteData !== []) {
                $this->siteRepo->updateSiteSettings($siteId, $siteData);
            }

            if (\array_key_exists('gpp', $body['site_settings'])) {
                $gpp = \in_array($body['site_settings']['gpp'], [1, '1', true], true);
                if ($this->scriptService->setGpp($siteId, $gpp)) {
                    $gppChangedTo = $gpp;
                }
            }
        }

        if ($data !== []) {
            foreach ($targets as $row) {
                $rowData = $data;

                if (!$layoutFits($row)) {
                    unset($rowData['layout_key'], $rowData['custom_layout_id']);
                    if ($rowData === []) {
                        continue;
                    }
                }

                // The editor posts only the settings it shows, flat. A banner
                // imported from v1 stores far more than that, nested, so a bare
                // replace dropped everything the editor does not show —
                // including whether Accept all and Reject all are on. Each row
                // is merged with its OWN stored content, so saving to both laws
                // at once cannot carry one banner's settings onto the other.
                if (isset($body['content_setting']) && is_array($body['content_setting'])) {
                    $stored = json_decode((string) ($row['content_setting'] ?? ''), true) ?: [];
                    $rowData['content_setting'] = json_encode(
                        $stored === [] ? $body['content_setting'] : BannerContent::merge($body['content_setting'], $stored),
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                    );
                }

                // General settings are stored whole, so a key the plan locked
                // would vanish from the row; the row's own stored value is put
                // back, which keeps it stored and not served.
                $carried = array_values(array_unique([...$lockedGeneral, ...$vendorKeys]));
                if ($carried !== [] && isset($rowData['general_setting'])) {
                    $stored = json_decode((string) ($row['general_setting'] ?? ''), true);
                    $general = $body['general_setting'];
                    foreach ($carried as $key) {
                        if (\is_array($stored) && \array_key_exists($key, $stored)) {
                            $general[$key] = $stored[$key];
                        }
                    }
                    $rowData['general_setting'] = json_encode($general, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                }

                $this->bannerRepo->updateBannerSetting((int) $row['id'], $rowData);
            }
        }

        // A template's badge is a compliance promise: if this save switched off
        // one of the settings the template guarantees, the site no longer runs
        // that template and its selection is cleared.
        $templateCleared = $this->clearTemplateIfNonCompliant($body, $siteId);

        // The first save from any channel is setup step 3, "Customise the
        // banner"; kept once. A
        // failure here never costs the merchant the save.
        if ($this->setupProgress !== null) {
            try {
                $this->setupProgress->markCustomised($siteId);
            } catch (\Throwable) {
            }
        }

        // Regenerate the consent script after banner settings change
        $scriptError = '';
        try {
            $scriptGenerated = $this->scriptService->generate($siteId);
        } catch (\Throwable $e) {
            $scriptGenerated = false;
            $scriptError = $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
        }

        // The versioned script URL, so the editor can update the embed code
        $websiteKey = $this->bannerRepo->getWebsiteKeyBySiteId($siteId);
        $scriptUrl = $websiteKey !== '' ? $this->scriptService->getScriptUrl($websiteKey) : '';

        $changedSections = array_keys($data);
        if (isset($body['site_settings'])) {
            $changedSections[] = 'site_settings';
        }
        $this->auditLogService->log(
            userId: $actor->userId,
            action: 'update',
            entityType: 'Banner',
            entityId: $bannerId,
            newValues: [
                'sections' => $changedSections,
                'site_id' => $siteId,
                'banners' => array_map(static fn (array $row): int => (int) $row['id'], $targets),
                ...($gppChangedTo === null ? [] : ['gpp' => $gppChangedTo]),
                'channel' => $actor->channel,
            ],
            ipAddress: $actor->ipAddress,
            userAgent: $actor->userAgent,
        );

        return [
            'script_url' => $scriptUrl,
            'template_cleared' => $templateCleared,
            'plan_locked' => $planLocked,
            'script_generated' => $scriptGenerated,
            'script_error' => $scriptError,
        ];
    }

    /**
     * Save the site's Google Tag Manager container and data layer, then
     * rebuild the consent script so its config carries them (`gtm_id`,
     * `gtm_dl`). An empty container removes GTM from the script.
     *
     * GTM is on every plan, as in the dashboard's banner settings: no plan
     * rule drops it.
     *
     * @return array{gtm_container_id: string|null, gtm_data_layer: string|null, script_generated: bool}
     *
     * @throws BannerRuleException when a value is refused; nothing is written
     */
    public function updateGtm(int $siteId, mixed $containerId, mixed $dataLayer, SiteActor $actor): array
    {
        $gtm = GtmSettings::fromInput($containerId, $dataLayer);

        $this->siteRepo->updateSiteSettings($siteId, [
            'gtm_container_id' => $gtm->containerId,
            'gtm_data_layer' => $gtm->dataLayer,
        ]);

        try {
            $scriptGenerated = $this->scriptService->generate($siteId);
        } catch (\Throwable) {
            $scriptGenerated = false;
        }

        $this->auditLogService->log(
            userId: $actor->userId,
            action: 'update',
            entityType: 'Site',
            entityId: $siteId,
            newValues: [
                'sections' => ['gtm'],
                'gtm_container_id' => $gtm->containerId,
                'gtm_data_layer' => $gtm->dataLayer,
                'channel' => $actor->channel,
            ],
            ipAddress: $actor->ipAddress,
            userAgent: $actor->userAgent,
        );

        return [
            'gtm_container_id' => $gtm->containerId,
            'gtm_data_layer' => $gtm->dataLayer,
            'script_generated' => $scriptGenerated,
        ];
    }

    /**
     * The paid settings this site's plan lets an editor switch on, with the
     * same predicate the save uses, so an editor never offers a switch the
     * save would drop.
     *
     * @return array{tcf: bool, advanced_consent_mode: bool, ad_platform_consent: bool, gpp: bool}
     */
    public function planFeatures(int $siteId, SiteActor $actor): array
    {
        return [
            'tcf' => $this->allowsFeature($siteId, $actor, FreePlanRules::TCF),
            'advanced_consent_mode' => $this->allowsFeature($siteId, $actor, FreePlanRules::ADVANCED_CONSENT_MODE),
            'ad_platform_consent' => $this->allowsFeature($siteId, $actor, FreePlanRules::AD_PLATFORM_CONSENT),
            'gpp' => $this->allowsFeature($siteId, $actor, FreePlanRules::GPP),
        ];
    }

    /**
     * Is a paid feature on for this site? A Shopify site answers from its own
     * plan, every other site from its owner's, exactly as before. No billing
     * wired (the self-hosted edition) means unrestricted.
     */
    private function allowsFeature(int $siteId, SiteActor $actor, string $featureKey): bool
    {
        if ($this->siteEntitlement !== null) {
            return $this->siteEntitlement->allowsFeatureForSite($siteId, $featureKey, $actor->userId);
        }

        return $this->subscriptionService === null
            || $this->subscriptionService->allowsFeature($actor->userId, $featureKey);
    }

    /**
     * Clear the applied template when this save removed one of its compliance
     * guarantees: accept all, reject all, the customize button, the cookie
     * policy link, Google Consent Mode — or, on a TCF template, TCF itself.
     *
     * Only settings PRESENT in the payload count (a partial save must never
     * invalidate), and cosmetic choices deliberately don't: branding, colors,
     * layout, and advanced integrations (Meta, UET, Clarity, ...) leave the
     * template's promise intact.
     *
     * @param array<string, mixed> $body
     */
    private function clearTemplateIfNonCompliant(array $body, int $siteId): bool
    {
        $site = $this->siteRepo->findById($siteId);
        $template = (string) ($site['template_applied'] ?? '');
        if ($template === '') {
            return false;
        }

        $content = \is_array($body['content_setting'] ?? null) ? $body['content_setting'] : [];
        $general = \is_array($body['general_setting'] ?? null) ? $body['general_setting'] : [];
        $siteSettings = \is_array($body['site_settings'] ?? null) ? $body['site_settings'] : [];

        $offInPayload = static function (array $section, string $key): bool {
            return \array_key_exists($key, $section) && !$section[$key];
        };

        $violated = $offInPayload($content, 'accept_all_button')
            || $offInPayload($content, 'reject_all_button')
            || $offInPayload($content, 'customize_button')
            || $offInPayload($content, 'cookie_policy_link')
            || $offInPayload($general, 'gcm_enabled')
            || $offInPayload($general, 'google_consent')
            || $offInPayload($siteSettings, 'gcm_enabled')
            || (str_contains($template, 'tcf') && $offInPayload($general, 'iab_support'));

        if (!$violated) {
            return false;
        }

        $this->siteRepo->updateSiteSettings($siteId, ['template_applied' => '']);

        return true;
    }

    /** @return array<string, mixed> */
    private static function parseJson(mixed $json): array
    {
        $json = (string) $json;
        if ($json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            return \is_array($decoded) ? $decoded : [];
        } catch (\JsonException) {
            return [];
        }
    }

    /**
     * The logo and revisit icon links as flat content keys, which is how the
     * editors edit and save them. An imported banner keeps them nested, and
     * the editors save content flat, so without this the first save of such
     * a banner dropped its logo.
     *
     * @param array<string, mixed> $content
     * @return array<string, mixed>
     */
    private function withImageLinks(array $content): array
    {
        $content[BannerImageUrl::LOGO] = BannerImageUrl::fromContent($content, BannerImageUrl::LOGO);
        $content[BannerImageUrl::REVISIT_ICON] = BannerImageUrl::fromContent($content, BannerImageUrl::REVISIT_ICON);

        return $content;
    }
}
