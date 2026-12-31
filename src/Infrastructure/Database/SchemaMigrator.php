<?php

declare(strict_types=1);

namespace OCI\Infrastructure\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;

/**
 * Runs the schema migrations in migrations/versions and tells what is pending.
 *
 * The app container runs migrate() when it starts (docker-entrypoint-prod.sh),
 * and the other PHP services poll pending() until it is empty before they
 * start, so no service runs new code on an old schema. Two app containers may
 * start at the same moment: migrate() holds a MariaDB named lock for the whole
 * run, so the second one waits, re-reads what is pending, and finds nothing.
 * The lock belongs to the connection, so a container that dies drops it.
 *
 * MariaDB cannot roll back DDL. A failed migration may be half applied, so the
 * failure names the migration and, where the driver reports it, the statement.
 */
final class SchemaMigrator
{
    public const VERSION_TABLE = 'oci_migration_versions';
    public const MIGRATION_NAMESPACE = 'OCI\\Database\\Migrations\\';

    public function __construct(
        private readonly Connection $db,
        private readonly string $migrationsDir,
    ) {}

    /**
     * The migrations not yet recorded as executed, in the order they run.
     * Read-only: on a database without the version table, every one is
     * pending.
     *
     * @return array<string, string> class name => file
     */
    public function pending(): array
    {
        $files = glob(rtrim($this->migrationsDir, '/\\') . '/Version*.php') ?: [];
        sort($files);

        $executed = array_flip($this->executed());
        $pending = [];
        foreach ($files as $file) {
            $className = self::MIGRATION_NAMESPACE . pathinfo($file, PATHINFO_FILENAME);
            if (!isset($executed[$className])) {
                $pending[$className] = $file;
            }
        }

        return $pending;
    }

    /**
     * Runs every pending migration under the lock.
     *
     * @param callable(string): void $log receives one line at a time
     * @return list<string> the short names of the migrations it ran
     *
     * @throws MigrationLockTimeout when the lock is not free within $lockTimeoutSeconds
     * @throws MigrationFailed when a migration throws; the ones before it stay recorded
     */
    public function migrate(callable $log, int $lockTimeoutSeconds = 3600): array
    {
        $lock = $this->lockName();
        if ((int) $this->db->fetchOne('SELECT IS_FREE_LOCK(?)', [$lock]) !== 1) {
            $log("Another process is migrating this database; waiting up to {$lockTimeoutSeconds}s for it to finish.");
        }
        if ((int) $this->db->fetchOne('SELECT GET_LOCK(?, ?)', [$lock, $lockTimeoutSeconds]) !== 1) {
            throw new MigrationLockTimeout("Could not take the migration lock {$lock} within {$lockTimeoutSeconds}s.");
        }

        try {
            $this->db->executeStatement('
                CREATE TABLE IF NOT EXISTS ' . self::VERSION_TABLE . ' (
                    version VARCHAR(255) NOT NULL PRIMARY KEY,
                    executed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ');

            // Read under the lock: a container that waited finds what the
            // first one already ran.
            $pending = $this->pending();
            if ($pending === []) {
                $log('No pending migrations (' . \count($this->executed()) . ' already executed).');

                return [];
            }

            $log(\count($pending) . ' pending migration(s):');
            foreach ($pending as $className => $file) {
                $log('  ' . pathinfo($file, PATHINFO_FILENAME));
            }

            $ran = [];
            $started = microtime(true);
            foreach ($pending as $className => $file) {
                $ran[] = $this->runOne($className, $file, $log);
            }
            $log(sprintf('Applied %d migration(s) in %.1fs. 0 pending.', \count($ran), microtime(true) - $started));

            return $ran;
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * @param callable(string): void $log
     */
    private function runOne(string $className, string $file, callable $log): string
    {
        $shortName = pathinfo($file, PATHINFO_FILENAME);

        require_once $file;
        if (!class_exists($className)) {
            // It used to be skipped and stay pending for ever; the services
            // that wait for an empty pending list would then never start.
            throw new MigrationFailed($shortName, "class {$className} not found in {$file}", null);
        }

        $started = microtime(true);
        try {
            $migration = new $className($this->db);
            $migration->up();
        } catch (\Throwable $e) {
            $sql = $e instanceof DriverException ? $e->getQuery()?->getSQL() : null;
            throw new MigrationFailed($shortName, $e->getMessage(), $sql, $e);
        }

        $this->db->insert(self::VERSION_TABLE, [
            'version' => $className,
            'executed_at' => date('Y-m-d H:i:s'),
        ]);
        $log(sprintf('  ✓ %s (%.1fs)', $shortName, microtime(true) - $started));

        return $shortName;
    }

    /**
     * @return list<string>
     */
    private function executed(): array
    {
        try {
            return array_map('strval', $this->db->fetchFirstColumn('SELECT version FROM ' . self::VERSION_TABLE));
        } catch (TableNotFoundException) {
            return [];
        }
    }

    /**
     * Lock names are server-wide in MariaDB; the database name keeps two
     * databases on one server from waiting for each other.
     */
    private function lockName(): string
    {
        return substr('oci_migrate:' . (string) $this->db->fetchOne('SELECT DATABASE()'), 0, 64);
    }
}
