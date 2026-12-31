<?php

declare(strict_types=1);

namespace OCI\Site\Service;

use OCI\Scanning\Repository\ScanRepositoryInterface;
use OCI\Site\Repository\PageviewRepositoryInterface;
use OCI\Site\Repository\SiteConfigRepositoryInterface;
use OCI\Site\Repository\SiteRepositoryInterface;

/**
 * The five setup steps of a site, each derived from a fact stored on the
 * site:
 *
 * 1. `template`  oci_sites.template_applied is set.
 * 2. `scan`      a completed scan exists (any channel, the schedule too).
 * 3. `customise` site config `setup_customised_at`: the first banner save
 *                from any channel, or "It looks right as it is".
 * 4. `embed`     site config `embed_active_at` (the admin saw the theme app
 *                embed active), or the banner has loaded on the storefront;
 *                and, when the caller passes the published theme's embed
 *                state, not `off` or `missing` there.
 * 5. `verify`    site config `first_banner_load_on`: the first day with a
 *                banner load, written once when it is first seen.
 *
 * `wizard` says where the Shopify admin opens: `open` (the
 * setup wizard, until the merchant chose), `later` ("Set up later": the home,
 * with a "Finish setup" banner) or `finished` (the choice "Finish setup" or
 * "Skip and finish setup", or all five steps done). Kept as the site config
 * row `setup_wizard`.
 *
 * `frameworks` is the Shopify wizard's step 1, next to the five
 * steps but not one of them, so the count and `complete` stay as they were:
 * done once the merchant confirmed the frameworks there (site config row
 * `setup_frameworks_at`), or when the template step is done or the wizard
 * was closed ("Set up later" or finished), so such a store is never sent
 * back to step 1.
 *
 * Nothing is kept in the browser, so the steps survive a reload and turn
 * done when the work is finished on another screen. The two facts without a
 * column are site-scoped rows in oci_configuration (no schema change), each
 * written once: a second call keeps the first date.
 *
 * Reads only site-keyed repositories, so the dashboard's wizard can move
 * onto it later; for now only the Shopify admin uses it.
 */
final class SetupProgressService
{
    public const CUSTOMISED_KEY = 'setup_customised_at';
    public const EMBED_KEY = 'embed_active_at';
    public const FIRST_LOAD_KEY = 'first_banner_load_on';
    public const WIZARD_KEY = 'setup_wizard';
    public const FRAMEWORKS_KEY = 'setup_frameworks_at';
    /**
     * The merchant said Shopify's own cookie banner is switched off (or was
     * never on), from the home's Next steps. Conzent cannot read
     * that Shopify setting, so the merchant's word is the fact.
     */
    public const SHOPIFY_BANNER_KEY = 'shopify_banner_off_at';
    /** The day the setup facts were last reset by a reinstall. */
    public const RESET_KEY = 'setup_reset_on';

    /** What the merchant chose in the setup wizard. */
    public const WIZARD_CHOICES = ['later', 'finished'];

    public const STEPS = ['template', 'scan', 'customise', 'embed', 'verify'];

    public function __construct(
        private readonly SiteRepositoryInterface $sites,
        private readonly ScanRepositoryInterface $scans,
        private readonly PageviewRepositoryInterface $pageviews,
        private readonly SiteConfigRepositoryInterface $config,
    ) {}

