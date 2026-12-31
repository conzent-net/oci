<?php

declare(strict_types=1);

namespace OCI\Monetization\Service;

/**
 * Stripe's quantity is neither the target + 1 a store move planned from nor
 * the target it sets: the subscription changed since the move was planned
 * (raised or lowered in between). The move stops; nothing is changed.
 */
final class SeatChangedException extends \RuntimeException
{
}
