<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

/**
 * The free plan's rules, as pure functions.
 *
 * The free plan is limited by domains, never by views: one domain, no page
 * view limit, no time limit. What it leaves out is gated by value. Every
 * place that enforces it (the loader and banner generation, the banner
 * settings, the language and scan limits, the consent logs) asks this class,
 * so the rule is written once and tested once.
 *
 * Fall-back rules, which hold at every plan change, a cancelled subscription,
 * a failed payment or an expired trial:
 *
 * - The banner and the consent signals never stop. The account's first domain
 *   falls back to the free plan and keeps its banner.
 * - Advanced Consent Mode becomes basic mode (Google tags wait for consent).
 * - TCF is switched off in the banner and in the string together, never half.
 * - The Meta, Microsoft UET, Microsoft Clarity and Amazon consent signals are
 *   switched off; basic Google Consent Mode keeps running.
 * - Languages beyond the free allowance stay stored but are not served.
 * - Consent logs beyond the free window are locked, not deleted: an upgrade
 *   brings them back. Locked logs are kept for {@see self::LOCKED_DAYS} days
 *   and then removed (FreePlanRetentionService in the Billing module). The clock starts on the
 *   day the site was first seen on the free plan, so a log is removed only
 *   once it has been locked for the full 90 days.
 * - Earlier scan results stay as they are; only new scans stop at the free
 *   page limit.
 *
 * Stored settings are never rewritten by a fall-back. The limits are applied
 * when a bundle is built or a page is read, so an upgrade restores the
 * customer's own choices with nothing to migrate.
 */
final class FreePlanRules
{
    /** Google Consent Mode advanced mode: Google tags load before consent and send cookieless pings. */
    public const ADVANCED_CONSENT_MODE = 'google_consent_mode_advanced';

    /** IAB TCF; the key name predates TCF 2.4 and is kept so existing plans keep matching. */
    public const TCF = 'iab_tcf_2_2_and_2_3_support';

    /**
     * The consent signals sent to the ad and analytics platforms beyond
     * Google: Meta, Microsoft UET, Microsoft Clarity and Amazon. One key
     * for the four switches; every paid plan carries it, the free plan does
     * not. Basic Google Consent Mode stays free.
     *
     * Applied where a bundle is built ({@see self::adPlatformConsent()}), so
     * an existing free site stops sending them on its next build while its
     * stored choice stays for an upgrade.
     */
    public const AD_PLATFORM_CONSENT = 'microsoft_clarity_amazon_consent';

    /** The site settings {@see self::AD_PLATFORM_CONSENT} covers. */
    public const AD_PLATFORM_SWITCHES = ['meta_consent_enabled', 'uet_enabled', 'clarity_enabled', 'amazon_consent_enabled'];

    /**
     * Scheduled cookie scans: the schedule control (once or monthly, date,
     * time) and the scheduler running a site's schedule. Every paid plan
     * carries the key; the free plan does not. A free site keeps its first
     * scan and manual scans.
     *
     * The free plan has no automatic monthly scan to protect: the only
     * recurring scan is the one a schedule sets up, so the whole schedule is
     * paid and the pricing page drops the free monthly-scan line.
     */
    public const SCAN_SCHEDULE = 'automatic_monthly_cookie_scans';

    public const BRANDING = 'custom_branding';

    public const LOG_EXPORT = 'consent_log_export';

    /**
     * A/B testing of banners: a paid feature.
     * Every paid plan carries the key, the legacy personal and business plans
     * included, so no paying customer loses it; the free plan does not.
     */
    public const AB_TESTING = 'ab_testing';

    /** Revenue impact, the full view: the money figures, signals and ad-platform connections. */
    public const REVENUE_IMPACT = 'revenue_impact';

    /** The agency dashboard; who reaches it is still the partner approval, the plan only marks the menu. */
    public const AGENCY_DASHBOARD = 'agency_dashboard';

    /**
     * The privacy frameworks a free site may add: GDPR, with the ePrivacy
     * Directive riding along as the banner display already treats the two
     * (either one means a GDPR banner). Every other framework, CCPA/CPRA
     * included, comes with a paid plan. A framework a site already holds
     * stays, see {@see self::frameworkAllowed()}.
     *
     * The one list for the web app (framework page and site creation) and the
     * Shopify app.
     */
    public const FREE_FRAMEWORKS = ['gdpr', 'eprivacy_directive'];

    /**
     * The feature key of every framework beyond {@see self::FREE_FRAMEWORKS}
     * (LGPD, POPIA and the other global laws): every paid plan carries it,
     * the free plan does not. The web app's framework page asks it.
     */
    public const GLOBAL_FRAMEWORKS = 'lgpd_popia_global_frameworks';

    /**
     * IAB GPP, the per-site switch: paid plans
     * only. It passes on the choices made under the US laws and IAB TCF, both
     * paid, so it goes with the frameworks key instead of a key of its own.
     */
    public const GPP = self::GLOBAL_FRAMEWORKS;

    public const LIMIT_DOMAINS = 'max_domains';

    public const LIMIT_LANGUAGES = 'max_languages';

    public const LIMIT_SCAN_PAGES = 'pages_per_scan';

    public const LIMIT_LOG_DAYS = 'log_retention_days';

    /** How long locked consent logs wait for an upgrade before they are removed. */
    public const LOCKED_DAYS = 90;

