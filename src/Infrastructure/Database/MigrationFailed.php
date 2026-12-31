<?php

declare(strict_types=1);

namespace OCI\Infrastructure\Database;

/**
 * A migration threw. MariaDB cannot roll back DDL, so it may be half applied:
 * the message names the migration and the statement that failed, where the
 * driver reported it.
 */
final class MigrationFailed extends \RuntimeException
{
    public function __construct(
        public readonly string $migration,
        public readonly string $reason,
        public readonly ?string $statement,
        ?\Throwable $previous = null,
    ) {
        $message = "Migration {$migration} failed: {$reason}";
        if ($statement !== null && $statement !== '') {
            $message .= "\nStatement: " . trim((string) preg_replace('/\s+/', ' ', $statement));
        }
        parent::__construct($message, 0, $previous);
    }
}
