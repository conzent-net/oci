<?php

declare(strict_types=1);

namespace OCI\Consent\Controller;

use OCI\Consent\Repository\ConsentRepositoryInterface;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Monetization\Service\SubscriptionService;
use OCI\Site\Service\SiteAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /app/consents/analytics — AJAX endpoint for consent analytics data.
 *
 * Returns trend data + period comparison for chart updates when
 * the user changes the period selector.
 */
final class ConsentAnalyticsHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly ConsentRepositoryInterface $consentRepo,
        private readonly SiteAccess $siteAccess,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::error('Unauthorized', 401);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $siteId = (int) ($body['site_id'] ?? 0);
        $days = (int) ($body['days'] ?? 7);
        $variantId = !empty($body['variant_id']) ? (int) $body['variant_id'] : null;

        if ($siteId <= 0) {
            return ApiResponse::error('Invalid site ID', 422);
        }

        if (!$this->siteAccess->owns($user, $siteId)) {
            return ApiResponse::error('Site not found', 404);
        }

        if (!\in_array($days, [7, 30, 90], true)) {
            $days = 7;
        }

        // The free plan reads its 30-day window, here as on the log page, for
        // the site's plan (gating C).
        $userId = (int) $user['id'];
        $retentionDays = $this->subscriptionService === null ? 0 : ($this->siteEntitlement !== null
            ? $this->siteEntitlement->effectiveLimitForSite($siteId, FreePlanRules::LIMIT_LOG_DAYS, $userId)
            : $this->subscriptionService->effectiveLimit($userId, FreePlanRules::LIMIT_LOG_DAYS));
        $days = FreePlanRules::clampDays($days, $retentionDays);

        $comparison = $this->consentRepo->getPeriodComparison($siteId, $days);
        $trend = $this->consentRepo->getDailyTrend($siteId, $days, $variantId);

        return ApiResponse::success([
            'comparison' => $comparison,
            'trend' => $trend,
        ]);
    }
}
