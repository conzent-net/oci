<?php

declare(strict_types=1);

namespace OCI\Database\Migrations;

use OCI\Infrastructure\Database\Migration;

/**
 * The US opt-out ("Do Not Sell", Global Privacy Control, rules per state) is
 * on by default: the row `us_opt_out` = `1` for all sites. An install that
 * already has a row for all sites keeps it, whatever its value, and a site's
 * own row keeps winning over it. A site's script follows when it is generated
 * again.
 */
final class Version20261230_001_UsOptOutDefault extends Migration
{
    public function getDescription(): string
    {
        return 'Turn the US opt-out on by default, keeping a value that is already set';
    }

    public function up(): void
    {
        // Looked up first: the unique key does not hold for a NULL scope_id.
        $existing = $this->db->fetchOne(
            "SELECT id FROM oci_configuration WHERE scope = 'global' AND scope_id IS NULL AND config_key = 'us_opt_out' LIMIT 1",
        );
        if ($existing !== false) {
            return;
        }

        $this->sql("INSERT INTO oci_configuration (scope, scope_id, config_key, config_value) VALUES ('global', NULL, 'us_opt_out', '1')");
    }

    public function down(): void
    {
        // Nothing to undo: this row cannot be told from one the operator set.
        // Set it to '0' to turn the opt-out off.
    }
}
