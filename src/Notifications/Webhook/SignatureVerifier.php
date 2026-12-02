<?php

declare(strict_types=1);

namespace App\Notifications\Webhook;

/**
 * Verifies Whatomate's X-Webhook-Signature header: "sha256=" + hex(HMAC-SHA256(raw body, secret)).
 * The HMAC is computed over the exact bytes received, before any JSON parsing.
 */
final class SignatureVerifier
{
    public static function sign(string $rawBody, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    }

    /** @param list<string> $secrets current secret first, optional previous secret during rotation */
    public static function verify(string $rawBody, ?string $header, array $secrets): bool
    {
        if ($header === null) {
            return false;
        }
        $header = trim($header);
        if (!preg_match('/^sha256=([0-9a-fA-F]{64})$/', $header, $m)) {
            return false;
        }
        $provided = 'sha256=' . strtolower($m[1]);
        $valid = false;
        foreach ($secrets as $secret) {
            // Evaluate every secret so timing does not reveal which one matched.
            if (hash_equals(self::sign($rawBody, $secret), $provided)) {
                $valid = true;
            }
        }

        return $valid;
    }
}
