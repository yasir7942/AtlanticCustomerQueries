<?php

declare(strict_types=1);

namespace App\Notifications\Queue;

use App\Support\Database;

/** Small key/value state in notify_runtime: last cron run, last prune. */
final class RuntimeState
{
    public function __construct(private readonly Database $db)
    {
    }

    public function set(string $name, string $value, int $now): void
    {
        $this->db->run(
            'INSERT INTO notify_runtime (name, value, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
            [$name, substr($value, 0, 255), $now]
        );
    }

    /** @return array{value: string, updated_at: int}|null */
    public function get(string $name): ?array
    {
        $row = $this->db->one('SELECT value, updated_at FROM notify_runtime WHERE name = ?', [$name]);
        return $row === null ? null : ['value' => (string) $row['value'], 'updated_at' => (int) $row['updated_at']];
    }
}
