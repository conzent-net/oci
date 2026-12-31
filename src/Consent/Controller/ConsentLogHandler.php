<?php

declare(strict_types=1);

namespace OCI\Consent\Controller;

use Doctrine\DBAL\Connection;
use OCI\Consent\Exception\ConsentWriteException;
use OCI\Consent\Service\ConsentService;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /api/v1/consent — Receives consent audit log from the banner script.
 *
 * Sent via navigator.sendBeacon() when the user takes a consent action
 * (accept all, reject all, save preferences). This is the GDPR audit trail.
 *
 * FormData fields:
 *   - conzent_id: session identifier (40-char random string)
 *   - key: website_key
 *   - log: JSON string of consent choices per category
 *   - consented_domain: the domain where consent was given
 *   - cookie_list_version: version of the cookie list
 *   - language: user's language
 *   - country: user's country
 *   - consent_time: client-side timestamp of consent action
 *   - variant_id: A/B test variant ID (optional)
 *   - tcf_data: IAB TCF v2.4 string (optional)
 *   - gacm_data: Google Consent Mode v2 data (optional)
 *   - opt_out_source: how a US opt-out came: box, gpc or gpc_choice (optional)
 *   - gpp_string: IAB GPP string, on a site with GPP on (optional)
 *   - region: the visitor's US state, sent with gpp_string (optional)
 */
final class ConsentLogHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly Connection $db,
        private readonly ConsentService $consentService,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody();
        $websiteKey = $body['key'] ?? '';
        $consentSession = $body['conzent_id'] ?? '';

        // `stored` says whether the consent record is in the log (written now
        // or already, a replay). The banner's storage acknowledgement
        // (conzent:consent_stored, Conzent.getStorageStatus()) rests on it;
        // the status code is 200 either way. Only a failed write answers 503:
        // the banner's queue then keeps the choice and sends it again.
        if ($websiteKey === '' || $consentSession === '') {
            return $this->corsResponse(ApiResponse::json(['status' => 'ignored', 'stored' => false], 200));
        }

        // Look up site by key
        $site = $this->db->fetchAssociative(
            'SELECT id, consent_log_enabled FROM oci_sites WHERE website_key = :key AND status = :status',
            ['key' => $websiteKey, 'status' => 'active'],
        );

        if ($site === false) {
            return $this->corsResponse(ApiResponse::json(['status' => 'ignored', 'stored' => false], 200));
        }

        try {
            $stored = $this->consentService->processConsent(
                (int) $site['id'],
                $consentSession,
                $body['log'] ?? '[]',
                [
                    'consented_domain' => $body['consented_domain'] ?? '',
                    'language' => $body['language'] ?? '',
                    'country' => $body['country'] ?? '',
                    'consent_time' => $body['consent_time'] ?? null,
                    'ip_address' => $this->getClientIp($request),
                    'tcf_data' => $body['tcf_data'] ?? null,
                    'gacm_data' => $body['gacm_data'] ?? null,
                    'variant_id' => $body['variant_id'] ?? null,
                    'opt_out_source' => $body['opt_out_source'] ?? null,
                    'gpp_string' => $body['gpp_string'] ?? null,
                    'region' => $body['region'] ?? null,
                    'log_enabled' => (int) ($site['consent_log_enabled'] ?? 1) === 1,
                    'client_event_id' => $body['client_event_id'] ?? null,
                    'occurred_at' => $body['occurred_at'] ?? null,
                ],
            );
        } catch (ConsentWriteException) {
            // Logged by the service.
            return $this->corsResponse(ApiResponse::json(['status' => 'error', 'stored' => false], 503));
        }

        return $this->corsResponse(ApiResponse::json(['status' => 'ok', 'stored' => $stored], 200));
    }

    private function getClientIp(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();

        // Cloudflare sends the real IP in CF-Connecting-IP
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $header) {
            $ip = $serverParams[$header] ?? '';
            if ($ip !== '') {
                return trim(explode(',', $ip)[0]);
            }
        }

        return '';
    }

    private function corsResponse(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Access-Control-Allow-Methods', 'POST, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type');
    }
}