    /**
     * @return array{
     *     steps: list<array<string, mixed>>,
     *     done: int,
     *     total: int,
     *     complete: bool,
     *     current: string|null,
     *     wizard: 'open'|'later'|'finished',
     *     frameworks: array{done: bool, done_at: string|null, confirmed: bool},
     *     shopify_banner: array{done: bool, done_at: string|null}
     * }
     */
    public function forSite(int $siteId, ?string $themeEmbed = null): array
    {
        $site = $this->sites->findById($siteId) ?? [];
        $template = trim((string) ($site['template_applied'] ?? ''));

        $scan = $this->scans->getLastCompletedScan($siteId);
        $running = $this->scans->hasActiveScan($siteId);

        $customisedAt = $this->config->get($siteId, self::CUSTOMISED_KEY);
        $embedAt = $this->config->get($siteId, self::EMBED_KEY);
        $firstLoad = $this->noteFirstBannerLoad($siteId);

        // Step 4 follows the published theme when the caller read it: a
        // theme with the embed off or missing (a new theme) undoes it, though
        // the stored facts stay for when it is on again.
        $embedProved = $embedAt !== null || $firstLoad !== null;
        $embedOff = \in_array($themeEmbed, ['off', 'missing'], true);
        $embedDone = $embedProved && !$embedOff;
        $wizard = $this->config->get($siteId, self::WIZARD_KEY);

        $steps = [
            [
                'key' => 'template',
                'done' => $template !== '',
                'done_at' => null,
                'template' => $template !== '' ? $template : null,
                'template_label' => $template !== '' ? self::templateLabel($template) : null,
            ],
            [
                'key' => 'scan',
                'done' => $scan !== null,
                'done_at' => $scan !== null ? self::stamp($scan['completed_at'] ?? $scan['created_at'] ?? null) : null,
                'running' => $running,
                'scan' => $scan === null ? null : [
                    'id' => (int) ($scan['id'] ?? 0),
                    'pages' => (int) ($scan['total_pages'] ?? 0),
                    'cookies' => (int) ($scan['total_cookies'] ?? 0),
                    'categories' => (int) ($scan['total_categories'] ?? 0),
                ],
            ],
            [
                'key' => 'customise',
                'done' => $customisedAt !== null,
                'done_at' => $customisedAt,
            ],
            [
                'key' => 'embed',
                'done' => $embedDone,
                'done_at' => $embedDone ? ($embedAt ?? $firstLoad) : null,
                // Which fact proved it: the admin saw the embed on, or the
                // storefront loaded the banner before the admin looked.
                'source' => $embedDone ? ($embedAt !== null ? 'theme' : ($firstLoad !== null ? 'storefront' : null)) : null,
                // Done once, and the published theme holds the embed switched
                // off now. A theme without the embed at all (`missing`: never
                // saved there, or a theme just published) is `not_saved`, not
                // switched off.
                'switched_off' => $themeEmbed === 'off' && $embedProved,
                'not_saved' => $themeEmbed === 'missing',
                // A fact on record says it was on once, whatever the theme
                // says now; the home then offers activation even while an
                // earlier step is open, so the record never hides it.
                'recorded' => $embedProved,
            ],
            [
                'key' => 'verify',
                'done' => $firstLoad !== null,
                // A day, not a time: page views are counted per day.
                'done_at' => $firstLoad,
            ],
        ];

        $done = \count(array_filter($steps, static fn (array $step): bool => $step['done']));
        $current = null;
        foreach ($steps as $step) {
            if (!$step['done']) {
                $current = $step['key'];
                break;
            }
        }

        $wizardState = $done === \count($steps)
            ? 'finished'
            : (\in_array($wizard, self::WIZARD_CHOICES, true) ? $wizard : 'open');
        $frameworksAt = $this->config->get($siteId, self::FRAMEWORKS_KEY);
        // A template counts as frameworks chosen only for a store from before
        // step 1 existed; a store installed again confirms them anew, with
        // what the site holds ticked.
        $reinstalled = $this->config->get($siteId, self::RESET_KEY) !== null;
        $shopifyBannerAt = $this->config->get($siteId, self::SHOPIFY_BANNER_KEY);

        return [
            'steps' => $steps,
            'done' => $done,
            'total' => \count($steps),
            'complete' => $done === \count($steps),
            'current' => $current,
            'wizard' => $wizardState,
            'frameworks' => [
                'done' => $frameworksAt !== null || ($template !== '' && !$reinstalled) || $wizardState !== 'open',
                'done_at' => $frameworksAt,
                'confirmed' => $frameworksAt !== null,
            ],
            // Not one of the five steps either: a Next steps item on the home.
            'shopify_banner' => [
                'done' => $shopifyBannerAt !== null,
                'done_at' => $shopifyBannerAt,
            ],
        ];
    }

