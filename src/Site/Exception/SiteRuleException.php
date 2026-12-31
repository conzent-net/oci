<?php

declare(strict_types=1);

namespace OCI\Site\Exception;

/**
 * A site change the rules refuse, with the HTTP status both front ends use
 * (the dashboard page and the Shopify admin).
 */
final class SiteRuleException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
