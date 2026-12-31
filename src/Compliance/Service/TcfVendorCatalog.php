<?php

declare(strict_types=1);

namespace OCI\Compliance\Service;

/**
 * The IAB vendor list the banner ships with (public/iab/gvl/vendor-list-v3.json,
 * refreshed by GvlUpdateService, with Google's ATP providers merged in under
 * `googleVendors`), read for the per-site vendor selection.
 *
 * A site may choose which vendors its TCF banner discloses (IAB Europe TCF
 * Policies, Chapter IV, 21(3)). The selection is stored in the banner's
 * general settings as `allowed_vendors` and `allowed_google_vendors`; an empty
 * list means every vendor, as before. Ids are kept only when they are on this
 * list, and a vendor with a deletedDate is not offered (the browser leaves it
 * out as well).
 *
 * The parsed list is cached until the file changes: the generator runs in a
 * long-lived worker and the list refreshes daily.
 */
final class TcfVendorCatalog
{
    /** @var array{vendors: array<int, array<string, mixed>>, google: array<int, array<string, mixed>>, purposes: array<int, string>, specialFeatures: array<int, string>}|null */
    private ?array $list = null;
    private ?int $mtime = null;

    public function __construct(private readonly ?string $basePath = null) {}

    public function path(): string
    {
        return ($this->basePath ?? \dirname(__DIR__, 3)) . '/public/iab/gvl/vendor-list-v3.json';
    }

    /** Whether the list could be read. */
    public function isAvailable(): bool
    {
        return $this->load() !== null;
    }

    /**
     * The live IAB vendors, by id: id, name, purposes (consent),
     * legIntPurposes, flexiblePurposes, specialFeatures.
     *
     * @return array<int, array{id: int, name: string, purposes: list<int>, legIntPurposes: list<int>, flexiblePurposes: list<int>, specialFeatures: list<int>}>
     */
    public function vendors(): array
    {
        return $this->load()['vendors'] ?? [];
    }

    /**
     * Google's ATP providers, by id: id, name.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function googleVendors(): array
    {
        return $this->load()['google'] ?? [];
    }

    /** @return array<int, string> purpose id => English name */
    public function purposes(): array
    {
        return $this->load()['purposes'] ?? [];
    }

    /** @return array<int, string> special feature id => English name */
    public function specialFeatures(): array
    {
        return $this->load()['specialFeatures'] ?? [];
    }

    /**
     * The posted ids that are live vendors on the list, sorted, without
     * repeats. Anything else (unknown, deleted, not a number) is dropped.
     *
     * @return list<int>
     */
    public function filterVendorIds(mixed $ids): array
    {
        $known = $this->vendors();

        return array_values(array_filter(self::normaliseIds($ids), static fn (int $id): bool => isset($known[$id])));
    }

    /**
     * The posted ids that are Google ATP providers on the list.
     *
     * @return list<int>
     */
    public function filterGoogleVendorIds(mixed $ids): array
    {
        $known = $this->googleVendors();

        return array_values(array_filter(self::normaliseIds($ids), static fn (int $id): bool => isset($known[$id])));
    }

    /**
     * The number of vendors a banner discloses with this selection, as the
     * browser computes it: the live IAB vendors (all, or those picked) plus
     * the Google ATP providers (all, or those picked). Null when the list
     * cannot be read.
     *
     * @param list<int> $allowedVendors
     * @param list<int> $allowedGoogleVendors
     */
    public function disclosedCount(array $allowedVendors = [], array $allowedGoogleVendors = []): ?int
    {
        $list = $this->load();
        if ($list === null) {
            return null;
        }
        $iab = $allowedVendors === []
            ? \count($list['vendors'])
            : \count(array_filter(array_unique($allowedVendors), static fn (int $id): bool => isset($list['vendors'][$id])));
        $google = $allowedGoogleVendors === []
            ? \count($list['google'])
            : \count(array_filter(array_unique($allowedGoogleVendors), static fn (int $id): bool => isset($list['google'][$id])));

        return $iab + $google;
    }

    /**
     * Positive integer ids out of whatever was posted or stored: an array of
     * numbers or numeric strings. Sorted ascending, no repeats.
     *
     * @return list<int>
     */
    public static function normaliseIds(mixed $ids): array
    {
        if (!\is_array($ids)) {
            return [];
        }
        $out = [];
        foreach ($ids as $id) {
            if (\is_int($id)) {
                $n = $id;
            } elseif (\is_string($id) && ctype_digit($id)) {
                $n = (int) $id;
            } elseif (\is_float($id) && floor($id) === $id) {
                $n = (int) $id;
            } else {
                continue;
            }
            if ($n > 0) {
                $out[$n] = $n;
            }
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * @return array{vendors: array<int, array<string, mixed>>, google: array<int, array<string, mixed>>, purposes: array<int, string>, specialFeatures: array<int, string>}|null
     */
    private function load(): ?array
    {
        $path = $this->path();
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        if ($mtime === false) {
            $this->mtime = null;

            return $this->list = null;
        }
        if ($this->mtime === $mtime) {
            return $this->list;
        }
        $this->mtime = $mtime;

        $raw = @file_get_contents($path);
        $json = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($json) || !\is_array($json['vendors'] ?? null)) {
            return $this->list = null;
        }

        $ints = static fn (mixed $v): array => self::normaliseIds($v);
        $vendors = [];
        foreach ($json['vendors'] as $key => $vendor) {
            if (!\is_array($vendor) || !empty($vendor['deletedDate'])) {
                continue;
            }
            $id = (int) ($vendor['id'] ?? $key);
            if ($id <= 0) {
                continue;
            }
            $vendors[$id] = [
                'id' => $id,
                'name' => (string) ($vendor['name'] ?? ''),
                'purposes' => $ints($vendor['purposes'] ?? []),
                'legIntPurposes' => $ints($vendor['legIntPurposes'] ?? []),
                'flexiblePurposes' => $ints($vendor['flexiblePurposes'] ?? []),
                'specialFeatures' => $ints($vendor['specialFeatures'] ?? []),
            ];
        }
        ksort($vendors);

        $google = [];
        foreach (\is_array($json['googleVendors'] ?? null) ? $json['googleVendors'] : [] as $key => $vendor) {
            $id = (int) (\is_array($vendor) ? ($vendor['id'] ?? $key) : $key);
            if ($id <= 0) {
                continue;
            }
            $google[$id] = ['id' => $id, 'name' => \is_array($vendor) ? (string) ($vendor['name'] ?? '') : ''];
        }
        ksort($google);

        $names = static function (mixed $section): array {
            $out = [];
            foreach (\is_array($section) ? $section : [] as $key => $item) {
                if (\is_array($item)) {
                    $out[(int) ($item['id'] ?? $key)] = (string) ($item['name'] ?? '');
                }
            }
            ksort($out);

            return $out;
        };

        return $this->list = [
            'vendors' => $vendors,
            'google' => $google,
            'purposes' => $names($json['purposes'] ?? []),
            'specialFeatures' => $names($json['specialFeatures'] ?? []),
        ];
    }
}
