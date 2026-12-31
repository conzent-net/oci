<?php

declare(strict_types=1);

namespace OCI\Banner\Exception;

/**
 * A banner change the rules refuse, with the HTTP status and the field
 * errors both front ends show (the dashboard page and the Shopify admin).
 */
final class BannerRuleException extends \RuntimeException
{
    /**
     * @param array<string, string> $errors field => what to do instead
     */
    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $what): self
    {
        return new self($what . ' not found', 404);
    }
}
