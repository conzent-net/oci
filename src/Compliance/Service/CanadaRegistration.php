<?php

declare(strict_types=1);

namespace OCI\Compliance\Service;

/**
 * The CMP id IAB Canada gave the operator of this installation, from
 * CMP_ID_CANADA in the environment. It is what turns IAB Canada's framework
 * (GPP section 5, tcfcav1) on; without it nothing of it is made or offered.
 *
 * Only for an operator who has registered with IAB Canada themselves. Conzent
 * has no such registration, so its own CMP id is refused like a wrong one.
 */
final class CanadaRegistration
{
    /** Conzent Cloud's CMP id at IAB Europe. Not registered with IAB Canada. */
    private const CONZENT_CMP_ID = 446;

    /** The id has 12 bits in the string; 0 and 1 are reserved. */
    private const MIN_CMP_ID = 2;
    private const MAX_CMP_ID = 4095;

    /** The id, or 0 without a valid one. */
    public static function cmpId(): int
    {
        $value = self::value();
        if (preg_match('/^[1-9]\d{0,3}$/D', $value) !== 1) {
            return 0;
        }
        $id = (int) $value;

        return $id >= self::MIN_CMP_ID && $id <= self::MAX_CMP_ID && $id !== self::CONZENT_CMP_ID ? $id : 0;
    }

    /** Something is set, but it is not an id that can be used. */
    public static function isRefused(): bool
    {
        return !\in_array(self::value(), ['', '0'], true) && self::cmpId() === 0;
    }

    private static function value(): string
    {
        return trim((string) ($_ENV['CMP_ID_CANADA'] ?? ''));
    }
}
