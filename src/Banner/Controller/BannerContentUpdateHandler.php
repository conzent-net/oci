<?php

declare(strict_types=1);

namespace OCI\Banner\Controller;

use OCI\Admin\Service\AuditLogService;
use OCI\Banner\Exception\BannerRuleException;
use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Banner\Service\BannerContentService;
use OCI\Banner\Service\BannerSettingsService;
use OCI\Banner\Service\ScriptGenerationService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Site\Service\SiteAccess;
use OCI\Site\Service\SiteActor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /app/banners/content — Save banner content translations.
 *
 * Accepts JSON: { site_banner_id, language_id, fields: { field_id: value, ... } }
 *
 * The handler proves the signed-in user owns the site; the save itself is
 * {@see BannerContentService}, shared with the Shopify admin's API.
 */
final class BannerContentUpdateHandler implements RequestHandlerInterface
{
    private readonly BannerContentService $content;

    public function __construct(
        private readonly SiteAccess $siteAccess,
        BannerRepositoryInterface $bannerRepo,
        ScriptGenerationService $scriptService,
        AuditLogService $auditLogService,
        ?BannerContentService $content = null,
        private readonly ?BannerSettingsService $settings = null,
    ) {
        $this->content = $content ?? new BannerContentService($bannerRepo, $scriptService, $auditLogService);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var array<string, mixed>|null $user */
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::json(['success' => false, 'error' => 'Unauthorized'], 401);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $siteBannerId = (int) ($body['site_banner_id'] ?? 0);
        $languageId = (int) ($body['language_id'] ?? 0);
        $fields = (array) ($body['fields'] ?? []);
        $siteId = (int) ($body['site_id'] ?? 0);

        if ($siteBannerId === 0 || $languageId === 0 || $siteId === 0) {
            return ApiResponse::json(['success' => false, 'error' => 'Missing required fields'], 422);
        }

        if (!$this->siteAccess->owns($user, $siteId)) {
            return ApiResponse::json(['success' => false, 'error' => 'Not found'], 404);
        }

        $actor = SiteActor::dashboardUser(
            (int) $user['id'],
            $request->getServerParams()['REMOTE_ADDR'] ?? null,
            $request->getHeaderLine('User-Agent') ?: null,
        );

        // The IAB TCF texts come with TCF, by the same predicate as the TCF
        // switch; without it they are dropped and reported. No settings
        // service wired (the self-hosted edition) means unrestricted.
        $iabAllowed = $this->settings === null || $this->settings->planFeatures($siteId, $actor)['tcf'];

        try {
            $planLocked = $this->content->saveTexts($siteId, $siteBannerId, $languageId, $fields, ($body['apply_to'] ?? 'row') === 'all', $actor, $iabAllowed);
        } catch (BannerRuleException $e) {
            return ApiResponse::json(['success' => false, 'error' => $e->getMessage()], $e->status);
        }

        return ApiResponse::json(['success' => true, 'plan_locked' => $planLocked]);
    }
}
