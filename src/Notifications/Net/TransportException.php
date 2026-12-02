<?php

declare(strict_types=1);

namespace App\Notifications\Net;

/**
 * No HTTP response was received. $requestMayHaveBeenSent tells callers whether
 * the remote side could already have acted on the request (timeouts, resets after
 * upload) as opposed to failures before anything was sent (DNS, connect, TLS).
 */
final class TransportException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $requestMayHaveBeenSent, public readonly bool $timedOut = false)
    {
        parent::__construct($message);
    }
}
