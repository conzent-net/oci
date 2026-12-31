<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

/**
 * {@see StripeSeatRelease} where there is no Stripe billing (the self-hosted
 * edition). It never answers "nothing to change": a move that cannot adjust
 * the subscription is refused rather than leaving the customer paying for a
 * domain they gave up.
 */
final class UnavailableStripeSeatRelease implements StripeSeatRelease
{
    public function seatFor(int $userId): array
    {
        throw new \RuntimeException('Stripe billing is not available');
    }

    public function planRelease(int $userId): array
    {
        throw new \RuntimeException('Stripe billing is not available');
    }

    public function applyTarget(int $userId, int $target, string $idempotencyKey): void
    {
        throw new \RuntimeException('Stripe billing is not available');
    }
}
