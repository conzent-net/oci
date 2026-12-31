<?php

declare(strict_types=1);

namespace OCI\Banner\Service;

use OCI\Banner\Exception\BannerRuleException;

/**
 * A site's Google Tag Manager values: the container the consent script loads
 * consent-aware, and the name of its data layer.
 *
 * Both are stored on the site row (`gtm_container_id`, `gtm_data_layer`) and
 * read by {@see ScriptGenerationService} into the bundle's config
 * (`gtmContainerId`, `gtmDataLayer`, served as `gtm_id` and `gtm_dl`). The
 * runtime loads `googletagmanager.com/gtm.js?id=<container>` and names
 * `window[<data layer>]`, so only a real container id and a plain JavaScript
 * name are stored.
 */
final class GtmSettings
{
    /** GTM- and the container's public id, as Google issues it. */
    public const CONTAINER_PATTERN = '/^GTM-[A-Z0-9]{4,12}$/';

    /** A plain JavaScript name, as `window[...]` takes it. */
    public const DATA_LAYER_PATTERN = '/^[A-Za-z_$][A-Za-z0-9_$]{0,63}$/';

    /** The data layer the runtime uses when none is set. */
    public const DEFAULT_DATA_LAYER = 'dataLayer';

    private function __construct(
        public readonly ?string $containerId,
        public readonly ?string $dataLayer,
    ) {}

    /**
     * The values to store, from what an editor posted. An empty container id
     * removes GTM; an empty data layer stores none, so the runtime's default
     * applies.
     *
     * @throws BannerRuleException with the field and the reason when a value is refused
     */
    public static function fromInput(mixed $containerId, mixed $dataLayer): self
    {
        $container = strtoupper(trim(\is_scalar($containerId) ? (string) $containerId : ''));
        if ($container !== '' && preg_match(self::CONTAINER_PATTERN, $container) !== 1) {
            throw new BannerRuleException('That is not a Google Tag Manager container ID', 422, [
                'gtm_container_id' => 'Use the ID from Tag Manager: GTM- followed by 4 to 12 letters or digits, for example GTM-ABC1234.',
            ]);
        }

        $layer = trim(\is_scalar($dataLayer) ? (string) $dataLayer : '');
        if ($layer !== '' && preg_match(self::DATA_LAYER_PATTERN, $layer) !== 1) {
            throw new BannerRuleException('That is not a usable data layer name', 422, [
                'gtm_data_layer' => 'Use letters, digits, _ or $, not starting with a digit, or leave it empty for dataLayer.',
            ]);
        }

        return new self($container !== '' ? $container : null, $layer !== '' ? $layer : null);
    }

    /**
     * The values the bundle's config carries for a site row: the container
     * (empty when none) and the data layer (the default when none).
     *
     * @param array<string, mixed> $site
     * @return array{gtmContainerId: string, gtmDataLayer: string}
     */
    public static function configOf(array $site): array
    {
        return [
            'gtmContainerId' => trim((string) ($site['gtm_container_id'] ?? '')),
            'gtmDataLayer' => trim((string) ($site['gtm_data_layer'] ?? '')) ?: self::DEFAULT_DATA_LAYER,
        ];
    }
}
