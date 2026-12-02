<?php

declare(strict_types=1);

namespace App\Notifications\Push;

use App\Notifications\Net\HttpClient;
use App\Notifications\Net\HttpResponse;
use App\Notifications\Net\TransportException;

/**
 * Expo Push Service over HTTPS (https://docs.expo.dev/push-notifications/sending-notifications/).
 * Up to 100 messages per send request and 1000 ids per receipt request, all for one project.
 */
final class ExpoPushClient
{
    public const MAX_MESSAGES = 100;
    public const MAX_RECEIPT_IDS = 1000;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $sendUrl,
        private readonly string $receiptsUrl,
        private readonly ?string $accessToken,
        private readonly int $timeoutSeconds,
    ) {
    }

    /** @param list<array<string, mixed>> $messages */
    public function send(array $messages): ExpoResult
    {
        if ($messages === [] || count($messages) > self::MAX_MESSAGES) {
            throw new \InvalidArgumentException('Send between 1 and 100 messages per request.');
        }
        try {
            $response = $this->post($this->sendUrl, $messages);
        } catch (TransportException $e) {
            return $e->requestMayHaveBeenSent
                ? ExpoResult::uncertain('transport_uncertain', $e->getMessage())
                : ExpoResult::retryable('transport_not_sent', $e->getMessage(), null);
        }

        $failure = $this->classifyFailure($response);
        if ($failure !== null) {
            return $failure;
        }
        $json = $response->json();
        $tickets = is_array($json['data'] ?? null) ? array_values($json['data']) : null;
        if ($tickets === null || count($tickets) !== count($messages)) {
            // Expo answered 2xx but we cannot map tickets to messages: some may have been accepted.
            return ExpoResult::uncertain('unexpected_ticket_payload', 'Ticket count did not match the message count.');
        }

        return ExpoResult::ok($tickets);
    }

    /** @param list<string> $ticketIds */
    public function receipts(array $ticketIds): ExpoResult
    {
        if ($ticketIds === [] || count($ticketIds) > self::MAX_RECEIPT_IDS) {
            throw new \InvalidArgumentException('Request between 1 and 1000 receipts.');
        }
        try {
            $response = $this->post($this->receiptsUrl, ['ids' => array_values($ticketIds)]);
        } catch (TransportException $e) {
            // Receipt lookups are read-only, so any transport failure is simply retried later.
            return ExpoResult::retryable('transport', $e->getMessage(), null);
        }
        $failure = $this->classifyFailure($response);
        if ($failure !== null) {
            return $failure;
        }
        $json = $response->json();
        $receipts = is_array($json['data'] ?? null) ? $json['data'] : null;
        if ($receipts === null) {
            return ExpoResult::retryable('unexpected_receipt_payload', 'Receipts payload missing "data".', null);
        }

        return ExpoResult::ok($receipts);
    }

    /** @param array<mixed> $payload */
    private function post(string $url, array $payload): HttpResponse
    {
        $headers = [
            'Accept' => 'application/json',
            'Accept-Encoding' => 'gzip, deflate',
            'Content-Type' => 'application/json',
        ];
        if ($this->accessToken !== null && $this->accessToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->accessToken;
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($body) > 1024 && function_exists('gzencode')) {
            $compressed = gzencode($body, 6);
            if ($compressed !== false) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
            }
        }

        return $this->http->request('POST', $url, $headers, $body, $this->timeoutSeconds, true);
    }

    private function classifyFailure(HttpResponse $response): ?ExpoResult
    {
        $json = $response->json();
        $errors = is_array($json['errors'] ?? null) ? $json['errors'] : [];
        $firstCode = null;
        $firstMessage = null;
        foreach ($errors as $error) {
            if (is_array($error)) {
                $firstCode ??= is_string($error['code'] ?? null) ? $error['code'] : null;
                $firstMessage ??= is_string($error['message'] ?? null) ? $error['message'] : null;
            }
        }

        if ($response->status === 429) {
            return ExpoResult::retryable($firstCode ?? 'TOO_MANY_REQUESTS', $firstMessage ?? 'Rate limited by Expo.', self::retryAfter($response));
        }
        if ($response->status >= 500) {
            return ExpoResult::retryable($firstCode ?? 'HTTP_' . $response->status, $firstMessage ?? 'Expo server error.', self::retryAfter($response));
        }
        if (!$response->isSuccess()) {
            $code = $firstCode ?? 'HTTP_' . $response->status;

            return ExpoResult::fatal($code, $firstMessage ?? 'Expo rejected the request.', self::isCredentialCode($code));
        }
        if ($errors !== [] && !is_array($json['data'] ?? null)) {
            $code = $firstCode ?? 'REQUEST_ERROR';

            return ExpoResult::fatal($code, $firstMessage ?? 'Expo returned request errors.', self::isCredentialCode($code));
        }

        return null;
    }

    private static function retryAfter(HttpResponse $response): ?int
    {
        $value = $response->header('retry-after');
        if ($value === null) {
            return null;
        }
        if (ctype_digit($value)) {
            return min(3600, (int) $value);
        }
        $ts = strtotime($value);

        return $ts === false ? null : max(0, min(3600, $ts - time()));
    }

    public static function isCredentialCode(string $code): bool
    {
        return in_array($code, ['InvalidCredentials', 'MismatchSenderId', 'UNAUTHORIZED', 'InvalidProviderToken'], true);
    }
}
