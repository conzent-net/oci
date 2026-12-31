<?php

declare(strict_types=1);

namespace OCI\Site\Repository;

use Doctrine\DBAL\Connection;

final class PageviewRepository implements PageviewRepositoryInterface
{
    public function __construct(
        private readonly Connection $db,
    ) {}

    public function getByDays(int $siteId, int $days): array
    {
        $sql = <<<'SQL'
            SELECT period_date, pageview_count
            FROM oci_site_pageviews
            WHERE site_id = :siteId
              AND period_date > DATE_SUB(CURDATE(), INTERVAL :days DAY)
            ORDER BY period_date ASC
        SQL;

        /** @var array<int, array{period_date: string, pageview_count: int}> */
        return $this->db->fetchAllAssociative($sql, [
            'siteId' => $siteId,
            'days' => $days,
        ]);
    }

    public function firstDayWithViews(int $siteId, ?string $since = null): ?string
    {
        $day = $since === null
            ? $this->db->fetchOne(
                'SELECT MIN(period_date) FROM oci_site_pageviews WHERE site_id = :siteId AND pageview_count > 0',
                ['siteId' => $siteId],
            )
            : $this->db->fetchOne(
                'SELECT MIN(period_date) FROM oci_site_pageviews WHERE site_id = :siteId AND pageview_count > 0 AND period_date >= :since',
                ['siteId' => $siteId, 'since' => $since],
            );

        return $day === false || $day === null || $day === '' ? null : substr((string) $day, 0, 10);
    }

    public function getAll(int $siteId): array
    {
        $sql = <<<'SQL'
            SELECT period_date, pageview_count
            FROM oci_site_pageviews
            WHERE site_id = :siteId
            ORDER BY period_date ASC
        SQL;

        /** @var array<int, array{period_date: string, pageview_count: int}> */
        return $this->db->fetchAllAssociative($sql, ['siteId' => $siteId]);
    }

    public function getByDateRange(int $siteId, string $startDate, string $endDate): array
    {
        $sql = <<<'SQL'
            SELECT period_date, pageview_count
            FROM oci_site_pageviews
            WHERE site_id = :siteId
              AND period_date BETWEEN :startDate AND :endDate
            ORDER BY period_date ASC
        SQL;

        /** @var array<int, array{period_date: string, pageview_count: int}> */
        return $this->db->fetchAllAssociative($sql, [
            'siteId' => $siteId,
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    public function getMonthlyTotalForUser(int $userId): int
    {
        $sql = <<<'SQL'
            SELECT COALESCE(SUM(pv.pageview_count), 0)
            FROM oci_site_pageviews pv
            INNER JOIN oci_sites s ON s.id = pv.site_id
            WHERE s.user_id = :userId
              AND pv.period_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
        SQL;

        return (int) $this->db->fetchOne($sql, ['userId' => $userId]);
    }

    public function getMonthlyTotalForSite(int $siteId): int
    {
        $sql = <<<'SQL'
            SELECT COALESCE(SUM(pageview_count), 0)
            FROM oci_site_pageviews
            WHERE site_id = :siteId
              AND period_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
        SQL;

        return (int) $this->db->fetchOne($sql, ['siteId' => $siteId]);
    }
}
