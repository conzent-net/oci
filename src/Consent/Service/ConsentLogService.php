<?php

declare(strict_types=1);

namespace OCI\Consent\Service;

use OCI\Consent\Repository\ConsentRepositoryInterface;
use OCI\Monetization\Service\FreePlanRules;

/**
 * The consent log of one site: its filters, a page of it, and the CSV export.
 *
 * Shared by the dashboard's consent log page and export
 * ({@see \OCI\Consent\Controller\ConsentListHandler},
 * {@see \OCI\Consent\Controller\ConsentExportHandler}) and the Shopify admin's
 * consent log, so
 * the export is the same file and the plan's log window the same rule on
 * both. The caller proves the site and answers the plan question (the log
 * window in days, whether export is allowed): the dashboard by the signed-in
 * account, the Shopify admin by the store's own plan.
 */
final class ConsentLogService
{
    public const PER_PAGE = 25;

    /** The export's header row, in column order. */
    public const EXPORT_COLUMNS = [
        'id', 'consent_session', 'consented_domain', 'consent_status',
        'consent_date', 'user_consent_time', 'ip_pseudonym', 'country',
        'language', 'categories', 'tcf_data', 'gacm_data', 'opt_out_source',
        'gpp_string', 'gpp_sections', 'gpc', 'region',
    ];

    private const BATCH_SIZE = 2000;

    public function __construct(
        private readonly ConsentRepositoryInterface $consentRepo,
    ) {}

    /**
     * The status and date filters of a request, with date_from moved forward
     * to the start of the plan's log window (0 days = no window). Rows before
     * the window are locked, not deleted: an upgrade shows them again.
     *
     * @param array<string, mixed> $query
     * @return array{status: string, date_from: string, date_to: string}
     */
    public function filters(array $query, int $retentionDays, ?\DateTimeImmutable $now = null): array
    {
        return [
            'status' => (string) ($query['status'] ?? ''),
            'date_from' => FreePlanRules::clampDateFrom(
                (string) ($query['date_from'] ?? ''),
                FreePlanRules::logWindowStart($retentionDays, $now ?? new \DateTimeImmutable()),
            ),
            'date_to' => (string) ($query['date_to'] ?? ''),
        ];
    }

    /**
     * One page of the log, newest first.
     *
     * @param array{status?: string, date_from?: string, date_to?: string} $filters
     * @return array{consents: list<array<string, mixed>>, total: int, page: int, total_pages: int, per_page: int}
     */
    public function page(int $siteId, array $filters, int $page, int $perPage = self::PER_PAGE): array
    {
        $page = max(1, $page);
        $total = $this->consentRepo->getConsentLogCount($siteId, $filters);

        return [
            'consents' => array_values($this->consentRepo->getConsentLog($siteId, $page, $perPage, $filters)),
            'total' => $total,
            'page' => $page,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'per_page' => $perPage,
        ];
    }

    /**
     * The log as CSV, in batches into a temporary stream (php://temp spills
     * to disk past 2 MB, so a large export never has to fit in memory). The
     * stream is rewound and the caller owns it.
     *
     * @param array{status?: string, date_from?: string, date_to?: string} $filters
     * @return resource
     */
    public function exportCsv(int $siteId, array $filters)
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Export failed');
        }

        // The escape character is PHP's long-standing default, named so the
        // file stays the same when that default changes.
        fputcsv($stream, self::EXPORT_COLUMNS, ',', '"', '\\');

        $afterId = 0;
        do {
            $rows = $this->consentRepo->getConsentLogForExport($siteId, $filters, $afterId, self::BATCH_SIZE);
            foreach ($rows as $row) {
                $afterId = (int) $row['id'];
                fputcsv($stream, array_map(self::cell(...), [
                    $row['id'],
                    $row['consent_session'],
                    $row['consented_domain'],
                    $row['consent_status'],
                    $row['consent_date'],
                    $row['user_consent_time'],
                    $row['ip_address'],
                    $row['country'],
                    $row['language'],
                    $row['categories'],
                    $row['tcf_data'],
                    $row['gacm_data'],
                    self::optOutSource($row['opt_out_source'] ?? null),
                    $row['gpp_string'] ?? null,
                    $row['gpp_sections'] ?? null,
                    $row['gpc'] ?? null,
                    $row['region'] ?? null,
                ]), ',', '"', '\\');
            }
        } while (\count($rows) === self::BATCH_SIZE);

        rewind($stream);

        return $stream;
    }

    /** box or gpc, however the signal was recorded; empty for every other record. */
    private static function optOutSource(mixed $stored): string
    {
        return match ($stored) {
            ConsentService::OPT_OUT_BOX => 'box',
            ConsentService::OPT_OUT_SIGNAL, ConsentService::OPT_OUT_SIGNAL_SAVED => 'gpc',
            default => '',
        };
    }

    /**
     * The fields come from the visitor's browser: a value a spreadsheet would
     * run as a formula gets a leading apostrophe, so it is shown as text.
     */
    private static function cell(mixed $value): mixed
    {
        return \is_string($value) && $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }

    /** The export's file name. */
    public static function exportFilename(int $siteId, ?\DateTimeImmutable $today = null): string
    {
        return sprintf('consent-log-site%d-%s.csv', $siteId, ($today ?? new \DateTimeImmutable())->format('Y-m-d'));
    }
}
