<?php

declare(strict_types=1);

namespace OCI\Database\Migrations;

use OCI\Infrastructure\Database\Migration;

/**
 * One store, one billing channel.
 *
 * - oci_subscriptions.channel: who bills the row. Every existing row, lifetime
 *   included, is a Stripe row, so the default is 'stripe'.
 * - oci_subscriptions.site_id: the site a Shopify row covers (a Shopify plan
 *   is per store, so per site). Stripe rows cover an account and keep NULL;
 *   the unique key allows any number of NULLs and at most one Shopify row
 *   per site.
 * - oci_users.login_disabled: the internal owner record of a shop can never
 *   sign in. No existing user changes.
 *
 * Additive only: existing customers see no change.
 */
final class Version20261209_001_ShopifyChannel extends Migration
{
    public function getDescription(): string
    {
        return 'Add oci_subscriptions.channel and site_id, oci_users.login_disabled (Shopify billing channel)';
    }

    public function up(): void
    {
        // The self-hosted edition ships without the cloud billing tables
        // (scripts/publish.php excludes their migrations); it still gets
        // login_disabled, which the core login reads.
        if ($this->tableExists('oci_subscriptions')) {
            $this->subscriptionColumns();
        }

        $this->sql("ALTER TABLE `oci_users`
            ADD COLUMN IF NOT EXISTS `login_disabled` TINYINT(1) NOT NULL DEFAULT 0
                COMMENT '1 = may never sign in (internal owner record of a Shopify shop)'");
    }

    private function subscriptionColumns(): void
    {
        $this->sql("ALTER TABLE `oci_subscriptions`
            ADD COLUMN IF NOT EXISTS `channel` VARCHAR(20) NOT NULL DEFAULT 'stripe'
                COMMENT 'Who bills this row: stripe, shopify' AFTER `user_id`,
            ADD COLUMN IF NOT EXISTS `site_id` INT UNSIGNED NULL DEFAULT NULL
                COMMENT 'The site a shopify row covers; NULL for stripe rows' AFTER `channel`");

        $this->sql('ALTER TABLE `oci_subscriptions`
            ADD UNIQUE KEY IF NOT EXISTS `uq_sub_channel_site` (`channel`, `site_id`)');

        $this->sql('ALTER TABLE `oci_subscriptions`
            ADD CONSTRAINT `fk_sub_site` FOREIGN KEY IF NOT EXISTS (`site_id`)
                REFERENCES `oci_sites` (`id`) ON DELETE CASCADE');
    }

    public function down(): void
    {
        if ($this->tableExists('oci_subscriptions')) {
            $this->sql('ALTER TABLE `oci_subscriptions` DROP FOREIGN KEY IF EXISTS `fk_sub_site`');
            $this->sql('ALTER TABLE `oci_subscriptions` DROP INDEX IF EXISTS `uq_sub_channel_site`');
            $this->sql('ALTER TABLE `oci_subscriptions` DROP COLUMN IF EXISTS `site_id`, DROP COLUMN IF EXISTS `channel`');
        }
        $this->sql('ALTER TABLE `oci_users` DROP COLUMN IF EXISTS `login_disabled`');
    }
}
