<?php

declare(strict_types=1);

namespace OCI\Banner\Service;

use OCI\Banner\Exception\BannerRuleException;
use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\SiteActor;
use Psr\Log\LoggerInterface;

/**
 * Applies one of the compliance templates (basic, advanced, basic_tcf,
 * advanced_tcf) to a site: banner general and content settings, site-level
 * flags, the cookie policy link, the script.
 *
 * Shared by the dashboard (ApplyTemplateHandler) and the Shopify admin's
 * setup step 1. The rules
 * moved here unchanged from the dashboard handler; the caller has already
 * proven the site is the actor's.
 *
 * The rules, in order:
 *
 * 1. The template must exist.
 * 2. Advanced and TCF templates are refused without the paid feature, asked
 *    per site ({@see SiteEntitlement::allowsFeatureForSite()}), so a Shopify
 *    store reads its own plan and every other site its account's.
 * 3. The site must have a banner.
 * 4. General and content settings are merged over what is stored, never
 *    replaced, and content keeps the shape the banner stores (OCI issue 15).
 * 5. The site flags and `template_applied` are set.
 * 6. The cookie policy link is set from the site's privacy policy URL.
 * 7. The script is rebuilt; a failure is reported, not thrown.
 *
 * Mirrors legacy: dashboard.php template wizard.
 */
final class TemplateApplyService
{
    /**
     * The banner content every compliance template sets, flat, as the banner
     * page names the keys: Accept All, Reject All and Customize, no close
     * button, the cookie policy link, the revisit button and Google's privacy
     * policy in the preference center.
     *
     * A new site's GDPR banner starts from this too ({@see self::newGdprBannerContent()}),
     * so it shows the same buttons as the free Basic template before anyone
     * picks one.
     */
    public const TEMPLATE_CONTENT = [
        'accept_all_button' => true,
        'reject_all_button' => true,
        'customize_button' => true,
        'close_button' => false,
        'cookie_policy_link' => true,
        'floating_button' => true,
        'button_position' => 'right',
        'show_google_privacy_policy' => true,
        'google_privacy_url' => 'https://business.safety.google/privacy',
    ];

    /**
     * The content_setting a new GDPR banner is created with: the template
     * content above, stored flat as the banner page saves it. The site's
     * `template_applied` stays empty, so the dashboard still offers the
     * template choice.
     *
     * @return array<string, mixed>
     */
    public static function newGdprBannerContent(): array
    {
        return self::TEMPLATE_CONTENT;
    }

    public function __construct(
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly BannerRepositoryInterface $bannerRepo,
        private readonly ScriptGenerationService $scriptService,
        private readonly SettingTemplateService $templates,
        private readonly LoggerInterface $logger,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
    ) {}

