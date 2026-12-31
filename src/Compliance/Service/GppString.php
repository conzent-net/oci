<?php

declare(strict_types=1);

namespace OCI\Compliance\Service;

/**
 * Reads an IAB GPP string (string format 1.0) the banner made, and refuses
 * anything else: the consent log receives it from the visitor's browser.
 *
 * The banner writes the string (cnzGppEncode in
 * resources/consent/js/gpp-api.js, with the same field table). Both sides are
 * tested against tests/fixtures/gpp-strings.json.
 */
final class GppString
{
    /** Far above what the sections below can need. */
    public const MAX_LENGTH = 512;

    /** IAB Canada's section. Its fields are read by {@see self::canada()}. */
    public const CANADA = 'tcfcav1';

    /**
     * Far above IAB Canada's highest vendor id (1661 in December 2026). A few
     * characters can stand for a range up to it, and a string has room for many.
     */
    private const MAX_VENDOR_ID = 10000;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    // What the sections of the states other than California share.
    private const NOTICES = ['SaleOptOutNotice' => [2], 'TargetedAdvertisingOptOutNotice' => [2]];
    private const CHOICES = ['SaleOptOut' => [2], 'TargetedAdvertisingOptOut' => [2]];
    private const ADDITIONAL = ['AdditionalDataProcessingConsent' => [2]];
    private const MSPA = ['MspaCoveredTransaction' => [2], 'MspaOptOutOptionMode' => [2], 'MspaServiceProviderMode' => [2]];
    private const GPC = ['SubsectionType' => [2], 'Gpc' => [1]];

    /** Texas, Nebraska, Tennessee and Minnesota have the same fields. */
    private const COMMON = [
        [
            'Version' => [6], 'ProcessingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
            'SensitiveDataProcessing' => [2, 8], 'KnownChildSensitiveDataConsents' => [2], ...self::ADDITIONAL, ...self::MSPA,
        ],
        self::GPC,
    ];

    /**
     * Maryland, Indiana, Kentucky and Rhode Island put the MSPA fields first.
     * The section header their specification asks for is left out, as in the
     * IAB's own library: see cnzGppLateLayout in gpp-api.js.
     */
    private const LATE_START = ['MspaVersion' => [6], 'MspaCoveredTransaction' => [2], 'MspaMode' => [2], 'ProcessingNotice' => [2]];
    private const LATE = [
        [...self::LATE_START, ...self::NOTICES, ...self::CHOICES, 'KnownChildSensitiveDataConsents' => [2], ...self::ADDITIONAL],
        ['SensitiveDataProcessing' => [2, 8]],
    ];