    /**
     * Is a feature on for this set of feature keys?
     *
     * @param list<string>|null $featureKeys null means unrestricted (the
     *                                       self-hosted edition, an enterprise
     *                                       account)
     */
    public static function allows(?array $featureKeys, string $feature): bool
    {
        return $featureKeys === null || \in_array($feature, $featureKeys, true);
    }

    /**
     * May a site add or keep this privacy framework: a paid plan may have
     * any, a free site the {@see self::FREE_FRAMEWORKS} and any it already
     * holds (kept, never removed behind the owner's back).
     *
     * @param list<string> $held the framework ids the site holds now
     */
    public static function frameworkAllowed(string $id, bool $paid, array $held = []): bool
    {
        return $paid || \in_array($id, self::FREE_FRAMEWORKS, true) || \in_array($id, $held, true);
    }

    /**
     * The tag_fire_enabled value a bundle is built with: advanced mode only
     * when the plan carries it, basic mode otherwise.
     */
    public static function tagFire(int $stored, bool $advancedAllowed): int
    {
        return $stored === 1 && $advancedAllowed ? 1 : 0;
    }

    /**
     * The iab_support value a bundle is built with. Off means off in the
     * banner and in the string: the generator decides both from this one value.
     */
    public static function iabSupport(int $stored, bool $tcfAllowed): int
    {
        return $stored === 1 && $tcfAllowed ? 1 : 0;
    }

    /**
     * The value a bundle is built with for one of the
     * {@see self::AD_PLATFORM_SWITCHES}: the stored choice only when the plan
     * carries the feature, off otherwise.
     */
    public static function adPlatformConsent(int $stored, bool $allowed): int
    {
        return $stored === 1 && $allowed ? 1 : 0;
    }

    /**
     * The site languages a bundle serves: the site's own list, default first,
     * cut to the plan's allowance. 0 means no cap. The rest stay stored.
     *
     * @param list<array<string, mixed>> $siteLanguages ordered default first
     *
     * @return list<array<string, mixed>>
     */
    public static function servedLanguages(array $siteLanguages, int $max): array
    {
        $siteLanguages = array_values($siteLanguages);
        if ($max <= 0 || \count($siteLanguages) <= $max) {
            return $siteLanguages;
        }

        usort($siteLanguages, static fn (array $a, array $b): int => (int) ($b['is_default'] ?? 0) <=> (int) ($a['is_default'] ?? 0));

        return \array_slice($siteLanguages, 0, $max);
    }

    /**
     * The first day a plan may read consent logs from, as Y-m-d, or null for
     * no window. Older rows are locked, not deleted.
     */
    public static function logWindowStart(int $retentionDays, \DateTimeImmutable $now): ?string
    {
        if ($retentionDays <= 0) {
            return null;
        }

        return $now->modify('-' . $retentionDays . ' days')->format('Y-m-d');
    }

    /**
     * A requested date_from, moved forward to the start of the window when it
     * asks for more than the plan reads. An empty request starts at the window.
     */
    public static function clampDateFrom(string $dateFrom, ?string $windowStart): string
    {
        if ($windowStart === null) {
            return $dateFrom;
        }

        $requested = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom);
        if ($requested === false || $requested->format('Y-m-d') < $windowStart) {
            return $windowStart;
        }

        return $requested->format('Y-m-d');
    }

    /**
     * The first day on which a site's locked logs may be removed: 90 days
     * after it was first seen on the free plan. Until then an upgrade brings
     * everything back.
     */
    public static function removalStartsOn(\DateTimeImmutable $freeSince): \DateTimeImmutable
    {
        return $freeSince->setTime(0, 0)->modify('+' . self::LOCKED_DAYS . ' days');
    }

    /**
     * The day before which a free site's consent logs are removed, as Y-m-d,
     * or null when nothing may be removed yet.
     *
     * A log dated d is locked from d + retention. It is removed only once it
     * has been locked for LOCKED_DAYS, so the cutoff is today minus
     * (retention + LOCKED_DAYS), and nothing is removed before the site has
     * been on the free plan for LOCKED_DAYS. A log on the cutoff day itself
     * is kept, so the rule never removes a day early.
     */
    public static function removalCutoff(int $retentionDays, \DateTimeImmutable $freeSince, \DateTimeImmutable $now): ?string
    {
        if ($retentionDays <= 0 || $now < self::removalStartsOn($freeSince)) {
            return null;
        }

        return $now->modify('-' . ($retentionDays + self::LOCKED_DAYS) . ' days')->format('Y-m-d');
    }

    /**
     * A report period in days, cut to the window. 0 retention means no cap.
     */
    public static function clampDays(int $days, int $retentionDays): int
    {
        return $retentionDays > 0 ? min($days, $retentionDays) : $days;
    }

    /**
     * Which of an account's active sites stay on the free plan when it falls
     * back, and which are paused: the oldest ones are kept, as on every other
     * domain limit in the product.
     *
     * @param list<int> $activeSiteIds
     *
     * @return array{keep: list<int>, pause: list<int>}
     */
    public static function splitForFallback(array $activeSiteIds, int $maxDomains): array
    {
        $ids = array_values(array_map('intval', $activeSiteIds));
        sort($ids);

        if ($maxDomains <= 0) {
            return ['keep' => $ids, 'pause' => []];
        }

        return [
            'keep' => \array_slice($ids, 0, $maxDomains),
            'pause' => \array_slice($ids, $maxDomains),
        ];
    }
}
