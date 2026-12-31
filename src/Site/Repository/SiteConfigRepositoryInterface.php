<?php

declare(strict_types=1);

namespace OCI\Site\Repository;

/**
 * Site-scoped values kept as rows in oci_configuration (scope `site`,
 * scope_id the site), for facts about a site that have no column of their
 * own, such as the setup progress of the Shopify home.
 */
interface SiteConfigRepositoryInterface
{
    /** The stored value, or null when the site has none. */
    public function get(int $siteId, string $key): ?string;

    /**
     * Store a value only when the site has none yet; an existing value is
     * kept. True when this call wrote it.
     */
    public function setOnce(int $siteId, string $key, string $value): bool;

    /** Store a value, replacing the one the site has (such as the Shopify store's published theme). */
    public function set(int $siteId, string $key, string $value): void;

    /**
     * Remove these values from the site; keys it does not have are skipped.
     *
     * @param list<string> $keys
     *
     * @return int the rows removed
     */
    public function remove(int $siteId, array $keys): int;
}
