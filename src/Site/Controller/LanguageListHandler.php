<?php

declare(strict_types=1);

namespace OCI\Site\Controller;

use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use OCI\Site\Repository\SiteRepositoryInterface;
use OCI\Site\Service\SiteActor;
use OCI\Site\Service\SiteLanguageService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * GET /languages — Manage languages for the current site.
 *
 * The site is resolved here; the languages and the plan's limit come from
 * {@see SiteLanguageService}, shared with the Shopify admin's API.
 */
final class LanguageListHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly SiteRepositoryInterface $siteRepo,
        private readonly SiteLanguageService $languages,
        private readonly TwigEnvironment $twig,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var array<string, mixed>|null $user */
        $user = $request->getAttribute('user');
        if ($user === null) {
            return ApiResponse::redirect('/login');
        }

        $userId = (int) $user['id'];
        $queryParams = $request->getQueryParams();
        $cookies = $request->getCookieParams();

        // Resolve site
        $sites = $this->siteRepo->findAllByUser($userId);
        if ($sites === []) {
            return ApiResponse::redirect('/sites');
        }

        $siteIds = array_map(static fn(array $s): int => (int) $s['id'], $sites);
        $siteId = 0;

        if (isset($queryParams['site_id'])) {
            $siteId = (int) $queryParams['site_id'];
        } elseif (isset($cookies['site_id']) && \in_array((int) $cookies['site_id'], $siteIds, true)) {
            $siteId = (int) $cookies['site_id'];
        }

        if (!\in_array($siteId, $siteIds, true)) {
            $siteId = $siteIds[0];
        }

        $currentSite = $this->siteRepo->findById($siteId);
        $overview = $this->languages->overview($siteId, SiteActor::dashboardUser($userId));

        $html = $this->twig->render('pages/languages/index.html.twig', [
            'title' => 'Languages',
            'active_page' => 'languages',
            'user' => $user,
            'sites' => $sites,
            'currentSite' => $currentSite,
            'siteId' => $siteId,
            'siteLanguages' => $overview['siteLanguages'],
            'availableLanguages' => $overview['availableLanguages'],
            'canAddLang' => $overview['canAddLang'],
            'maxLangs' => $overview['maxLangs'],
            'isEnterprise' => $overview['isEnterprise'],
        ]);

        return ApiResponse::html($html);
    }
}
