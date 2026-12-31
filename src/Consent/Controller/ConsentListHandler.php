<?php

declare(strict_types=1);

namespace OCI\Consent\Controller;

use OCI\Consent\Repository\ConsentRepositoryInterface;
use OCI\Consent\Service\ConsentLogService;
use OCI\Dashboard\Service\DashboardService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Dashboard\Service\UpgradeMoments;
use OCI\Monetization\Service\FreePlanRules;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Monetization\Service\SiteProductEvents;
use OCI\Monetization\Service\SubscriptionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Twig\Environment as TwigEnvironment;

/**
 * GET /consents — Consent logs page with analytics cards, trend chart, and paginated log table.
 */
final class ConsentListHandler implements RequestHandlerInterface
{
    private const PER_PAGE = 25;

    public function __construct(
        private readonly ConsentRepositoryInterface $consentRepo,
        private readonly ConsentLogService $consentLog,
        private readonly DashboardService $dashboardService,
        private readonly TwigEnvironment $twig,
        private readonly LoggerInterface $logger,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?SiteProductEvents $productEvents = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            return $this->doHandle($request);
        } catch (\Throwable $e) {
            $this->logger->error('Consent list failed', [
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return ApiResponse::error('Failed to load consent logs', 500);
        }
    }

    private function doHandle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::redirect('/login');
        }

        $queryParams = $request->getQueryParams();
        $cookies = $request->getCookieParams();

        // An uninstalled Shopify store's log stays reachable until the erase.
        $resolved = $this->dashboardService->resolveConsentLogSiteId($user, $cookies);
        if (isset($resolved['redirect'])) {
            return ApiResponse::redirect($resolved['redirect']);
        }

        $siteId = (int) $resolved['siteId'];
        $sites = $resolved['sites'];

        // Pagination & filters
        $page = max(1, (int) ($queryParams['page'] ?? 1));
        $days = (int) ($queryParams['days'] ?? 7);
        if (!\in_array($days, [7, 30, 90], true)) {
            $days = 7;
        }

        // The free plan reads the last 30 days. Older rows are locked, not
        // deleted: an upgrade shows them again. The site's plan decides
        // (gating C): a Shopify store reads its own, every other site its
        // owner's.
        $userId = (int) $user['id'];
        $retentionDays = $this->retentionDays($siteId, $userId);
        $logWindowStart = FreePlanRules::logWindowStart($retentionDays, new \DateTimeImmutable());
        $filters = $this->consentLog->filters($queryParams, $retentionDays);
        $days = FreePlanRules::clampDays($days, $retentionDays);
        $canExport = $this->subscriptionService === null || $this->allowsExport($siteId, $userId);

        // Fetch data
        $log = $this->consentLog->page($siteId, $filters, $page, self::PER_PAGE);
        $consents = $log['consents'];
        $totalCount = $log['total'];
        $totalPages = $log['total_pages'];

        // Analytics
        $comparison = $this->consentRepo->getPeriodComparison($siteId, $days);
        $trend = $this->consentRepo->getDailyTrend($siteId, $days);

        $templateData = [
            'title' => 'Consent Logs',
            'user' => $user,
            'siteId' => $siteId,
            'sites' => $sites,
            'consents' => $consents,
            'totalCount' => $totalCount,
            'page' => $page,
            'totalPages' => $totalPages,
            'perPage' => self::PER_PAGE,
            'filters' => $filters,
            'days' => $days,
            'comparison' => $comparison,
            'trend' => $trend,
            'logWindowStart' => $logWindowStart,
            'logRetentionDays' => $retentionDays,
            'canExport' => $canExport,
        ];

        if ($request->getHeaderLine('HX-Request') === 'true') {
            return ApiResponse::html($this->twig->render('pages/consent/_consent_table.html.twig', $templateData));
        }

        // The logs moment is on this page only, and only when the
        // site has logs the free window locks: the site's own value, never a
        // count. The table's partial reloads do not show or record it again.
        $templateData['logsMoment'] = null;
        if ($logWindowStart !== null && $this->isFreeSite($siteId, $userId)) {
            $templateData['logsMoment'] = UpgradeMoments::consentLogs(
                $this->consentRepo->hasConsentsBefore($siteId, $logWindowStart),
                $retentionDays,
                $logWindowStart,
            );
            if ($templateData['logsMoment'] !== null) {
                $this->productEvents?->momentSeen($siteId, UpgradeMoments::CONSENT_LOGS);
            }
        }

        return ApiResponse::html($this->twig->render('pages/consent/list.html.twig', $templateData));
    }

    private function retentionDays(int $siteId, int $userId): int
    {
        if ($this->subscriptionService === null) {
            return 0;
        }

        return $this->siteEntitlement !== null
            ? $this->siteEntitlement->effectiveLimitForSite($siteId, FreePlanRules::LIMIT_LOG_DAYS, $userId)
            : $this->subscriptionService->effectiveLimit($userId, FreePlanRules::LIMIT_LOG_DAYS);
    }

    private function allowsExport(int $siteId, int $userId): bool
    {
        return $this->siteEntitlement !== null
            ? $this->siteEntitlement->allowsFeatureForSite($siteId, FreePlanRules::LOG_EXPORT, $userId)
            : (bool) $this->subscriptionService?->allowsFeature($userId, FreePlanRules::LOG_EXPORT);
    }

    /** The free plan, for the logs moment: a Shopify store on its own plan. */
    private function isFreeSite(int $siteId, int $userId): bool
    {
        if ($this->subscriptionService === null) {
            return false;
        }

        if ($this->siteEntitlement !== null && $this->siteEntitlement->isShopifySite($siteId)) {
            return $this->siteEntitlement->planKeyForSite($siteId, $userId) === null;
        }

        return $this->subscriptionService->isOnFreePlan($userId);
    }
}
