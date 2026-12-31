<?php

declare(strict_types=1);

namespace OCI\Consent\Exception;

/**
 * The consent record could not be written, and nothing was stored. The
 * handler answers it with 503, so the banner's offline queue keeps the
 * choice and sends it again.
 */
final class ConsentWriteException extends \RuntimeException
{
    public function __construct(\Throwable $previous)
    {
        parent::__construct('The consent record could not be written.', 0, $previous);
    }
}
