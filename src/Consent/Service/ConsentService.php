<?php

declare(strict_types=1);

namespace OCI\Consent\Service;

use OCI\Compliance\Service\GppString;
use OCI\Consent\Exception\ConsentWriteException;
use OCI\Consent\Repository\ConsentRepositoryInterface;
use OCI\Infrastructure\Ingest\ClientEventLedger;
use OCI\Infrastructure\Ingest\ClientEventLedgerInterface;
use Psr\Log\LoggerInterface;

/**
 * Processes consent actions from the banner script.
 *
 * Handles:
 *  - Status computation (accepted/rejected/partially_accepted) matching legacy logic
 *  - Upsert into oci_consents (update if consent_session exists, insert otherwise)
 *  - Per-category breakdown in oci_consent_categories
 *  - Daily stats aggregation in oci_consent_daily_stats
 */
final class ConsentService
{
    /** The visitor ticked the opt-out box and saved. */
    public const OPT_OUT_BOX = 'box';

    /**
     * The browser's Global Privacy Control signal, recorded once per visit
     * without a click. The visitor answered nothing, so these records stay out
     * of every acceptance figure (the queries in ConsentRepository and the
     * modules leave this value out by name).
     */
    public const OPT_OUT_SIGNAL = 'gpc';

    /** The visitor saved a choice while the browser sent the signal. */
    public const OPT_OUT_SIGNAL_SAVED = 'gpc_choice';

    private const OPT_OUT_SOURCES = [self::OPT_OUT_BOX, self::OPT_OUT_SIGNAL, self::OPT_OUT_SIGNAL_SAVED];

    public function __construct(
        private readonly ConsentRepositoryInterface $consentRepo,
        private readonly LoggerInterface $logger,
        private readonly IpPseudonymizer $ipPseudonymizer,
        private readonly ClientEventLedgerInterface $eventLedger,
    ) {}

    /**
     * Process a consent action from the banner script.
     *
     * @param int    $siteId         Site ID
     * @param string $consentSession The conzent_id (40-char session key)
     * @param string $logJson        JSON string of consent choices: ["marketing:yes","analytics:no","conzentConsent:yes"]
     * @param array  $metadata       Additional fields: consented_domain, language, country, consent_time, ip_address, tcf_data, gacm_data, variant_id, opt_out_source, gpp_string, region
     *
     * @return bool Whether the consent record is in the log: written now, or
     *              already written (a replayed event id). False when there is
     *              no complete record and a retry would not help: an
     *              unreadable log, per-record logging off, or a category
     *              breakdown that failed after the record was inserted. The
     *              browser's storage acknowledgement (conzent:consent_stored)
     *              rests on this.
     *
     * @throws ConsentWriteException When the record could not be written. The
     *                               event id is free again, so a retry is
     *                               processed.
     */
    public function processConsent(
        int $siteId,
        string $consentSession,
        string $logJson,
        array $metadata,
    ): bool {
        $log = json_decode($logJson, true);
        if (!\is_array($log)) {
            return false;
        }

        // Offline-queue replay protection: an event id, once claimed, is
        // never processed again — the client may deliver the same event
        // twice (pagehide flush + queued retry). Old bundles send no id and
        // process exactly as before. A ledger failure never blocks consent
        // recording: the audit trail outranks dedupe.
        $eventId = ClientEventLedger::normalizeEventId($metadata['client_event_id'] ?? null);
        $occurredAt = ClientEventLedger::normalizeOccurredAt($metadata['occurred_at'] ?? null);
        $claimed = false;
        if ($eventId !== null) {
            try {
                if (!$this->eventLedger->claim($siteId, $eventId, 'consent', $occurredAt)) {
                    return true; // replay — already recorded, acknowledge silently
                }
                $claimed = true;
            } catch (\Throwable $e) {
                $this->logger->warning('Client event ledger unavailable, processing without dedupe', [
                    'error' => $e->getMessage(),
                    'site_id' => $siteId,
                ]);
            }
        }

        // Parse log to compute status and per-category breakdown
        [$consentStatus, $categories] = $this->computeStatus($log);

        // Anything but the known words is dropped, never stored.
        $optOutSource = $metadata['opt_out_source'] ?? null;
        if (!\in_array($optOutSource, self::OPT_OUT_SOURCES, true)) {
            $optOutSource = null;
        }
        $signalOnly = $optOutSource === self::OPT_OUT_SIGNAL;

        // Build consent record — the IP is pseudonymized before it is ever stored
        $consentData = [
            'site_id' => $siteId,
            'consent_session' => $consentSession,
            'consented_domain' => $metadata['consented_domain'] ?? '',
            'ip_address' => $this->ipPseudonymizer->pseudonymize((string) ($metadata['ip_address'] ?? '')),
            'country' => $metadata['country'] ?? null,
            'consent_status' => $consentStatus,
            'language' => $metadata['language'] ?? null,
            'tcf_data' => $metadata['tcf_data'] ?? null,
            'gacm_data' => $metadata['gacm_data'] ?? null,
            'consent_date' => date('Y-m-d H:i:s'),
            'user_consent_time' => $metadata['consent_time'] ?? null,
            'variant_id' => !$signalOnly && !empty($metadata['variant_id']) ? (int) $metadata['variant_id'] : null,
            'client_event_id' => $eventId,
            'occurred_at' => $occurredAt,
        ];
        if ($optOutSource !== null) {
            $consentData['opt_out_source'] = $optOutSource;
        }
        $consentData += self::gppData($metadata['gpp_string'] ?? null, $metadata['region'] ?? null, $optOutSource);

        $logEnabled = (bool) ($metadata['log_enabled'] ?? true);
        $consentId = null;
        $stored = false;

        try {
            if ($logEnabled) {
                // Upsert consent record
                $consentId = $this->consentRepo->upsertConsent($consentSession, $siteId, $consentData);

                // Replace category breakdown
                $this->consentRepo->replaceConsentCategories($consentId, $categories);
                $stored = true;
            }

            if ($signalOnly) {
                return $stored;
            }

            // Daily stats stay on even with per-record logging disabled, so
            // trends keep working without an audit trail being kept. A
            // replayed event counts on the day the visitor acted, not the
            // day the server came back.
            $statDate = $occurredAt !== null ? substr($occurredAt, 0, 10) : null;
            $this->consentRepo->incrementDailyStats($siteId, $consentStatus, $consentData['variant_id'], $statDate);
        } catch (\Throwable $e) {
            $this->logger->error('Consent processing failed', [
                'error' => $e->getMessage(),
                'site_id' => $siteId,
                'consent_session' => $consentSession,
            ]);

            // Nothing was recorded: give the event id back and report the
            // failure, so the browser keeps the choice and its retry is
            // processed. Once the record is inserted there is no retry, it
            // would insert the same choice again.
            if ($logEnabled && $consentId === null) {
                if ($claimed && $eventId !== null) {
                    $this->releaseClaim($siteId, $eventId);
                }

                throw new ConsentWriteException($e);
            }
        }

        // A failure in the daily counts after the record was written leaves
        // the record written.
        return $stored;
    }

