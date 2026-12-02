<?php

declare(strict_types=1);

namespace App\Notifications\Directory;

/** Eligibility could not be verified. Callers must not send alerts while this is thrown. */
final class DirectoryUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
