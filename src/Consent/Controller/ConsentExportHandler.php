<?php

declare(strict_types=1);

namespace OCI\Consent\Controller;

use Nyholm\Psr7\Response;
use OCI\Consent\Service\ConsentLogService;
use OCI\Dashboard\Service\DashboardService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Monetization\Service\SubscriptionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /consents/export — Download the consent log as CSV.
 *
 * Honours the same status/date filters as the list page. This is the
 * proof-of-consent path: a supervisory-authority request for the underlying
 * records must be servable without direct database access. The file itself
 * is {@see ConsentLogService::exportCsv()}, shared with the Shopify admin.
 */
final class ConsentExportHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly ConsentLogService $consentLog,
        private readonly DashboardService $dashboardService,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::redirect('/login');
        }

        // An uninstalled Shopify store's log stays exportable until the erase.
        $resolved = $this->dashboardService->resolveConsentLogSiteId($user, $request->getCookieParams());
        if (isset($resolved['redirect'])) {
            return ApiResponse::redirect($resolved['redirect']);
        }
        $siteId = (int) $resolved['siteId'];

        // Export is a paid feature; the free plan shows the last 30 days on
        // the page. Server-side, so the link cannot be called around the UI.
        // The site's plan decides (gating C), as on the log page.
        $userId = (int) $user['id'];
        if ($this->subscriptionService !== null) {
            $allowed = $this->siteEntitlement !== null
                ? $this->siteEntitlement->allowsFeatureForSite($siteId, FreePlanRules::LOG_EXPORT, $userId)
                : $this->subscriptionService->allowsFeature($userId, FreePlanRules::LOG_EXPORT);
            if (!$allowed) {
                return ApiResponse::error('Consent log export comes with a paid plan.', 403);
            }
        }

        // A plan with a log window exports only inside it.
        $retentionDays = $this->subscriptionService === null ? 0 : ($this->siteEntitlement !== null
            ? $this->siteEntitlement->effectiveLimitForSite($siteId, FreePlanRules::LIMIT_LOG_DAYS, $userId)
            : $this->subscriptionService->effectiveLimit($userId, FreePlanRules::LIMIT_LOG_DAYS));
        $filters = $this->consentLog->filters($request->getQueryParams(), $retentionDays);

        try {
            $stream = $this->consentLog->exportCsv($siteId, $filters);
        } catch (\RuntimeException) {
            return ApiResponse::error('Export failed', 500);
        }

        return new Response(200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . ConsentLogService::exportFilename($siteId) . '"',
            'Cache-Control' => 'no-store',
        ], $stream);
    }
}