    /**
     * @return array{message: string, template: string, script_generated: bool, warning?: string}
     *
     * @throws BannerRuleException when a rule refuses the template; nothing is written
     */
    public function apply(int $siteId, string $template, SiteActor $actor): array
    {
        if (!$this->templates->exists($template)) {
            throw new BannerRuleException(
                'Invalid template. Must be one of: ' . implode(', ', $this->templates->keys()),
                422,
            );
        }

        // The advanced and TCF templates are paid features. The page shows
        // them disabled on the free plan; this is the server-side refusal.
        if (!$this->allowsTemplate($siteId, $template, $actor)) {
            throw new BannerRuleException('This template comes with a paid plan.', 403, ['template' => 'plan']);
        }

        // Load site to get privacy_policy_url for cookie_policy_url field
        $site = $this->siteRepo->findById($siteId);

        // Get the site's GDPR banner record
        $banners = $this->bannerRepo->getSiteBannerSettings($siteId);
        if (empty($banners)) {
            throw new BannerRuleException('No banner configured for this site', 422);
        }

        $banner = reset($banners);
        $bannerId = (int) $banner['id'];

        // Decode existing settings to merge (preserve any user customizations not covered by template)
        $existingGeneral = [];
        if (!empty($banner['general_setting'])) {
            $decoded = json_decode((string) $banner['general_setting'], true);
            if (\is_array($decoded)) {
                $existingGeneral = $decoded;
            }
        }

        $existingContent = [];
        if (!empty($banner['content_setting'])) {
            $decoded = json_decode((string) $banner['content_setting'], true);
            if (\is_array($decoded)) {
                $existingContent = $decoded;
            }
        }

        // General and site-level settings come from the shared template
        // definitions in config/banner-templates.php, so this service and the
        // agency template store cannot disagree about what a template means.
        $generalSettings = $this->templates->mergeGeneral($template, $existingGeneral);

        // Content settings — always store in nested format for script generation consistency.
        // Preserve user's existing google_privacy_url if set.
        $googlePrivacyUrl = $existingContent['google_privacy_url']
            ?? $existingContent['gdpr']['preference_center']['google_privacy_url']
            ?? 'https://business.safety.google/privacy';

        // The template's settings, named as the banner page names them, then
        // written in the shape this banner already stores: flat for content
        // the page saved, inside the law wrapper for an imported banner. It
        // used to be written in both shapes at once (flat keys plus a gdpr
        // wrapper), and over flat content that left a mix the generator read
        // as "wrapper only": branding came back and the custom logo and
        // revisit icon were ignored (OCI issue 15).
        $templateContent = BannerContent::shapedLike(array_replace(self::TEMPLATE_CONTENT, [
            'button_position' => BannerContent::flatten($existingContent)['button_position'] ?? self::TEMPLATE_CONTENT['button_position'],
            'google_privacy_url' => $googlePrivacyUrl,
        ]), $existingContent);

        // Merge over what is already there, do NOT replace it. This used to
        // hand the fresh literal above straight to the repository, discarding
        // every content_setting key the template does not mention —
        // `disable_branding` among them, so an agency lost its white-label
        // every time anyone applied a template. See SettingTemplateService.
        $contentSettings = $this->templates->mergeContent($existingContent, $templateContent);

        // Update banner settings
        $bannerData = [
            'general_setting' => json_encode($generalSettings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'content_setting' => json_encode($contentSettings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
        $this->bannerRepo->updateBannerSetting($bannerId, $bannerData);

        // Update site-level settings (include banner_delay_ms default)
        $siteData = ['template_applied' => $template] + $this->templates->siteSettings($template);
        $this->siteRepo->updateSiteSettings($siteId, $siteData);

        // Set cookie_policy_url in banner field translations if site has a privacy policy
        $privacyPolicyUrl = (string) ($site['privacy_policy_url'] ?? '');
        if ($privacyPolicyUrl !== '') {
            $this->bannerRepo->setCookiePolicyUrl($bannerId, $siteId, $privacyPolicyUrl);
        }

        // Regenerate consent script
        $scriptGenerated = false;
        $scriptError = null;
        try {
            $scriptGenerated = $this->scriptService->generate($siteId);
        } catch (\Throwable $e) {
            $scriptError = $e->getMessage();
            $this->logger->error('Script generation failed after template apply', [
                'site_id' => $siteId,
                'template' => $template,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        if (!$scriptGenerated && $scriptError === null) {
            $scriptError = 'Script generation returned false — check site status and banner config';
            $this->logger->warning('Script generation returned false after template apply', [
                'site_id' => $siteId,
                'template' => $template,
            ]);
        }

        $response = [
            'message' => 'Template "' . $template . '" applied successfully',
            'template' => $template,
            'script_generated' => $scriptGenerated,
        ];

        if ($scriptError !== null) {
            $response['warning'] = 'Template applied but script generation failed: ' . $scriptError;
        }

        return $response;
    }

    /**
     * Whether the site's plan carries every paid feature the template needs.
     */
    public function allowsTemplate(int $siteId, string $template, SiteActor $actor): bool
    {
        foreach (self::featuresFor($template) as $feature) {
            if (!$this->allowsFeature($siteId, $actor, $feature)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The paid features a template needs: advanced Consent Mode for the
     * advanced ones, TCF for the TCF ones.
     *
     * @return list<string>
     */
    public static function featuresFor(string $template): array
    {
        $needs = [];
        if (str_contains($template, 'advanced')) {
            $needs[] = FreePlanRules::ADVANCED_CONSENT_MODE;
        }
        if (str_contains($template, 'tcf')) {
            $needs[] = FreePlanRules::TCF;
        }

        return $needs;
    }

    /**
     * The per-site plan answer when the entitlement is wired (cloud), the
     * account's otherwise; no billing at all (self-hosted) allows everything,
     * as the dashboard handler did without its subscription service.
     */
    private function allowsFeature(int $siteId, SiteActor $actor, string $featureKey): bool
    {
        if ($this->siteEntitlement !== null) {
            return $this->siteEntitlement->allowsFeatureForSite($siteId, $featureKey, $actor->userId);
        }

        return $this->subscriptionService === null
            || $this->subscriptionService->allowsFeature($actor->userId, $featureKey);
    }
}
