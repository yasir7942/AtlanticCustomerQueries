<?php

declare(strict_types=1);

namespace App\Notifications\Queue;

use App\Support\Database;

/**
 * Account-level push problems (invalid FCM/APNs credentials, sender mismatch, bad Expo
 * access token) are tracked here, separately from per-device errors, so an operator sees
 * "fix the credentials" instead of thousands of individual failed deliveries.
 */
final class ProviderIssueRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function record(string $code, string $scope, ?string $detail, int $now): void
    {
        $this->db->run(
            'INSERT INTO notify_provider_issues (code, scope, detail, first_seen_at, last_seen_at, occurrences, resolved_at)
             VALUES (?, ?, ?, ?, ?, 1, NULL)
             ON DUPLICATE KEY UPDATE occurrences = occurrences + 1, last_seen_at = VALUES(last_seen_at), detail = VALUES(detail), resolved_at = NULL',
            [substr($code, 0, 64), substr($scope, 0, 64), $detail === null ? null : substr($detail, 0, 255), $now, $now]
        );
    }

    public function resolve(string $code, ?string $scope, int $now): int
    {
        if ($scope === null) {
            return $this->db->run('UPDATE notify_provider_issues SET resolved_at = ? WHERE code = ? AND resolved_at IS NULL', [$now, $code])->rowCount();
        }
        return $this->db->run('UPDATE notify_provider_issues SET resolved_at = ? WHERE code = ? AND scope = ? AND resolved_at IS NULL', [$now, $code, $scope])->rowCount();
    }

    /** @return list<array<string, mixed>> */
    public function open(): array
    {
        return $this->db->all('SELECT * FROM notify_provider_issues WHERE resolved_at IS NULL ORDER BY last_seen_at DESC');
    }

    /** @return list<array<string, mixed>> */
    public function recentlyResolved(int $limit = 20): array
    {
        return $this->db->all('SELECT * FROM notify_provider_issues WHERE resolved_at IS NOT NULL ORDER BY resolved_at DESC LIMIT ' . max(1, $limit));
    }
}
