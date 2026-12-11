<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Support\Time;

/** Report date range in the viewer's time zone, with the previous range of equal length for comparison. */
final class Period
{
    public const OPTIONS = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        'this_month' => 'This month',
        'custom' => 'Custom range',
    ];

    private function __construct(
        public readonly string $key,
        public readonly string $from,
        public readonly string $to,
        public readonly string $start,
        public readonly string $end,
        public readonly string $prevFrom,
        public readonly string $prevTo,
        public readonly string $prevStart,
        public readonly string $prevEnd,
        public readonly string $zone,
    ) {
    }

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query, string $zone): self
    {
        $key = is_string($query['period'] ?? null) && isset(self::OPTIONS[$query['period']]) ? $query['period'] : '30d';
        $today = Time::today($zone);
        [$from, $to] = match ($key) {
            'today' => [$today, $today],
            'yesterday' => [Time::daysAgo($zone, 1), Time::daysAgo($zone, 1)],
            '7d' => [Time::daysAgo($zone, 6), $today],
            'this_month' => [substr($today, 0, 8) . '01', $today],
            'custom' => [
                is_string($query['from'] ?? null) && Time::isLocalDate($query['from']) ? $query['from'] : Time::daysAgo($zone, 29),
                is_string($query['to'] ?? null) && Time::isLocalDate($query['to']) ? $query['to'] : $today,
            ],
            default => [Time::daysAgo($zone, 29), $today],
        };
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        // At most two years in one report.
        if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 731) {
            $from = (new \DateTimeImmutable($to))->modify('-731 days')->format('Y-m-d');
        }
        $days = (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
        $prevTo = (new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
        $prevFrom = (new \DateTimeImmutable($prevTo))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        [$start, $end] = Time::utcRange($from, $to, $zone);
        [$prevStart, $prevEnd] = Time::utcRange($prevFrom, $prevTo, $zone);

        return new self($key, $from, $to, (string) $start, (string) $end, $prevFrom, $prevTo, (string) $prevStart, (string) $prevEnd, $zone);
    }

    /** @return array<string, string> */
    public function query(): array
    {
        return $this->key === 'custom' ? ['period' => 'custom', 'from' => $this->from, 'to' => $this->to] : ['period' => $this->key];
    }

    /** @return list<string> local dates from..to */
    public function dates(): array
    {
        return Time::dateSeries($this->from, $this->to, 800);
    }

    public function label(): string
    {
        $f = date_create($this->from);
        $t = date_create($this->to);
        return $this->from === $this->to ? $f->format('d M Y') : $f->format('d M Y') . ' – ' . $t->format('d M Y');
    }

    public function prevLabel(): string
    {
        return date_create($this->prevFrom)->format('d M') . ' – ' . date_create($this->prevTo)->format('d M Y');
    }
}
