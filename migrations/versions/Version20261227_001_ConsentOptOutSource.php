<?php

declare(strict_types=1);

namespace OCI\Database\Migrations;

use OCI\Infrastructure\Database\Migration;

/**
 * How a US visitor's opt-out came: 'box' (ticked and saved), 'gpc' (the
 * browser's signal, no click) or 'gpc_choice' (saved while the browser sent
 * the signal). NULL for every other record, older ones included.
 */
final class Version20261227_001_ConsentOptOutSource extends Migration
{
    public function getDescription(): string
    {
        return 'Add the optional opt_out_source column to oci_consents';
    }

    public function up(): void
    {
        $this->sql("ALTER TABLE `oci_consents`
            ADD COLUMN `opt_out_source` VARCHAR(16) NULL DEFAULT NULL
                COMMENT 'US opt-out: box, gpc or gpc_choice'");
    }

    public function down(): void
    {
        $this->sql('ALTER TABLE `oci_consents` DROP COLUMN `opt_out_source`');
    }
}
