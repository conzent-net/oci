<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

/**
 * Takes one domain's seat off an account's Stripe subscription when its site
 * moves to the Shopify app:
 *
 * - one call, a Stripe subscription update: quantity minus 1,
 *   `proration_behavior: none`, so the change shows at the next renewal,
 *   with no refund or credit for the current period;
 * - a lifetime purchase is never touched or refunded;
 * - a subscription of one domain is not changed: its quantity cannot go
 *   below one, and the customer is told to cancel it under Billing.
 *
 * Safe to retry: {@see planRelease()} reads
 * Stripe once and gives the target quantity, which the caller stores before
 * {@see applyTarget()} sets exactly that number with an idempotency key. A
 * retry applies the stored target again; it never recomputes "minus one"
 * from a fresh read, so a timeout on a call Stripe did process can never
 * cost a second seat.
 */
interface StripeSeatRelease
{
    public const NONE = 'stripe_none';
    public const LIFETIME = 'stripe_untouched_lifetime';
    public const LAST_SEAT = 'stripe_untouched_last_seat';
    public const REDUCED = 'stripe_quantity_reduced';

    /**
     * What a move would do to the account's Stripe subscription, from the
     * local row, before anything is changed (the page's preview).
     *
     * @return array{kind: string, quantity: int, period_end: ?string}
     *         kind: one of the constants; period_end the next renewal (Y-m-d)
     */
    public function seatFor(int $userId): array;

    /**
     * Decide the change from Stripe's own quantity, read once. Changes nothing.
     *
     * @return array{kind: string, target: ?int} target: the quantity to set, for REDUCED only
     *
     * @throws \RuntimeException when Stripe cannot be read
     */
    public function planRelease(int $userId): array;

    /**
     * Set the subscription's quantity to the target: one update with
     * `proration_behavior: none` and the idempotency key.
     *
     * @throws SeatChangedException when Stripe's quantity is neither target + 1 nor target (changed since planned)
     * @throws \RuntimeException when Stripe refuses or cannot be reached
     */
    public function applyTarget(int $userId, int $target, string $idempotencyKey): void;
}
