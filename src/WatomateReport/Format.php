<?php

declare(strict_types=1);

namespace App\WatomateReport;

/** Display helpers for the report templates. "—" always means "not available", never zero. */
final class Format
{
    public static function pct(mixed $v): string
    {
        return $v === null || $v === '' ? '—' : round((float) $v * 100, 1) . '%';
    }

    public static function num(mixed $v): string
    {
        return $v === null || $v === '' ? '—' : number_format((float) $v);
    }

    /** Seconds → "45 s", "12 min", "3 h 5 min", "2.5 days". */
    public static function duration(mixed $seconds): string
    {
        if ($seconds === null || $seconds === '') {
            return '—';
        }
        $s = (float) $seconds;
        return match (true) {
            $s < 60 => round($s) . ' s',
            $s < 3600 => round($s / 60) . ' min',
            $s < 86400 => intdiv((int) $s, 3600) . ' h' . ((int) round(fmod($s, 3600) / 60) > 0 ? ' ' . (int) round(fmod($s, 3600) / 60) . ' min' : ''),
            default => round($s / 86400, 1) . ' days',
        };
    }

    public static function source(?string $source): string
    {
        return match ($source) {
            'reply_to' => 'Quoted / answered the campaign',
            'after_send' => 'First message after the campaign',
            'existing_conversation' => 'Already chatting (not counted)',
            default => '',
        };
    }

    /** CSS modifier for an engagement label. */
    public static function engagementClass(string $label): string
    {
        return match ($label) {
            'Ongoing conversation', 'Replied several times', 'Replied once' => 'status-ok',
            'Already chatting' => 'status-new',
            'Failed to send' => 'status-error',
            'No reply' => 'status-off',
            default => 'status-warn',
        };
    }
}
