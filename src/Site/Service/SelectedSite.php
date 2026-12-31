<?php

declare(strict_types=1);

namespace OCI\Site\Service;

use OCI\Site\Repository\SiteRepositoryInterface;

/**
 * The site the signed-in account has selected, for the parts of a page that
 * are not the page itself: the sidebar's "Paid" tags and the billing page.
 *
 * The rule is {@see \OCI\Dashboard\Service\DashboardService::resolveSiteId()}'s,
 * so a tag and the page under it answer for the same site: the account's own
 * active sites (its suspended ones when it has no active site); a site the
 * page names, then the `site_id` cookie the site switch sets, when it is one
 * of them; otherwise the first of them. Null when the account has no such
 * site.
 */
final class SelectedSite
{
    public function __construct(
        private readonly SiteRepositoryInterface $sites,
    ) {}

    /**
     * @param array<string, mixed> $cookies the request's cookies
     * @param int|null             $preferred a site the page has resolved
     *
     * @return array<string, mixed>|null the site row
     */
    public function forUser(int $userId, array $cookies, ?int $preferred = null): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $sites = $this->sites->findAllByUser($userId, 'active');
        if ($sites === []) {
            $sites = $this->sites->findAllByUser($userId, 'suspended');
        }
        if ($sites === []) {
            return null;
        }

        $byId = [];
        foreach ($sites as $site) {
            $byId[(int) $site['id']] = $site;
        }

        foreach ([(int) ($preferred ?? 0), (int) ($cookies['site_id'] ?? 0)] as $candidate) {
            if ($candidate > 0 && isset($byId[$candidate])) {
                return $byId[$candidate];
            }
        }

        return reset($sites) ?: null;
    }

    /** @param array<string, mixed> $cookies */
    public function idForUser(int $userId, array $cookies, ?int $preferred = null): int
    {
        return (int) ($this->forUser($userId, $cookies, $preferred)['id'] ?? 0);
    }
}
