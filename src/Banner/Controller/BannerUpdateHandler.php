<?php

declare(strict_types=1);

namespace OCI\Banner\Controller;

use OCI\Admin\Service\AuditLogService;
use OCI\Banner\Exception\BannerRuleException;
use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Banner\Service\BannerSettingsService;
use OCI\Banner\Service\BrandingPolicy;
use OCI\Banner\Service\LayoutService;
use OCI\Banner\Service\ScriptGenerationService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Monetization\Service\PricingService;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\SiteActor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * PUT /app/banners/{id} — Update banner settings.
 *
 * Accepts JSON body with any combination of:
 *   general_setting, layout_setting, content_setting, color_setting
 * Each is stored as a JSON-encoded string in the oci_site_banners table.
 *
 * The handler proves the signed-in user owns the site; the rules of the save
 * live in {@see BannerSettingsService}, shared with the Shopify admin's API.
 *
 * Mirrors legacy: action.php → update_banner_setting
 */
final class BannerUpdateHandler implements RequestHandlerInterface
{
    private readonly BannerSettingsService $settings;

    public function __construct(
        BannerRepositoryInterface $bannerRepo,
        private readonly SiteRepositoryInterface $siteRepo,
        ScriptGenerationService $scriptService,
        AuditLogService $auditLogService,
        BrandingPolicy $brandingPolicy,
        LayoutService $layoutService,
        ?PricingService $pricingService = null,
        ?SubscriptionService $subscriptionService = null,
        ?BannerSettingsService $settings = null,
    ) {
        // The container passes the shared service (with the per-site
        // entitlement in the cloud edition); without one, the same rules are
        // built from this handler's own dependencies.
        $this->settings = $settings ?? new BannerSettingsService(
            $bannerRepo,
            $siteRepo,
            $scriptService,
            $auditLogService,
            $brandingPolicy,
            $layoutService,
            $subscriptionService,
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::error('Unauthorized', 401);
        }

        $userId = (int) $user['id'];
        $bannerId = (int) $request->getAttribute('id');

        if ($bannerId <= 0) {
            return ApiResponse::error('Invalid banner ID', 400);
        }

        $body = (array) $request->getParsedBody();

        $siteId = (int) ($body['site_id'] ?? 0);
        if ($siteId <= 0) {
            return ApiResponse::error('site_id is required', 422);
        }

        if (!$this->siteRepo->belongsToUser($siteId, $userId)) {
            return ApiResponse::error('Site not found', 404);
        }

        $actor = SiteActor::dashboardUser(
            $userId,
            $request->getServerParams()['REMOTE_ADDR'] ?? null,
            $request->getHeaderLine('User-Agent') ?: null,
        );

        try {
            $result = $this->settings->update($siteId, $bannerId, $body, $actor);
        } catch (BannerRuleException $e) {
            return ApiResponse::error($e->getMessage(), $e->status, $e->errors);
        }

        $response = [
            'message' => 'Banner settings saved',
            'script_url' => $result['script_url'],
        ];

        if ($result['template_cleared']) {
            $response['template_cleared'] = true;
        }

        if ($result['plan_locked'] !== []) {
            // The page says once, in the settings, what the free plan leaves out.
            $response['plan_locked'] = $result['plan_locked'];
        }

        if (!$result['script_generated']) {
            $response['warning'] = 'Settings saved but script regeneration failed.' .
                ($result['script_error'] !== '' ? ' Error: ' . $result['script_error'] : ' Check server logs.');
        }

        return ApiResponse::success($response);
    }
}
