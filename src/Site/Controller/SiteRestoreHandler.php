<?php

declare(strict_types=1);

namespace OCI\Site\Controller;

use OCI\Banner\Service\ScriptGenerationService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\ShopifySiteGuard;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /app/sites/{id}/restore — Restore a soft-deleted site.
 *
 * Sets status back to 'active' and clears deleted_at; a site suspended as
 * never paid stays suspended.
 * Regenerates the consent script so the banner works again.
 * Mirrors legacy: action.php → restore_website
 */
final class SiteRestoreHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepository,
        private readonly ScriptGenerationService $scriptService,
        private readonly ShopifySiteGuard $shopifyGuard,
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

        if (!$this->siteRepository->belongsToUser($siteId, $userId)) {
            return ApiResponse::error('Site not found', 404);
        }

        // Restoring sets the site active: for a Shopify store that is the
        // app's install, not a web-app action.
        $refusal = $this->shopifyGuard->refusal($siteId, ShopifySiteGuard::CHANGE_STATUS);
        if ($refusal !== null) {
            return ApiResponse::error($refusal, 403);
        }

        // A site suspended as never paid comes back still suspended (see
        // SiteRepository::restore); the rebuild then writes its empty script.
        $this->siteRepository->restore($siteId);

        // Regenerate the consent script for the restored status
        $this->scriptService->generate($siteId);

        $site = $this->siteRepository->findById($siteId);
        if (($site['suspended_reason'] ?? null) === 'never_paid') {
            return ApiResponse::success([
                'message' => 'Site restored. It stays disabled because the subscription was never paid. Choose a plan to turn it back on.',
                'status' => (string) ($site['status'] ?? 'suspended'),
            ]);
        }

        return ApiResponse::success(['message' => 'Site restored']);
    }
}
