<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Notifications\Support\Uuid;

/** Normalisation of values coming from Whatomate. */
final class Values
{
    public const TEXT_LIMIT = 4000;

    /** RFC 3339 (Go time.Time JSON) → UTC "Y-m-d H:i:s"; null when missing, zero or invalid. */
    public static function utc(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || str_starts_with($value, '0001-01-01')) {
            return null;
        }
        $ts = strtotime($value);
        return $ts === false || $ts <= 0 ? null : gmdate('Y-m-d H:i:s', $ts);
    }

    /**
     * Digits-only phone used to match a campaign recipient with a Whatomate contact.
     * Null for masked numbers (Whatomate "mask phone numbers" setting) or values that are not phones.
     */
    public static function phoneKey(mixed $phone): ?string
    {
        if (!is_string($phone) || preg_match('/[*xX•]/u', $phone)) {
            return null;
        }
        $digits = (string) preg_replace('/\D+/', '', $phone);
        $digits = (string) preg_replace('/^00/', '', $digits);
        return strlen($digits) >= 7 && strlen($digits) <= 20 ? $digits : null;
    }

    public static function uuid(mixed $value): ?string
    {
        return is_string($value) && Uuid::isValid($value) ? strtolower($value) : null;
    }

    public static function str(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    public static function int(mixed $value): int
    {
        return is_int($value) ? max(0, $value) : (is_numeric($value) ? max(0, (int) $value) : 0);
    }

    /** Message text from a Whatomate message: webhook "content" string or API {"body": "..."}. */
    public static function text(mixed $content): string
    {
        if (is_array($content)) {
            $content = $content['body'] ?? '';
        }
        return is_string($content) ? mb_substr($content, 0, self::TEXT_LIMIT) : '';
    }

    public static function direction(mixed $value): ?string
    {
        return match ($value) {
            'incoming', 'inbound' => 'incoming',
            'outgoing', 'outbound' => 'outgoing',
            default => null,
        };
    }
}
