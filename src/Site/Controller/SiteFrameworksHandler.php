<?php

declare(strict_types=1);

namespace OCI\Site\Controller;

use OCI\Banner\Service\ScriptGenerationService;
use OCI\Compliance\Service\PrivacyFrameworkService;
use OCI\Dashboard\Service\DashboardService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Infrastructure\GeoIp\UsStateLookup;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\SiteFrameworkPlan;
use OCI\Site\Service\SiteFrameworkSync;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Twig\Environment as TwigEnvironment;

/**
 * GET  /sites/frameworks — Framework selection page
 * POST /app/sites/frameworks — Save selected frameworks
 *
 * What the plan allows is {@see SiteFrameworkPlan}, the one rule the Shopify
 * framework step uses too: on the free plan GDPR (with ePrivacy) and
 * CCPA/CPRA, plus any framework the site already holds; on a paid plan all.
 *
 * A save rebuilds the site's consent script, so the visitor banner follows the
 * new framework set at once. The generator is a required parameter: PHP-DI
 * leaves an optional one at its default, and as an optional one it was never
 * given, so a save left the old script in place.
 */
final class SiteFrameworksHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly DashboardService $dashboardService,
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly PrivacyFrameworkService $frameworkService,
        private readonly SiteFrameworkSync $frameworkSync,
        private readonly SiteFrameworkPlan $plan,
        private readonly TwigEnvironment $twig,
        private readonly ScriptGenerationService $scriptService,
        private readonly LoggerInterface $logger,
        private readonly UsStateLookup $usStates,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::redirect('/login');
        }

        $method = strtoupper($request->getMethod());

        if ($method === 'POST') {
            return $this->handleSave($request, $user);
        }

        return $this->handleShow($request, $user);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function handleShow(ServerRequestInterface $request, array $user): ResponseInterface
    {
        $resolved = $this->dashboardService->resolveSiteId($user, $request->getCookieParams());
        if (isset($resolved['redirect'])) {
            return ApiResponse::redirect($resolved['redirect']);
        }

        $siteId = (int) $resolved['siteId'];
        $sites = $resolved['sites'] ?? [];

        $site = $this->siteRepo->findById($siteId);
        if ($site === null) {
            return ApiResponse::redirect('/sites');
        }

        // Verify ownership
        if (!$this->siteRepo->belongsToUser($siteId, (int) $user['id'])) {
            return ApiResponse::redirect('/sites');
        }

        $plan = $this->plan->forSite($siteId, (int) $user['id']);

        $html = $this->twig->render('pages/sites/frameworks.html.twig', [
            'title' => 'Privacy Frameworks',
            'active_page' => 'frameworks',
            'user' => $user,
            'siteId' => $siteId,
            'sites' => $sites,
            'site' => $site,
            'selectedFrameworks' => $plan['selected'],
            'groupedFrameworks' => $this->frameworkService->getFrameworksGroupedByRegion(),
            // The free plan: the frameworks it may add, and the ones the site
            // holds (kept, removable, not added again once removed).
            'planPaid' => $plan['paid'],
            'freeFrameworks' => $plan['free'],
            'heldFrameworks' => $plan['held'],
            'maxMindCredit' => $this->usStates->usesMaxMind(),
        ]);

        return ApiResponse::html($html);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function handleSave(ServerRequestInterface $request, array $user): ResponseInterface
    {
        $body = $request->getParsedBody();
        if (is_string($body)) {
            $body = json_decode($body, true) ?? [];
        }

        $siteId = (int) ($body['site_id'] ?? 0);
        $frameworkIds = $body['frameworks'] ?? [];

        if ($siteId <= 0) {
            return ApiResponse::error('Invalid site ID', 400);
        }

        // Verify ownership
        if (!$this->siteRepo->belongsToUser($siteId, (int) $user['id'])) {
            return ApiResponse::error('Unauthorized', 403);
        }

        if (!is_array($frameworkIds)) {
            return ApiResponse::error('Invalid frameworks', 400);
        }

        // Filter to valid framework IDs only
        $frameworkIds = array_values(array_unique(array_filter($frameworkIds, 'is_string')));
        $invalid = $this->frameworkService->validateFrameworkIds($frameworkIds);
        if ($invalid !== []) {
            return ApiResponse::error('Unknown framework(s): ' . implode(', ', $invalid), 400);
        }

        // The plan: a paid framework the site does not hold on the free plan,
        // or more than a paid plan's own count.
        $refusal = $this->plan->refusal($siteId, (int) $user['id'], $frameworkIds);
        if ($refusal !== null) {
            return ApiResponse::error($refusal, 403);
        }

        // Save, and sync banner template & settings with the new frameworks
        $this->frameworkSync->setFrameworks($siteId, $frameworkIds);

        // Rebuild the script with the new framework rules. A failure does not
        // undo the save (the next rebuild picks it up), but it is logged: until
        // then the banner keeps the old framework set.
        try {
            if (!$this->scriptService->generate($siteId)) {
                $this->logger->error('Script rebuild after a framework save failed', ['site_id' => $siteId]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Script rebuild after a framework save failed', [
                'site_id' => $siteId,
                'error' => $e->getMessage(),
            ]);
        }

        return ApiResponse::success([
            'message' => 'Privacy frameworks updated successfully',
            'frameworks' => $frameworkIds,
        ]);
    }
}
