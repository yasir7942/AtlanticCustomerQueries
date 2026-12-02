<?php

declare(strict_types=1);

namespace App\Notifications\Api;

/** A JSON error for the mobile notification API: {"error": code, "message": ...}. */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message = '', public readonly array $headers = [])
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }
}