    /**
     * Section id => prefix and sub-sections; per field its bits and, for a
     * list, how many values. 'range' is a list of ids.
     */
    private const SECTIONS = [
        5 => [self::CANADA, [[]]],
        // US National 3.0. Its first part is the section header.
        7 => ['usnat', [
            ['SectionId' => [6], 'Version' => [6], 'SubSections' => ['range']],
            ['MspaVersion' => [6], 'MspaNotice' => [2], 'MspaOptOut' => [2], 'MspaId' => [14]],
            self::GPC,
        ]],
        8 => ['usca', [
            [
                'Version' => [6], 'SaleOptOutNotice' => [2], 'SharingOptOutNotice' => [2], 'SensitiveDataLimitUseNotice' => [2],
                'SaleOptOut' => [2], 'SharingOptOut' => [2], 'SensitiveDataProcessing' => [2, 9],
                'KnownChildSensitiveDataConsents' => [2, 2], 'PersonalDataConsents' => [2],
                'MspaCoveredTransaction' => [2], 'MspaOptOutOptionMode' => [2], 'MspaServiceProviderMode' => [2],
            ],
            ['SubsectionType' => [2], 'Gpc' => [1]],
        ]],
        9 => ['usva', [
            [
                'Version' => [6], 'SharingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 8], 'KnownChildSensitiveDataConsents' => [2], ...self::MSPA,
            ],
        ]],
        10 => ['usco', [
            [
                'Version' => [6], 'SharingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 7], 'KnownChildSensitiveDataConsents' => [2], ...self::MSPA,
            ],
            self::GPC,
        ]],
        11 => ['usut', [
            [
                'Version' => [6], 'SharingNotice' => [2], ...self::NOTICES, 'SensitiveDataProcessingOptOutNotice' => [2], ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 8], 'KnownChildSensitiveDataConsents' => [2], ...self::MSPA,
            ],
        ]],
        12 => ['usct', [
            [
                'Version' => [6], 'SharingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 8], 'KnownChildSensitiveDataConsents' => [2, 3], ...self::MSPA,
            ],
            self::GPC,
        ]],
        13 => ['usfl', [
            [
                'Version' => [6], 'ProcessingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 8], 'KnownChildSensitiveDataConsents' => [2, 3], ...self::ADDITIONAL, ...self::MSPA,
            ],
        ]],
        14 => ['usmt', [
            [
                'Version' => [6], 'SharingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 8], 'KnownChildSensitiveDataConsents' => [2, 3], ...self::ADDITIONAL, ...self::MSPA,
            ],
            self::GPC,
        ]],
        15 => ['usor', [
            [
                'Version' => [6], 'ProcessingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 11], 'KnownChildSensitiveDataConsents' => [2, 3], ...self::ADDITIONAL, ...self::MSPA,
            ],
            self::GPC,
        ]],
        16 => ['ustx', self::COMMON],
        17 => ['usde', [
            [
                'Version' => [6], 'ProcessingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 9], 'KnownChildSensitiveDataConsents' => [2, 5], ...self::ADDITIONAL, ...self::MSPA,
            ],
            self::GPC,
        ]],
        18 => ['usia', [
            [
                'Version' => [6], 'ProcessingNotice' => [2], ...self::NOTICES, 'SensitiveDataOptOutNotice' => [2], ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 8], 'KnownChildSensitiveDataConsents' => [2], ...self::MSPA,
            ],
            self::GPC,
        ]],
        19 => ['usne', self::COMMON],
        20 => ['usnh', [
            [
                'Version' => [6], 'ProcessingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 8], 'KnownChildSensitiveDataConsents' => [2, 3], ...self::ADDITIONAL, ...self::MSPA,
            ],
            self::GPC,
        ]],
        21 => ['usnj', [
            [
                'Version' => [6], 'ProcessingNotice' => [2], ...self::NOTICES, ...self::CHOICES,
                'SensitiveDataProcessing' => [2, 10], 'KnownChildSensitiveDataConsents' => [2, 5], ...self::ADDITIONAL, ...self::MSPA,
            ],
            self::GPC,
        ]],
        22 => ['ustn', self::COMMON],
        23 => ['usmn', self::COMMON],
        24 => ['usmd', [
            [...self::LATE_START, ...self::NOTICES, ...self::CHOICES, ...self::ADDITIONAL],
            self::GPC,
        ]],
        25 => ['usin', self::LATE],
        26 => ['usky', self::LATE],
        27 => ['usri', self::LATE],
    ];

    /**
     * The sections of a string: prefix => one array of fields per sub-section.
     * Null for anything that is not a complete, valid string with at least one
     * section this class knows and none it does not.
     *
     * @return array<string, list<array<string, bool|int|string|list<int>|list<array{key: int, type: int, ids: list<int>}>>>>|null
     */
    public static function decode(mixed $string): ?array
    {
        if (!\is_string($string) || \strlen($string) > self::MAX_LENGTH || preg_match('/^[A-Za-z0-9_.~-]+$/D', $string) !== 1) {
            return null;
        }

        $texts = explode('~', $string);
        $ids = self::header(self::bits(array_shift($texts)));
        if ($ids === null || $ids === [] || \count($ids) !== \count($texts)) {
            return null;
        }

        $sections = [];
        foreach ($ids as $i => $id) {
            [$prefix, $parts] = self::SECTIONS[$id] ?? [null, []];
            $subsections = explode('.', $texts[$i]);
            if ($prefix === null || \count($subsections) !== \count($parts)) {
                return null;
            }
            foreach ($subsections as $n => $subsection) {
                $fields = $prefix === self::CANADA
                    ? self::canada(self::bits($subsection))
                    : self::fields(self::bits($subsection), $parts[$n]);
                if ($fields === null) {
                    return null;
                }
                $sections[$prefix][] = $fields;
            }
        }

        return $sections;
    }

    /**
     * The ids of the sections decode() returned, in the string's order.
     *
     * @param array<string, mixed> $sections
     * @return list<int>
     */
    public static function ids(array $sections): array
    {
        $ids = [];
        foreach (self::SECTIONS as $id => [$prefix]) {
            if (isset($sections[$prefix])) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The section ids of a string a page may give: the header alone (no
     * section applies), section 2 with a TC string, or what decode() reads.
     * Null for a string that cannot be read. The consent log keeps to
     * decode(): it never stores the first two.
     *
     * @return list<int>|null
     */
    public static function sectionIds(string $string): ?array
    {
        // A TC string can be far longer than the sections decode() reads.
        if (\strlen($string) > 20000 || preg_match('/^[A-Za-z0-9_.~-]+$/D', $string) !== 1) {
            return null;
        }
        $texts = explode('~', $string);
        $ids = \strlen($texts[0]) > 40 ? null : self::header(self::bits($texts[0]));
        if ($ids === [] && \count($texts) === 1) {
            return [];
        }
        if ($ids === [2] && \count($texts) === 2) {
            // A TC string's core starts with version 2, so with a C.
            return preg_match('/^C[A-Za-z0-9_-]{20,}(\.[A-Za-z0-9_-]+)*$/D', $texts[1]) === 1 ? [2] : null;
        }
        $sections = self::decode($string);

        return $sections === null ? null : self::ids($sections);
    }

    /** '' for a character outside the alphabet, so nothing is read from it. */
    private static function bits(string $text): string
    {
        $bits = '';
        foreach (str_split($text) as $character) {
            $value = $character === '' ? false : strpos(self::ALPHABET, $character);
            if ($value === false) {
                return '';
            }
            $bits .= str_pad(decbin($value), 6, '0', STR_PAD_LEFT);
        }

        return $bits;
    }

    /**
     * The section ids of a header: type 3, version 1, a Fibonacci range.
     *
     * @return list<int>|null
     */
    private static function header(string $bits): ?array
    {
        if (!str_starts_with($bits, '000011' . '000001') || \strlen($bits) < 24) {
            return null;
        }

        $at = 12;
        $ids = self::range($bits, $at, max(array_keys(self::SECTIONS)));

        return $ids !== null && self::onlyPadding($bits, $at) ? $ids : null;
    }

    /**
     * The list of ids at $at, which moves past it; null when it is cut short
     * or has an id above $known.
     *
     * @return list<int>|null
     */
    private static function range(string $bits, int &$at, int $known): ?array
    {
        $count = substr($bits, $at, 12);
        if (\strlen($count) !== 12) {
            return null;
        }
        $items = (int) bindec($count);
        $at += 12;
        $last = 0;
        $ids = [];
        for ($i = 0; $i < $items; $i++) {
            $range = ($bits[$at++] ?? '') === '1';
            $start = self::fibonacci($bits, $at);
            $length = $range ? self::fibonacci($bits, $at) : 0;
            // An id above the known ones ends it here, before a long range is
            // written out.
            if ($start === null || $length === null || $last + $start + $length > $known) {
                return null;
            }
            array_push($ids, ...range($last + $start, $last + $start + $length));
            $last += $start + $length;
        }

        return $ids;
    }

    /** The number at $at, which moves past it; null when there is none. */
    private static function fibonacci(string $bits, int &$at): ?int
    {
        $value = 0;
        [$number, $next] = [1, 2];
        // Twenty bits reach far past any section id.
        for ($i = 0, $before = '0'; $i < 20; $i++) {
            $bit = $bits[$at++] ?? '';
            if ($bit === '') {
                return null;
            }
            if ($bit === '1' && $before === '1') {
                return $value;
            }
            if ($bit === '1') {
                $value += $number;
            }
            [$number, $next, $before] = [$next, $number + $next, $bit];
        }

        return null;
    }

    /**
     * @param array<string, array{0: int|'range', 1?: int}> $table
     * @return array<string, bool|int|list<int>>|null
     */
    private static function fields(string $bits, array $table): ?array
    {
        $at = 0;
        $fields = [];
        foreach ($table as $name => $field) {
            if ($field[0] === 'range') {
                // US National's list of sub-sections: GPC is the only one.
                $ids = self::range($bits, $at, 1);
                if ($ids !== [1]) {
                    return null;
                }
                $fields[$name] = $ids;
                continue;
            }
            $values = [];
            for ($i = 0; $i < ($field[1] ?? 1); $i++) {
                $value = substr($bits, $at, $field[0]);
                // No two-bit field has a meaning for 3.
                if (\strlen($value) !== $field[0] || $value === '11') {
                    return null;
                }
                $values[] = (int) bindec($value);
                $at += $field[0];
            }
            $fields[$name] = match (true) {
                isset($field[1]) => $values,
                $field[0] === 1 => $values[0] === 1,
                default => $values[0],
            };
        }

        $valid = self::onlyPadding($bits, $at)
            // US National is the one section that says its own id.
            && ($fields['SectionId'] ?? 7) === 7
            && ($fields['Version'] ?? 1) === (isset($fields['SectionId']) ? 3 : 1)
            && ($fields['MspaId'] ?? 1) !== 0
            && ($fields['MspaNotice'] ?? 1) !== 0
            // In a state's section: a section header in front would be read as
            // a higher one.
            && (isset($fields['MspaId']) || ($fields['MspaVersion'] ?? 0) <= 1)
            && ($fields['SubsectionType'] ?? 1) === 1
            && ($fields['MspaCoveredTransaction'] ?? 1) !== 0;

        return $valid ? $fields : null;
    }

    /**
     * The one part of IAB Canada's section the banner writes
     * (cnzGppCanadaString in gpp-api.js). Dates are tenths of a second.
     *
     * @return array<string, bool|int|string|list<int>|list<array{key: int, type: int, ids: list<int>}>>|null
     */
    private static function canada(string $bits): ?array
    {
        // The fields up to the vendors have fixed widths.
        if (\strlen($bits) < 199) {
            return null;
        }
        $at = 0;
        $number = static function (int $width) use ($bits, &$at): int {
            $value = (int) bindec(substr($bits, $at, $width));
            $at += $width;

            return $value;
        };
        $set = static function (int $width) use ($bits, &$at): array {
            $ids = self::bitfield(substr($bits, $at, $width));
            $at += $width;

            return $ids;
        };

        $fields = [
            'Version' => $number(6), 'Created' => $number(36), 'LastUpdated' => $number(36),
            'CmpId' => $number(12), 'CmpVersion' => $number(12), 'ConsentScreen' => $number(6),
        ];
        $letters = [$number(6), $number(6)];
        $fields += [
            'ConsentLanguage' => \chr(65 + $letters[0]) . \chr(65 + $letters[1]),
            'VendorListVersion' => $number(12), 'TcfPolicyVersion' => $number(6), 'UseNonStandardStacks' => $number(1) === 1,
            'SpecialFeatureExpressConsent' => $set(12), 'PurposesExpressConsent' => $set(24), 'PurposesImpliedConsent' => $set(24),
        ];
        foreach (['VendorExpressConsent', 'VendorImpliedConsent'] as $name) {
            $ids = self::optimized($bits, $at);
            if ($ids === null) {
                return null;
            }
            $fields[$name] = $ids;
        }

        if (\strlen(substr($bits, $at, 12)) !== 12) {
            return null;
        }
        $restrictions = [];
        for ($i = $number(12); $i > 0; $i--) {
            $restriction = ['key' => $number(6), 'type' => $number(2)];
            $ids = self::optimized($bits, $at);
            if ($ids === null) {
                return null;
            }
            $restrictions[] = $restriction + ['ids' => $ids];
        }
        $fields['PubRestrictions'] = $restrictions;

        $valid = self::onlyPadding($bits, $at)
            && $fields['Version'] === 1
            && $fields['CmpId'] >= 2
            && max($letters) < 26;

        return $valid ? $fields : null;
    }

    /**
     * An OptimizedRange at $at, which moves past it: the highest id, then a
     * range (1) or one bit for each id (0). Null when it is cut short or its
     * highest id is another one.
     *
     * @return list<int>|null
     */
    private static function optimized(string $bits, int &$at): ?array
    {
        $head = substr($bits, $at, 17);
        if (\strlen($head) !== 17) {
            return null;
        }
        $at += 17;
        $highest = (int) bindec(substr($head, 0, 16));
        if ($highest > self::MAX_VENDOR_ID) {
            return null;
        }
        if ($head[16] === '1') {
            $ids = self::range($bits, $at, $highest);
        } else {
            $field = substr($bits, $at, $highest);
            $ids = \strlen($field) === $highest ? self::bitfield($field) : null;
            $at += $highest;
        }

        return $ids !== null && ($ids === [] ? 0 : max($ids)) === $highest ? $ids : null;
    }

    /**
     * The ids whose bit is on; the first bit is id 1.
     *
     * @return list<int>
     */
    private static function bitfield(string $bits): array
    {
        $ids = [];
        for ($i = 0, $width = \strlen($bits); $i < $width; $i++) {
            if ($bits[$i] === '1') {
                $ids[] = $i + 1;
            }
        }

        return $ids;
    }

    /** What follows the last field: zeros, fewer than two characters of them. */
    private static function onlyPadding(string $bits, int $at): bool
    {
        $rest = substr($bits, $at);

        return \strlen($rest) < 12 && !str_contains($rest, '1');
    }
}
