<?php

declare(strict_types=1);

namespace OCI\Dashboard\Controller;

use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Banner\Service\BannerContent;
use OCI\Banner\Service\ScriptGenerationService;
use OCI\Banner\Service\SettingTemplateService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Site\Repository\SiteRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * POST /app/dashboard/apply-template — Apply a compliance template.
 *
 * Sets banner general/content settings and site-level flags based on the
 * chosen template (basic, advanced, basic_tcf, advanced_tcf).
 *
 * Mirrors legacy: dashboard.php template wizard.
 */
final class ApplyTemplateHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly BannerRepositoryInterface $bannerRepo,
        private readonly ScriptGenerationService $scriptService,
        private readonly SettingTemplateService $templates,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::error('Unauthorized', 401);
        }

        $userId = (int) $user['id'];
        $body = (array) $request->getParsedBody();

        $siteId = (int) ($body['site_id'] ?? 0);
        $template = (string) ($body['template'] ?? '');

        if ($siteId <= 0) {
            return ApiResponse::error('site_id is required', 422);
        }

        if (!$this->templates->exists($template)) {
            return ApiResponse::error(
                'Invalid template. Must be one of: ' . implode(', ', $this->templates->keys()),
                422,
            );
        }

        if (!$this->siteRepo->belongsToUser($siteId, $userId)) {
            return ApiResponse::error('Site not found', 404);
        }

        // Load site to get privacy_policy_url for cookie_policy_url field
        $site = $this->siteRepo->findById($siteId);

        // Get the site's GDPR banner record
        $banners = $this->bannerRepo->getSiteBannerSettings($siteId);
        if (empty($banners)) {
            return ApiResponse::error('No banner configured for this site', 422);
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
        // definitions in config/banner-templates.php, so this handler and the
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
        $templateContent = BannerContent::shapedLike([
            'accept_all_button' => true,
            'reject_all_button' => true,
            'customize_button' => true,
            'close_button' => false,
            'cookie_policy_link' => true,
            'floating_button' => true,
            'button_position' => BannerContent::flatten($existingContent)['button_position'] ?? 'right',
            'show_google_privacy_policy' => true,
            'google_privacy_url' => $googlePrivacyUrl,
        ], $existingContent);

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

        return ApiResponse::success($response);
    }
}
