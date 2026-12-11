<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Support\Database;

/** Per-organization report settings and sync state (wr_org_state). */
final class OrgState
{
    public const DEFAULTS = [
        'enabled' => 1,
        'attribution_hours' => 72,
        'conversation_hours' => 24,
        'backfill_days' => 90,
        'store_text' => 1,
        'text_retention_days' => 365,
    ];

    /** Allowed ranges for the editable settings. */
    public const LIMITS = [
        'attribution_hours' => [1, 720],
        'conversation_hours' => [0, 168],
        'backfill_days' => [1, 730],
        'text_retention_days' => [0, 3650],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed> */
    public function get(int $orgRef): array
    {
        $row = $this->db->one('SELECT * FROM wr_org_state WHERE org_ref = ?', [$orgRef]);
        if ($row === null) {
            $this->db->run('INSERT IGNORE INTO wr_org_state (org_ref, updated_at) VALUES (?, ?)', [$orgRef, utc_now()]);
            $row = $this->db->one('SELECT * FROM wr_org_state WHERE org_ref = ?', [$orgRef]) ?? [];
        }
        return $row;
    }

    /** @param array<string, mixed> $values column => value (column names come from this class only) */
    public function set(int $orgRef, array $values): void
    {
        $this->get($orgRef);
        $sets = [];
        $params = [];
        foreach ($values as $col => $value) {
            if (!preg_match('/^[a-z_]+$/', $col)) {
                throw new \InvalidArgumentException('bad column');
            }
            $sets[] = "{$col} = ?";
            $params[] = $value;
        }
        $params[] = utc_now();
        $params[] = $orgRef;
        $this->db->run('UPDATE wr_org_state SET ' . implode(', ', $sets) . ', updated_at = ? WHERE org_ref = ?', $params);
    }

    /**
     * Validate the settings form.
     *
     * @param array<string, mixed> $input
     * @return array{0: array<string, int>, 1: array<string, string>} values, errors
     */
    public static function validate(array $input): array
    {
        $values = ['enabled' => !empty($input['enabled']) ? 1 : 0, 'store_text' => !empty($input['store_text']) ? 1 : 0];
        $errors = [];
        foreach (self::LIMITS as $key => [$min, $max]) {
            $raw = trim((string) ($input[$key] ?? ''));
            if (!ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
                $errors[$key] = sprintf('Enter a whole number from %d to %d.', $min, $max);
                continue;
            }
            $values[$key] = (int) $raw;
        }
        return [$values, $errors];
    }

    /** @param array<string, mixed> $detail */
    public function logRun(int $orgRef, string $trigger, string $startedAt, bool $ok, int $calls, array $detail, ?string $error): void
    {
        $this->db->run(
            'INSERT INTO wr_sync_log (org_ref, trigger_by, started_at, finished_at, ok, api_calls, detail_json, error) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$orgRef, $trigger, $startedAt, utc_now(), $ok ? 1 : 0, $calls, json_encode($detail), $error === null ? null : mb_substr($error, 0, 500)]
        );
        // Keep the last 50 runs per organization.
        $cut = $this->db->value('SELECT id FROM wr_sync_log WHERE org_ref = ? ORDER BY id DESC LIMIT 1 OFFSET 50', [$orgRef]);
        if ($cut !== null && $cut !== false) {
            $this->db->run('DELETE FROM wr_sync_log WHERE org_ref = ? AND id <= ?', [$orgRef, (int) $cut]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function recentRuns(int $orgRef, int $limit = 10): array
    {
        return $this->db->all('SELECT * FROM wr_sync_log WHERE org_ref = ? ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)), [$orgRef]);
    }
}
