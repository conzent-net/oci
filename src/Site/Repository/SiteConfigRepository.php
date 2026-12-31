<?php

declare(strict_types=1);

namespace OCI\Site\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;

final class SiteConfigRepository implements SiteConfigRepositoryInterface
{
    public function __construct(
        private readonly Connection $db,
    ) {}

    public function get(int $siteId, string $key): ?string
    {
        $value = $this->db->fetchOne(
            "SELECT config_value FROM oci_configuration
             WHERE scope = 'site' AND scope_id = :sid AND config_key = :key",
            ['sid' => $siteId, 'key' => $key],
            ['sid' => ParameterType::INTEGER],
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    public function setOnce(int $siteId, string $key, string $value): bool
    {
        if ($this->get($siteId, $key) !== null) {
            return false;
        }

        // The unique key (scope, scope_id, config_key) settles two writers
        // racing: the second insert fails and the first value stays.
        try {
            $this->db->executeStatement(
                "INSERT INTO oci_configuration (scope, scope_id, config_key, config_value)
                 VALUES ('site', :sid, :key, :value)",
                ['sid' => $siteId, 'key' => $key, 'value' => $value],
                ['sid' => ParameterType::INTEGER],
            );
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function set(int $siteId, string $key, string $value): void
    {
        $updated = $this->db->executeStatement(
            "UPDATE oci_configuration SET config_value = :value
             WHERE scope = 'site' AND scope_id = :sid AND config_key = :key",
            ['sid' => $siteId, 'key' => $key, 'value' => $value],
            ['sid' => ParameterType::INTEGER],
        );
        // Zero rows also when the value was already the same: setOnce then
        // finds the row and leaves it, and a racing writer's insert is kept.
        if ($updated === 0) {
            $this->setOnce($siteId, $key, $value);
        }
    }

    public function remove(int $siteId, array $keys): int
    {
        if ($keys === []) {
            return 0;
        }

        return (int) $this->db->executeStatement(
            "DELETE FROM oci_configuration WHERE scope = 'site' AND scope_id = ? AND config_key IN (?)",
            [$siteId, array_values($keys)],
            [ParameterType::INTEGER, ArrayParameterType::STRING],
        );
    }
}
