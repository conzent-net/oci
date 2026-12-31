<?php

declare(strict_types=1);

namespace OCI\Site\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class SiteRepository implements SiteRepositoryInterface
{
    public function __construct(
        private readonly Connection $db,
    ) {}

    public function findById(int $id): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM oci_sites WHERE id = :id AND deleted_at IS NULL',
            ['id' => $id],
        );

        return $row !== false ? $row : null;
    }

    public function findAllByUser(int $userId, ?string $status = null, bool $includeDeleted = false): array
    {
        $qb = $this->db->createQueryBuilder()
            ->select('*')
            ->from('oci_sites')
            ->where('user_id = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('domain', 'ASC');

        if (!$includeDeleted) {
            $qb->andWhere('deleted_at IS NULL');
        }

        if ($status !== null) {
            $qb->andWhere('status = :status')
                ->setParameter('status', $status);
        }

        return $qb->fetchAllAssociative();
    }

    public function findMainWebsite(int $userId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM oci_sites WHERE user_id = :userId AND status = :status AND deleted_at IS NULL ORDER BY id ASC LIMIT 1',
            ['userId' => $userId, 'status' => 'active'],
        );

        return $row !== false ? $row : null;
    }

    public function updateStatus(int $siteId, string $status): void
    {
        $this->db->update('oci_sites', [
            'status' => $status,
            'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => $siteId]);
    }

    public function updateCompliantStatus(int $siteId, string $status): void
    {
        $this->db->update('oci_sites', [
            'compliant_status' => $status,
            'site_updated' => 0,
            'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => $siteId]);
    }

    public function getCompliantStatus(int $siteId): ?string
    {
        $result = $this->db->fetchOne(
            'SELECT compliant_status FROM oci_sites WHERE id = :id',
            ['id' => $siteId],
        );

        return $result !== false ? (string) $result : null;
    }

    public function getWizard(int $siteId, int $userId): ?array
    {
        // Site wizards don't have an oci_ table yet — query legacy table during migration
        // For now we check if the legacy table 'site_wizards' exists, otherwise return null
        try {
            $row = $this->db->fetchAssociative(
                'SELECT * FROM site_wizards WHERE site_id = :siteId AND user_id = :userId',
                ['siteId' => $siteId, 'userId' => $userId],
            );

            return $row !== false ? $row : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function updateSiteSettings(int $siteId, array $data): void
    {
        $data['updated_at'] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->db->update('oci_sites', $data, ['id' => $siteId]);
    }

    public function create(array $data): int
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $data['created_at'] = $data['created_at'] ?? $now;
        $data['updated_at'] = $data['updated_at'] ?? $now;

        $this->db->insert('oci_sites', $data);

        return (int) $this->db->lastInsertId();
    }

    public function domainExists(string $domain): bool
    {
        $result = $this->db->fetchOne(
            'SELECT COUNT(*) FROM oci_sites WHERE domain = :domain AND deleted_at IS NULL',
            ['domain' => $domain],
        );

        return $result !== false && (int) $result > 0;
    }

    public function findLiveByDomains(array $domains): array
    {
        if ($domains === []) {
            return [];
        }

        return $this->db->fetchAllAssociative(
            'SELECT * FROM oci_sites WHERE domain IN (:domains) AND deleted_at IS NULL ORDER BY id',
            ['domains' => array_values($domains)],
            ['domains' => ArrayParameterType::STRING],
        );
    }

    public function findLiveByAssociatedDomains(array $domains): array
    {
        if ($domains === []) {
            return [];
        }

        return $this->db->fetchAllAssociative(
            'SELECT s.*, a.domain AS matched_domain
             FROM oci_associated_sites a
             INNER JOIN oci_sites s ON s.id = a.site_id
             WHERE a.domain IN (:domains) AND s.deleted_at IS NULL
             ORDER BY s.id',
            ['domains' => array_values($domains)],
            ['domains' => ArrayParameterType::STRING],
        );
    }

    public function countByUser(int $userId): int
    {
        $result = $this->db->fetchOne(
            'SELECT COUNT(*) FROM oci_sites WHERE user_id = :userId AND deleted_at IS NULL',
            ['userId' => $userId],
        );

        return $result !== false ? (int) $result : 0;
    }

    public function countActiveByUser(int $userId): int
    {
        $result = $this->db->fetchOne(
            "SELECT COUNT(*) FROM oci_sites WHERE user_id = :userId AND status = 'active' AND deleted_at IS NULL",
            ['userId' => $userId],
        );

        return $result !== false ? (int) $result : 0;
    }

    public function generateWebsiteKey(): string
    {
        // Mirror legacy: 24-char hex string from random data
        return substr(md5((string) random_int(0, 0xffff) . (string) (random_int(0, 0x0fff) | 0x4000) . (string) (random_int(0, 0x3fff) | 0x8000)), 0, 24);
    }

    public function saveWizard(array $data): void
    {
        $this->db->insert('oci_site_wizards', $data);
    }

    public function updateWizard(int $siteId, array $data): void
    {
        $this->db->update('oci_site_wizards', $data, ['site_id' => $siteId]);
    }

    public function softDelete(int $siteId): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->db->update('oci_sites', [
            'status' => 'deleted',
            'deleted_at' => $now,
            'updated_at' => $now,
        ], ['id' => $siteId]);
    }

    public function restore(int $siteId): void
    {
        // A site suspended because its account never paid keeps that
        // suspension through a delete and restore: soft delete leaves
        // suspended_reason in place, and restore brings the site back as it
        // was, so a detour through the bin does not turn its banner back on.
        // A real subscription or billing:reconcile-stripe --undo does.
        $this->db->executeStatement(
            "UPDATE oci_sites
                SET status = CASE WHEN suspended_reason = 'never_paid' THEN 'suspended' ELSE 'active' END,
                    deleted_at = NULL,
                    updated_at = :now
              WHERE id = :id",
            ['now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $siteId],
            ['id' => ParameterType::INTEGER],
        );
    }

    public function destroy(int $siteId): void
    {
        $this->db->beginTransaction();
        try {
            // Remove related data first
            $this->db->delete('oci_site_languages', ['site_id' => $siteId]);
            $this->db->delete('oci_site_wizards', ['site_id' => $siteId]);

            // Remove banner-related data
            $bannerIds = $this->db->fetchFirstColumn(
                'SELECT id FROM oci_site_banners WHERE site_id = :siteId',
                ['siteId' => $siteId],
            );
            if ($bannerIds !== []) {
                $this->db->executeStatement(
                    'DELETE FROM oci_site_banner_field_translations WHERE site_banner_id IN (' . implode(',', array_map('intval', $bannerIds)) . ')',
                );
                $this->db->delete('oci_site_banners', ['site_id' => $siteId]);
            }

            // Settings kept in oci_configuration have no foreign key to the
            // site, so nothing cascades: the site's own rows (a Shopify
            // store's billing country and setup facts, diagnostics, retention
            // marks, benchmarks...) and the notes on the billing rows bound
            // to this site, which go with it below by cascade.
            $this->db->executeStatement(
                "DELETE FROM oci_configuration WHERE scope = 'subscription'
                   AND scope_id IN (SELECT id FROM oci_subscriptions WHERE site_id = ?)",
                [$siteId],
                [ParameterType::INTEGER],
            );
            $this->db->executeStatement(
                "DELETE FROM oci_configuration WHERE scope = 'site' AND scope_id = ?",
                [$siteId],
                [ParameterType::INTEGER],
            );

            // Remove the site itself (every other site table cascades)
            $this->db->delete('oci_sites', ['id' => $siteId]);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function getWebsiteKey(int $siteId): ?string
    {
        $result = $this->db->fetchOne(
            'SELECT website_key FROM oci_sites WHERE id = :id',
            ['id' => $siteId],
        );

        return $result !== false ? (string) $result : null;
    }

    public function belongsToUser(int $siteId, int $userId): bool
    {
        $result = $this->db->fetchOne(
            'SELECT COUNT(*) FROM oci_sites WHERE id = :id AND user_id = :userId',
            ['id' => $siteId, 'userId' => $userId],
        );

        return $result !== false && (int) $result > 0;
    }

    public function getAssociatedDomains(int $siteId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id, domain, privacy_policy_url, created_at
             FROM oci_associated_sites
             WHERE site_id = :siteId
             ORDER BY domain ASC',
            ['siteId' => $siteId],
        );
    }

    public function associatedDomainExists(int $siteId, string $domain): bool
    {
        $result = $this->db->fetchOne(
            'SELECT 1 FROM oci_associated_sites WHERE site_id = :siteId AND domain = :domain',
            ['siteId' => $siteId, 'domain' => $domain],
        );

        return $result !== false;
    }

    public function addAssociatedDomain(int $siteId, string $domain, ?string $privacyPolicyUrl): int
    {
        $this->db->insert('oci_associated_sites', [
            'site_id' => $siteId,
            'domain' => $domain,
            'privacy_policy_url' => $privacyPolicyUrl,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function removeAssociatedDomain(int $id, int $siteId): bool
    {
        return $this->db->delete('oci_associated_sites', ['id' => $id, 'site_id' => $siteId]) > 0;
    }
}
