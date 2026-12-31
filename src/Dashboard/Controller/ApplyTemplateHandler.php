<?php

declare(strict_types=1);

namespace OCI\Dashboard\Controller;

use OCI\Banner\Exception\BannerRuleException;
use OCI\Banner\Service\TemplateApplyService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\SiteActor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /app/dashboard/apply-template — Apply a compliance template.
 *
 * Proves the site is the signed-in user's, then hands the template to
 * {@see TemplateApplyService}, which holds the rules (the same ones the
 * Shopify admin's setup step 1 uses).
 *
 * Mirrors legacy: dashboard.php template wizard.
 */
final class ApplyTemplateHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly TemplateApplyService $templates,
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

        if (!$this->siteRepo->belongsToUser($siteId, $userId)) {
            return ApiResponse::error('Site not found', 404);
        }

        $actor = SiteActor::dashboardUser(
            $userId,
            $request->getServerParams()['REMOTE_ADDR'] ?? null,
            $request->getHeaderLine('User-Agent') ?: null,
        );

        try {
            return ApiResponse::success($this->templates->apply($siteId, $template, $actor));
        } catch (BannerRuleException $e) {
            return ApiResponse::error($e->getMessage(), $e->status, $e->errors);
        }
    }
}