    /**
     * The GPP columns of a record; none without a valid string. The section
     * ids and the browser's signal are read from the string itself, so the
     * record cannot contradict it. Some states' sections (Virginia's, for one)
     * do not carry the signal. There the opt-out source tells: with the signal
     * on, the banner sends every record as an opt-out by the signal. Canada's
     * section knows neither the signal nor a US state.
     *
     * @return array<string, int|string|null>
     */
    private static function gppData(mixed $string, mixed $region, ?string $optOutSource): array
    {
        $sections = GppString::decode($string);
        if ($sections === null) {
            return [];
        }
        if (isset($sections[GppString::CANADA])) {
            return ['gpp_string' => (string) $string, 'gpp_sections' => implode(',', GppString::ids($sections)), 'gpc' => null, 'region' => null];
        }

        $gpc = (int) \in_array($optOutSource, [self::OPT_OUT_SIGNAL, self::OPT_OUT_SIGNAL_SAVED], true);
        foreach (array_merge(...array_values($sections)) as $part) {
            $gpc = isset($part['Gpc']) ? (int) $part['Gpc'] : $gpc;
        }

        return [
            'gpp_string' => (string) $string,
            'gpp_sections' => implode(',', GppString::ids($sections)),
            'gpc' => $gpc,
            'region' => \is_string($region) && preg_match('/^[A-Z]{2}$/D', $region) === 1 ? $region : null,
        ];
    }

    private function releaseClaim(int $siteId, string $eventId): void
    {
        try {
            $this->eventLedger->release($siteId, $eventId);
        } catch (\Throwable $e) {
            // The claim stays, so the retry will be taken for a replay.
            $this->logger->error('Client event claim not released, the consent record is lost', [
                'error' => $e->getMessage(),
                'site_id' => $siteId,
                'client_event_id' => $eventId,
            ]);
        }
    }

    /**
     * Compute overall consent status and per-category breakdown from log entries.
     *
     * Legacy logic (from legacy/app/api/v1/consent.php lines 38-90):
     *   - Parse "category:yes" / "category:no" entries
     *   - Skip "conzentConsent" entry (overall consent flag, not a category)
     *   - All categories accepted → "accepted"
     *   - All categories rejected → "rejected"
     *   - Mixed → "partially_accepted"
     *
     * @return array{0: string, 1: array<string, string>} [status, [slug => 'accepted'|'rejected']]
     */
    private function computeStatus(array $log): array
    {
        $categories = [];
        $accepted = 0;
        $rejected = 0;
        $conzentConsentYes = false;

        foreach ($log as $entry) {
            $parts = explode(':', (string) $entry, 2);
            if (\count($parts) !== 2) {
                continue;
            }

            [$slug, $value] = $parts;

            // Skip the overall consent flag — not a category
            if ($slug === 'conzentConsent') {
                $conzentConsentYes = ($value === 'yes');
                continue;
            }

            // Skip "necessary" — always accepted, not counted
            if ($slug === 'necessary') {
                $categories[$slug] = 'accepted';
                continue;
            }

            if ($value === 'yes') {
                $categories[$slug] = 'accepted';
                $accepted++;
            } else {
                $categories[$slug] = 'rejected';
                $rejected++;
            }
        }

        $totalCategories = $accepted + $rejected;

        if ($totalCategories === 0) {
            // No categories at all — use the conzentConsent flag
            $status = $conzentConsentYes ? 'accepted' : 'rejected';
        } elseif ($rejected === 0) {
            $status = 'accepted';
        } elseif ($accepted === 0) {
            $status = 'rejected';
        } else {
            $status = 'partially_accepted';
        }

        return [$status, $categories];
    }
}
