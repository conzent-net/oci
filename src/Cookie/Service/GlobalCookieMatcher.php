<?php

declare(strict_types=1);

namespace OCI\Cookie\Service;

/**
 * Which entry of the global cookie database (oci_cookies_global) describes a
 * cookie name. One rule, used by every reader:
 *
 *   1. an exact entry (wildcard_match = 0) with the same name, compared without
 *      regard to case like the table's collation; a byte-identical name beats a
 *      case variant, then the lowest id;
 *   2. otherwise the matching pattern (wildcard_match = 1) with the longest
 *      literal text, the pattern without its `*`, so `wp-settings-time-*`
 *      beats `wp-settings-*` for `wp-settings-time-1`;
 *   3. patterns of equal literal length resolve by pattern text, then id, so
 *      the answer never depends on the order the database returned the rows.
 *
 * Only `*` is a wildcard (any run of characters, also none). `_`, `%`, `?`
 * and every regex character are literal.
 *
 * Rows need `cookie_name` and `wildcard_match`; `id` (or `global_id`) is
 * used for the tie-break when present. match() returns the row as given.
 */
final class GlobalCookieMatcher
{
    /** @var array<string, list<array<string, mixed>>> lowercased name => exact rows, lowest id first */
    private array $exact = [];

    /** @var list<array{regex: string, row: array<string, mixed>}> most specific first */
    private array $patterns = [];

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function __construct(iterable $rows)
    {
        $patterns = [];
        foreach ($rows as $row) {
            $name = (string) ($row['cookie_name'] ?? '');
            if ($name === '') {
                continue;
            }
            if ((int) ($row['wildcard_match'] ?? 0) === 1) {
                $patterns[] = $row;
            } else {
                $this->exact[strtolower($name)][] = $row;
            }
        }

        foreach ($this->exact as &$candidates) {
            usort($candidates, static fn (array $a, array $b): int => self::id($a) <=> self::id($b));
        }
        unset($candidates);

        usort($patterns, static function (array $a, array $b): int {
            $pa = (string) $a['cookie_name'];
            $pb = (string) $b['cookie_name'];

            return [self::specificity($pb), $pa, self::id($a)] <=> [self::specificity($pa), $pb, self::id($b)];
        });

        foreach ($patterns as $row) {
            $this->patterns[] = ['regex' => self::regex((string) $row['cookie_name']), 'row' => $row];
        }
    }

    /**
     * The entry that describes this cookie name, or null when none does.
     *
     * @return array<string, mixed>|null
     */
    public function match(string $cookieName): ?array
    {
        if ($cookieName === '') {
            return null;
        }

        $exact = $this->exact[strtolower($cookieName)] ?? [];
        foreach ($exact as $row) {
            if ((string) $row['cookie_name'] === $cookieName) {
                return $row;
            }
        }
        if ($exact !== []) {
            return $exact[0];
        }

        foreach ($this->patterns as $pattern) {
            if (preg_match($pattern['regex'], $cookieName) === 1) {
                return $pattern['row'];
            }
        }

        return null;
    }

    /**
     * Whether a pattern covers a cookie name: only `*` is a wildcard, case is ignored.
     */
    public static function matches(string $pattern, string $cookieName): bool
    {
        return preg_match(self::regex($pattern), $cookieName) === 1;
    }

    /**
     * How specific a pattern is: the length of its literal text.
     */
    public static function specificity(string $pattern): int
    {
        return strlen(str_replace('*', '', $pattern));
    }

    private static function regex(string $pattern): string
    {
        $parts = array_map(static fn (string $part): string => preg_quote($part, '/'), explode('*', $pattern));

        return '/^' . implode('.*', $parts) . '$/is';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function id(array $row): int
    {
        return (int) ($row['id'] ?? $row['global_id'] ?? 0);
    }
}
