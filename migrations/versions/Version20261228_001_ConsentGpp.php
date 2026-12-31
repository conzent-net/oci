<?php

declare(strict_types=1);

namespace OCI\Database\Migrations;

use OCI\Infrastructure\Database\Migration;

/**
 * What a consent record says in IAB GPP, on a site with GPP on: the string,
 * the ids of its sections, the browser's Global Privacy Control signal and the
 * visitor's US state. NULL for every other record, older ones included.
 */
final class Version20261228_001_ConsentGpp extends Migration
{
    public function getDescription(): string
    {
        return 'Add the optional gpp_string, gpp_sections, gpc and region columns to oci_consents';
    }

    public function up(): void
    {
        $this->sql("ALTER TABLE `oci_consents`
            ADD COLUMN `gpp_string` VARCHAR(512) NULL DEFAULT NULL
                COMMENT 'IAB GPP string',
            ADD COLUMN `gpp_sections` VARCHAR(64) NULL DEFAULT NULL
                COMMENT 'GPP section ids in the string, comma separated',
            ADD COLUMN `gpc` TINYINT UNSIGNED NULL DEFAULT NULL
                COMMENT 'Global Privacy Control: 1 sent, 0 not sent',
            ADD COLUMN `region` VARCHAR(8) NULL DEFAULT NULL
                COMMENT 'US state, two letters'");
    }

    public function down(): void
    {
        $this->sql('ALTER TABLE `oci_consents`
            DROP COLUMN `gpp_string`,
            DROP COLUMN `gpp_sections`,
            DROP COLUMN `gpc`,
            DROP COLUMN `region`');
    }
}
