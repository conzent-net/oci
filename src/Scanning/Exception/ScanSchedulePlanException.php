<?php

declare(strict_types=1);

namespace OCI\Scanning\Exception;

/**
 * A scan schedule the site's plan does not include. The handler answers it with 403.
 */
final class ScanSchedulePlanException extends \RuntimeException
{
    public function __construct(
        string $message = 'Scheduled scans are included in the paid plans. You can still run a scan now.',
    ) {
        parent::__construct($message);
    }
}
