<?php

declare(strict_types=1);

namespace OCI\Infrastructure\Database;

/**
 * Another process held the migration lock for longer than the caller waits.
 */
final class MigrationLockTimeout extends \RuntimeException
{
}
