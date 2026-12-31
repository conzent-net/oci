<?php

declare(strict_types=1);

namespace OCI\Banner\Controller;

use OCI\Banner\Service\LayoutService;
use OCI\Dashboard\Service\DashboardService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Monetization\Service\PricingService;
use OCI\Monetization\Service\SiteEntitlement;
use OCI\Monetization\Service\SubscriptionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * GET /layouts — Layout gallery showing system and custom layouts.
 */
final class LayoutListHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly DashboardService $dashboardService,
        private readonly LayoutService $layoutService,
        private readonly TwigEnvironment $twig,
        private readonly ?PricingService $pricingService = null,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?SiteEntitlement $siteEntitlement = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::redirect('/login');
        }

        $resolved = $this->dashboardService->resolveSiteId($user, $request->getCookieParams());
        if (isset($resolved['redirect'])) {
            return ApiResponse::redirect($resolved['redirect']);
        }

        $siteId = (int) $resolved['siteId'];

        $systemLayouts = $this->layoutService->getSystemLayouts('gdpr');
        $customLayouts = $this->layoutService->getCustomLayouts($siteId);

        // Layout limit for the UI — custom layouts require business plan (prevents branding bypass)
        // Self-hosted (no SubscriptionService): all features unlocked
        // Cloud with no/personal plan: custom_layouts feature blocked
        $userId = (int) $user['id'];
        $isCloud = $this->subscriptionService !== null;
        // The site's plan (gating C): a Shopify store reads its own.
        $planKey = $this->siteEntitlement !== null
            ? $this->siteEntitlement->planKeyForSite($siteId, $userId)
            : $this->subscriptionService?->getPlanKey($userId);
        $maxLayouts = ($planKey !== null && $this->pricingService !== null) ? $this->pricingService->getLimit($planKey, 'max_layouts') : 0;
        $hasCustomLayouts = !$isCloud || ($planKey !== null && ($this->pricingService === null || $this->pricingService->hasFeature($planKey, 'custom_layouts')));
        // Authoring a layout means writing Twig that this server compiles.
        // Sandboxed since 2026-09-04, but a sandbox is a second line of defence,
        // not a reason to hand template compilation to every signed-up account.
        $canAuthor = ($user['role'] ?? '') === 'admin';
        $canDuplicate = $canAuthor && $hasCustomLayouts && ($maxLayouts === 0 || \count($customLayouts) < $maxLayouts);

        $html = $this->twig->render('pages/layouts/list.html.twig', [
            'title' => 'Layouts',
            'active_page' => 'layouts',
            'user' => $user,
            'sites' => $resolved['sites'],
            'siteId' => $siteId,
            'systemLayouts' => $systemLayouts,
            'customLayouts' => $customLayouts,
            'maxLayouts' => $maxLayouts,
            'canDuplicate' => $canDuplicate,
            'canAuthor' => $canAuthor,
        ]);

        return ApiResponse::html($html);
    }
}
