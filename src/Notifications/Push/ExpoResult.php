<?php

declare(strict_types=1);

namespace App\Notifications\Push;

/**
 * Outcome of one Expo HTTP request.
 *  ok        - Expo answered; $items holds tickets (send) or receipts keyed by id (getReceipts)
 *  retryable - nothing was accepted; safe to retry with backoff (honours $retryAfterSeconds)
 *  uncertain - the request may have been accepted (timeout after upload); a retry may duplicate
 *  fatal     - retrying will not help (bad request, credentials, project mismatch)
 */
final class ExpoResult
{
    public const OK = 'ok';
    public const RETRYABLE = 'retryable';
    public const UNCERTAIN = 'uncertain';
    public const FATAL = 'fatal';

    /** @param array<mixed> $items */
    private function __construct(
        public readonly string $kind,
        public readonly array $items,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
        public readonly ?int $retryAfterSeconds,
        public readonly bool $credentialProblem,
    ) {
    }

    /** @param array<mixed> $items */
    public static function ok(array $items): self
    {
        return new self(self::OK, $items, null, null, null, false);
    }

    public static function retryable(string $code, string $message, ?int $retryAfter): self
    {
        return new self(self::RETRYABLE, [], $code, $message, $retryAfter, false);
    }

    public static function uncertain(string $code, string $message): self
    {
        return new self(self::UNCERTAIN, [], $code, $message, null, false);
    }

    public static function fatal(string $code, string $message, bool $credentialProblem): self
    {
        return new self(self::FATAL, [], $code, $message, null, $credentialProblem);
    }
}
