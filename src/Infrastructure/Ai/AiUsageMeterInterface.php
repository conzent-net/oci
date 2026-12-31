<?php

declare(strict_types=1);

namespace OCI\Infrastructure\Ai;

/**
 * An AI client that counts what its calls cost, as the provider reports it.
 *
 * Optional: a caller checks `instanceof` and reads the totals before and after
 * a piece of work, so the difference is that work's usage. Totals only grow
 * for the life of the client.
 */
interface AiUsageMeterInterface
{
    /**
     * @return array{calls: int, prompt_tokens: int, completion_tokens: int, cost_usd: float, cost_reported: bool}
     *         cost_reported is false until the provider has returned a cost figure.
     */
    public function usageTotals(): array;
}