    /**
     * The facts that say the setup was done, which a Shopify store installed
     * again after an uninstall starts without: the wizard's
     * choice, the frameworks confirmed, the embed seen on and the first
     * banner load. The site, its banners and settings, the template and the
     * scan stay, so the wizard opens at its first step with what the site
     * already holds. Idempotent.
     */
    public const REINSTALL_RESET_KEYS = [self::WIZARD_KEY, self::FRAMEWORKS_KEY, self::EMBED_KEY, self::FIRST_LOAD_KEY];

    /** @return int the rows removed */
    public function resetForReinstall(int $siteId, ?\DateTimeImmutable $now = null): int
    {
        if ($siteId <= 0) {
            return 0;
        }
        $removed = $this->config->remove($siteId, self::REINSTALL_RESET_KEYS);
        // Page views from before the reinstall are not a banner load of this
        // install: the first load is looked for from this day on.
        $this->config->set($siteId, self::RESET_KEY, ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'));

        return $removed;
    }

    /** The Shopify wizard's step 1 done: the merchant confirmed the frameworks. */
    public function markFrameworksConfirmed(int $siteId, ?\DateTimeImmutable $now = null): bool
    {
        return $this->config->setOnce($siteId, self::FRAMEWORKS_KEY, ($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'));
    }

    /**
     * The merchant's choice in the setup wizard: `later` or `finished`.
     * Overwrites, so "Set up later" can be followed by "Finish setup".
     *
     * @throws \InvalidArgumentException for any other word
     */
    public function chooseWizard(int $siteId, string $choice): void
    {
        if (!\in_array($choice, self::WIZARD_CHOICES, true)) {
            throw new \InvalidArgumentException('Unknown choice');
        }
        $this->config->set($siteId, self::WIZARD_KEY, $choice);
    }

    /** Step 3 done: the banner was saved, or the merchant keeps it as it is. */
    public function markCustomised(int $siteId, ?\DateTimeImmutable $now = null): bool
    {
        return $this->config->setOnce($siteId, self::CUSTOMISED_KEY, ($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'));
    }

    /** The merchant switched off Shopify's own cookie banner. */
    public function markShopifyBannerOff(int $siteId, ?\DateTimeImmutable $now = null): bool
    {
        return $this->config->setOnce($siteId, self::SHOPIFY_BANNER_KEY, ($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'));
    }

    /** Step 4 done: the admin saw the theme app embed active. */
    public function markEmbedActive(int $siteId, ?\DateTimeImmutable $now = null): bool
    {
        return $this->config->setOnce($siteId, self::EMBED_KEY, ($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'));
    }

    /**
     * The first day the banner loaded, stored the first time it is seen so
     * it stays when old page view rows go. Null until a load is on record.
     */
    public function noteFirstBannerLoad(int $siteId): ?string
    {
        $stored = $this->config->get($siteId, self::FIRST_LOAD_KEY);
        if ($stored !== null) {
            return $stored;
        }

        $day = $this->pageviews->firstDayWithViews($siteId, $this->config->get($siteId, self::RESET_KEY));
        if ($day === null) {
            return null;
        }

        $this->config->setOnce($siteId, self::FIRST_LOAD_KEY, $day);

        return $this->config->get($siteId, self::FIRST_LOAD_KEY) ?? $day;
    }

    /** The dashboard's names for the four compliance templates. */
    public static function templateLabel(string $template): string
    {
        return match ($template) {
            'basic' => 'Google Consent Mode Basic',
            'advanced' => 'Google Consent Mode Advanced',
            'basic_tcf' => 'Google Consent Mode Basic + TCF',
            'advanced_tcf' => 'Google Consent Mode Advanced + TCF',
            // An agency's own template stores its name here.
            default => $template,
        };
    }

    private static function stamp(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : substr($text, 0, 19);
    }
}
