<?php

declare(strict_types=1);

namespace OCI\Banner\Service;

use OCI\Admin\Service\AuditLogService;
use OCI\Banner\Exception\BannerRuleException;
use OCI\Banner\Repository\BannerRepositoryInterface;
use OCI\Site\Service\SiteActor;

/**
 * The texts of a site's banners, per language: reading them for an editor
 * and saving them.
 *
 * Shared by the dashboard (BannerListHandler, BannerContentUpdateHandler)
 * and the Shopify admin's API. The caller has proven the site is the
 * actor's; this class proves the banner id is one of the site's banners.
 */
final class BannerContentService
{
    public function __construct(
        private readonly BannerRepositoryInterface $bannerRepo,
        private readonly ScriptGenerationService $scriptService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /** The field category of the IAB TCF texts. */
    public const IAB_CATEGORY = 'iab';

    /** The key prefix of every IAB TCF text. */
    public const IAB_FIELD_PREFIX = 'iab_';

    /**
     * Is this field group the IAB TCF texts? Those come with TCF, a paid
     * feature: without it they are shown locked and not saved.
     *
     * @param array<string, mixed> $group
     */
    public static function isIabGroup(array $group): bool
    {
        if (($group['category_key'] ?? null) === self::IAB_CATEGORY) {
            return true;
        }

        $fields = \is_array($group['fields'] ?? null) ? $group['fields'] : [];
        if ($fields === []) {
            return false;
        }
        foreach ($fields as $field) {
            if (!str_starts_with((string) ($field['field_key'] ?? ''), self::IAB_FIELD_PREFIX)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The field groups of a banner's template and the values of every
     * language asked for: the site's own text where it has one, the
     * template's default otherwise.
     *
     * Each group carries `locked`: true for the IAB TCF texts when the
     * site's plan has no TCF ($iabAllowed false). The texts stay stored.
     *
     * @param list<int> $languageIds
     * @return array{fieldGroups: list<array<string, mixed>>, values: array<int, array<mixed>>}
     */
    public function texts(int $siteBannerId, int $templateId, array $languageIds, bool $iabAllowed = true): array
    {
        $fieldGroups = $templateId > 0 ? $this->bannerRepo->getBannerFieldsGrouped($templateId) : [];
        foreach ($fieldGroups as $i => $group) {
            $fieldGroups[$i]['locked'] = !$iabAllowed && self::isIabGroup($group);
        }

        $values = [];
        foreach ($languageIds as $langId) {
            $langValues = $this->bannerRepo->getSiteBannerFieldValues($siteBannerId, $langId);
            if ($langValues === [] && $templateId > 0) {
                $langValues = $this->bannerRepo->getDefaultFieldValues($templateId, $langId);
            }
            $values[$langId] = $langValues;
        }

        return ['fieldGroups' => $fieldGroups, 'values' => $values];
    }

    /**
     * The banner row of this site with this id, or null.
     *
     * @return array<string, mixed>|null
     */
    public function bannerOfSite(int $siteId, int $siteBannerId): ?array
    {
        foreach ($this->bannerRepo->getSiteBannerSettings($siteId) as $row) {
            if ((int) ($row['id'] ?? 0) === $siteBannerId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Save texts of one language on one banner of the site, or on every
     * banner of it (matched by field key) when $applyToAll.
     *
     * Without TCF ($iabAllowed false) the IAB TCF texts are dropped from the
     * save and their keys returned, for the editor to report like the other
     * plan-locked settings. What was stored before stays stored.
     *
     * @param array<int|string, mixed> $fields field id → value
     * @return list<string> the keys of the texts dropped by the plan
     *
     * @throws BannerRuleException when the banner is not one of the site's
     */
    public function saveTexts(int $siteId, int $siteBannerId, int $languageId, array $fields, bool $applyToAll, SiteActor $actor, bool $iabAllowed = true): array
    {
        if ($siteBannerId <= 0 || $languageId <= 0) {
            throw new BannerRuleException('Missing required fields', 422);
        }

        // The banner is addressed by its own id, so it must be one of this
        // site's banners: owning a site says nothing about the id posted.
        $siteBanners = $this->bannerRepo->getSiteBannerSettings($siteId);
        if (!\in_array($siteBannerId, array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $siteBanners), true)) {
            throw new BannerRuleException('Not found', 404);
        }

        $planLocked = [];
        if (!$iabAllowed) {
            $templateId = 0;
            foreach ($siteBanners as $row) {
                if ((int) ($row['id'] ?? 0) === $siteBannerId) {
                    $templateId = (int) ($row['banner_template_id'] ?? 0);
                }
            }
            $iabKeys = $this->iabFieldKeys($templateId);
            foreach (array_keys($fields) as $fieldId) {
                $key = $iabKeys[(int) $fieldId] ?? null;
                if ($key !== null) {
                    unset($fields[$fieldId]);
                    $planLocked[] = $key;
                }
            }
            if ($fields === [] && $planLocked !== []) {
                return $planLocked;
            }
        }

        $written = [$siteBannerId => $fields];

        // Saving to every banner of the site: the GDPR and CCPA templates are
        // separate field sets, so the same text is matched by field key, not by
        // id. A text this banner's template does not have is skipped rather
        // than invented — most fields belong to one law only.
        if ($applyToAll) {
            $written = $this->fanOutByFieldKey($siteBanners, $siteBannerId, $fields);
        }

        foreach ($written as $bannerId => $bannerFields) {
            foreach ($bannerFields as $fieldId => $value) {
                $this->bannerRepo->upsertFieldTranslation(
                    (int) $bannerId,
                    (int) $fieldId,
                    $languageId,
                    (string) $value,
                );
            }
        }

        // Regenerate the consent script after content change
        $this->scriptService->generate($siteId);

        $this->auditLogService->log(
            userId: $actor->userId,
            action: 'update',
            entityType: 'BannerContent',
            entityId: $siteBannerId,
            newValues: ['language_id' => $languageId, 'field_count' => \count($fields), 'site_id' => $siteId, 'channel' => $actor->channel],
            ipAddress: $actor->ipAddress,
            userAgent: $actor->userAgent,
        );

        return $planLocked;
    }

    /**
     * field id → field key of the IAB TCF texts of one banner template.
     *
     * @return array<int, string>
     */
    private function iabFieldKeys(int $templateId): array
    {
        if ($templateId === 0) {
            return [];
        }

        $keys = [];
        foreach ($this->bannerRepo->getBannerFieldsGrouped($templateId) as $group) {
            $iabGroup = self::isIabGroup($group);
            foreach ($group['fields'] ?? [] as $field) {
                $key = (string) ($field['field_key'] ?? '');
                if ($iabGroup || str_starts_with($key, self::IAB_FIELD_PREFIX)) {
                    $keys[(int) $field['id']] = $key;
                }
            }
        }

        return $keys;
    }

    /**
     * The same texts for every banner of the site, addressed by each
     * template's own field ids.
     *
     * @param list<array<string, mixed>> $siteBanners the site's banner rows
     * @param array<int|string, mixed> $fields field id → value, as posted
     * @return array<int, array<int|string, mixed>> banner id → its own field id → value
     */
    private function fanOutByFieldKey(array $siteBanners, int $postedBannerId, array $fields): array
    {
        $templateOf = [];
        foreach ($siteBanners as $row) {
            $templateOf[(int) ($row['id'] ?? 0)] = (int) ($row['banner_template_id'] ?? 0);
        }

        $keyOf = $this->fieldKeys($templateOf[$postedBannerId] ?? 0);
        $out = [];

        foreach ($templateOf as $bannerId => $templateId) {
            if ($bannerId === 0) {
                continue;
            }
            if ($bannerId === $postedBannerId) {
                $out[$bannerId] = $fields;
                continue;
            }

            $mapped = BannerContent::mapFieldsByKey($fields, $keyOf, $this->fieldKeys($templateId));
            if ($mapped !== []) {
                $out[$bannerId] = $mapped;
            }
        }

        return $out === [] ? [$postedBannerId => $fields] : $out;
    }

    /**
     * field id → field key for one banner template.
     *
     * @return array<int, string>
     */
    private function fieldKeys(int $templateId): array
    {
        if ($templateId === 0) {
            return [];
        }

        $keys = [];
        foreach ($this->bannerRepo->getBannerFieldsGrouped($templateId) as $group) {
            foreach ($group['fields'] ?? [] as $field) {
                $keys[(int) $field['id']] = (string) $field['field_key'];
            }
        }

        return $keys;
    }
}
