<?php

declare(strict_types=1);

namespace App\Notifications\Push;

/**
 * Byte-for-byte port of Whatomate's internal/utils phone masking (v0.1.1-beta-0.18)
 * so alerts never reveal more than the Whatomate inbox does.
 */
final class Masking
{
    public static function maskPhoneNumber(string $phone): string
    {
        $len = strlen($phone);
        if ($len <= 4) {
            return $phone;
        }

        return str_repeat('*', $len - 4) . substr($phone, -4);
    }

    public static function looksLikePhoneNumber(string $value): bool
    {
        $len = strlen($value);
        if ($len < 7) {
            return false;
        }
        $digits = preg_match_all('/[0-9]/', $value);

        return $digits >= 7 && $digits / $len > 0.7;
    }

    public static function maskIfPhoneNumber(string $value): string
    {
        return self::looksLikePhoneNumber($value) ? self::maskPhoneNumber($value) : $value;
    }

    /** Display name for the customer: profile name, else phone, else a neutral fallback. */
    public static function senderLabel(string $name, string $phone, bool $mask): string
    {
        $name = trim($name);
        $phone = trim($phone);
        if ($name !== '') {
            return $mask ? self::maskIfPhoneNumber($name) : $name;
        }
        if ($phone !== '') {
            return $mask ? self::maskPhoneNumber($phone) : $phone;
        }

        return 'Customer';
    }
}
