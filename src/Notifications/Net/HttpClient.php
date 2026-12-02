<?php

declare(strict_types=1);

namespace App\Notifications\Net;

interface HttpClient
{
    /**
     * @param array<string, string> $headers
     * @throws TransportException when no HTTP response was received
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 10, bool $verifyTls = true): HttpResponse;
}
