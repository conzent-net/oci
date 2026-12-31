<?php

declare(strict_types=1);

namespace OCI\Dashboard\Service;

/**
 * The free plan's upgrade moments: gated by value, never by volume.
 *
 * Each moment is a fact about the customer's own site that a paid plan
 * changes. They are shown together, once, in the plan card on the dashboard,
 * never as a pop-up, and only on the free plan. Nothing here counts views or
 * warns about a limit: the free plan has none to warn about.
 *
 * 1. google_tags: the last scan found Google Analytics or Google Ads cookies,
 *    and the site runs basic Consent Mode (the free plan's only mode), so
 *    Google gets nothing from visitors who decline.
 * 2. revenue_impact: the free view shows the consent rate and the EU share;
 *    what declined consent costs is the paid view.
 * 3. branding: the banner carries the "Powered by Conzent" line, and a third
 *    language needs a paid plan.
 * 4. tcf_ads: the site shows ads, said in the setup wizard or found by the
 *    last scan (ad network cookies), and TCF, which ad networks read in the
 *    EU, is a paid feature. Shown in the plan card with the others.
 *
 * The logs moment ({@see self::consentLogs()}) is the one exception to "the
 * plan card": it belongs where the locked rows are, on the consent log page,
 * and only when the site has consent logs older than the free window.
 */
final class UpgradeMoments
{
    public const GOOGLE_TAGS = 'google_tags';
    public const REVENUE_IMPACT = 'revenue_impact';
    public const BRANDING = 'branding';
    public const TCF_ADS = 'tcf_ads';
    public const CONSENT_LOGS = 'consent_logs';

    /** Cookie names set by Google Analytics. */
    private const GOOGLE_TAG_NAMES = ['_ga', '_gid'];

    /** Cookie name prefixes set by Google Analytics 4 (_ga_<id>) and Google Ads. */
    private const GOOGLE_TAG_PREFIXES = ['_ga_', '_gcl_', '_gac_'];

    /**
     * Cookie names set by ad networks that read a TCF string in the EU:
     * Google AdSense and Ad Manager, DoubleClick, Criteo, Taboola, Outbrain,
     * PubMatic, Xandr and the AdSense opt-out cookies.
     */
    private const AD_NETWORK_NAMES = [
        '__gads', '__gpi', '__eoi', 'ide', 'dsid', 'test_cookie',
        'cto_bundle', 'cto_bidid', 't_gid', 'obuid', 'kadusercookie',
        'khaos', 'uuid2', 'anj',
    ];

    /**
     * @param list<string> $cookieNames  cookie names from the site's last scan
     * @param int          $languageCount the languages the site has stored
     * @param bool         $showsAds     the setup wizard says the site shows ads
     *
     * @return list<array{key: string, title: string, text: string, url: string, cta: string}>
     */
    public static function build(string $domain, array $cookieNames, int $languageCount, int $maxFreeLanguages = 2, bool $showsAds = false): array
    {
        $moments = [];
        $domain = $domain !== '' ? $domain : 'your site';

        if ($showsAds || self::hasAdNetworkCookies($cookieNames)) {
            $moments[] = [
                'key' => self::TCF_ADS,
                'title' => 'Ads on ' . $domain,
                'text' => 'Ad networks such as Google AdSense read a TCF consent string from visitors in the EU. Without it they show fewer or only limited ads. A paid plan adds IAB TCF to your banner.',
                'url' => '/billing',
                'cta' => 'Get IAB TCF',
            ];
        }

        if (self::hasGoogleTagCookies($cookieNames)) {
            $moments[] = [
                'key' => self::GOOGLE_TAGS,
                'title' => 'Google tags found on ' . $domain,
                'text' => 'Your last scan found Google Analytics or Google Ads on ' . $domain . '. In basic Consent Mode Google gets nothing from visitors who decline. Advanced mode sends cookieless signals, so Google can model the conversions you would otherwise not see.',
                'url' => '/billing',
                'cta' => 'Get advanced Consent Mode',
            ];
        }

        $moments[] = [
            'key' => self::REVENUE_IMPACT,
            'title' => 'Your consent rate and EU share',
            'text' => 'See how many visitors accept and how much of your traffic is from the EU. A paid plan adds what declined consent costs you.',
            'url' => '/impact',
            'cta' => 'Open revenue impact',
        ];

        $moments[] = [
            'key' => self::BRANDING,
            'title' => 'Your banner, your brand',
            'text' => $languageCount >= $maxFreeLanguages
                ? 'Remove the "Powered by Conzent" line, take full control of the design and add a third language with a paid plan.'
                : 'Remove the "Powered by Conzent" line and take full control of the design with a paid plan.',
            'url' => '/billing',
            'cta' => 'See paid plans',
        ];

        return $moments;
    }

    /**
     * The logs moment on the consent log page: only when the site has consent
     * logs older than the free window, which the page keeps locked.
     *
     * @return array{key: string, title: string, text: string, url: string, cta: string}|null
     */
    public static function consentLogs(bool $hasLockedLogs, int $retentionDays, string $windowStart): ?array
    {
        if (!$hasLockedLogs || $retentionDays <= 0) {
            return null;
        }

        return [
            'key' => self::CONSENT_LOGS,
            'title' => 'Your older consent logs are locked',
            'text' => 'This site has consent logs from before ' . $windowStart . '. They are kept, not deleted: a paid plan within 90 days shows them again, so you can prove consent for as long as you need to.',
            'url' => '/billing',
            'cta' => 'Unlock your consent logs',
        ];
    }

    /**
     * @param list<string> $cookieNames
     */
    public static function hasAdNetworkCookies(array $cookieNames): bool
    {
        foreach ($cookieNames as $name) {
            if (\in_array(strtolower(trim((string) $name)), self::AD_NETWORK_NAMES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $cookieNames
     */
    public static function hasGoogleTagCookies(array $cookieNames): bool
    {
        foreach ($cookieNames as $name) {
            $name = strtolower(trim((string) $name));
            if (\in_array($name, self::GOOGLE_TAG_NAMES, true)) {
                return true;
            }
            foreach (self::GOOGLE_TAG_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }
}
