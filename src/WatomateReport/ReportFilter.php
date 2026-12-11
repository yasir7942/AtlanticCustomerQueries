<?php

declare(strict_types=1);

namespace App\WatomateReport;

/** Report filters from the query string (all optional). */
final class ReportFilter
{
    public const ENGAGEMENT = [
        'replied' => 'Replied to the campaign',
        'multiple' => 'Replied several times',
        'not_continued' => 'Replied, did not continue',
        'ongoing' => 'Ongoing conversation',
        'existing' => 'Already chatting (not counted)',
        'no_reply' => 'No reply',
        'failed' => 'Failed to send',
    ];

    public function __construct(
        public readonly ?int $org = null,
        public readonly ?int $campaign = null,
        public readonly string $account = '',
        public readonly string $template = '',
        public readonly string $q = '',
        public readonly string $engagement = '',
        public readonly string $granularity = 'day',
    ) {
    }

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query): self
    {
        $int = static fn (string $k): ?int => is_string($query[$k] ?? null) && ctype_digit($query[$k]) && (int) $query[$k] > 0 ? (int) $query[$k] : null;
        $str = static fn (string $k, int $max): string => is_string($query[$k] ?? null) ? mb_substr(trim($query[$k]), 0, $max) : '';
        $engagement = $str('engagement', 20);
        $granularity = $str('granularity', 5);
        return new self(
            org: $int('org'),
            campaign: $int('campaign'),
            account: $str('account', 100),
            template: $str('template', 255),
            q: $str('q', 100),
            engagement: isset(self::ENGAGEMENT[$engagement]) ? $engagement : '',
            granularity: in_array($granularity, ['day', 'week', 'month'], true) ? $granularity : 'day',
        );
    }

    /** @return array<string, string|int> non-empty filters, for links */
    public function query(): array
    {
        return array_filter([
            'org' => $this->org, 'campaign' => $this->campaign, 'account' => $this->account, 'template' => $this->template,
            'q' => $this->q, 'engagement' => $this->engagement, 'granularity' => $this->granularity === 'day' ? null : $this->granularity,
        ], static fn ($v): bool => $v !== null && $v !== '');
    }
}
