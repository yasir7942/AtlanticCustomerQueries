<?php

declare(strict_types=1);

namespace App\WatomateReport;

/** A Whatomate API call made for the report failed. The message never contains the API key. */
final class ReportApiError extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
