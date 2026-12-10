<?php

declare(strict_types=1);

namespace App\Notifications\Devices;

use App\Support\Database;

final class DeviceRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findByInstallation(string $installationId): ?array
    {
        return $this->db->one('SELECT * FROM notify_devices WHERE installation_id = ?', [$installationId]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM notify_devices WHERE id = ?', [$id]);
    }

    /**
     * Active installations for the given users, restricted to allowed Expo projects.
     *
     * @param list<string> $userIds
     * @param list<string> $allowedProjectIds empty = any project
     * @return list<array<string, mixed>>
     */
    public function activeForUsers(array $userIds, array $allowedProjectIds): array
    {
        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) {
            return [];
        }
        $sql = 'SELECT * FROM notify_devices WHERE active = 1 AND whatomate_user_id IN (' . Database::placeholders(count($userIds)) . ')';
        $params = $userIds;
        if ($allowedProjectIds !== []) {
            $sql .= ' AND expo_project_id IN (' . Database::placeholders(count($allowedProjectIds)) . ')';
            $params = array_merge($params, array_values($allowedProjectIds));
        }
        return $this->db->all($sql . ' ORDER BY id', $params);
    }

    /**
     * Upsert the registration for one installation. Any other active row holding the
     * same push token (reinstall, restored backup) is deactivated first.
     *
     * @param array{installation_id: string, user_id: string, user_name: ?string, user_email: ?string, platform: string, expo_push_token: string,
     *              expo_project_id: string, app_environment: string, app_version: ?string, device_label: ?string, preview_enabled: bool} $reg
     * @return array{row: array<string, mixed>, previous_user_id: ?string}
     */
    public function register(array $reg, string $secretHash, int $now): array
    {
        return $this->db->transaction(function (Database $db) use ($reg, $secretHash, $now): array {
            $db->run(
                "UPDATE notify_devices SET active = 0, deactivated_reason = 'token_moved', deactivated_at = ?, updated_at = ?
                 WHERE expo_push_token = ? AND installation_id <> ? AND active = 1",
                [$now, $now, $reg['expo_push_token'], $reg['installation_id']]
            );

            $existing = $db->one('SELECT * FROM notify_devices WHERE installation_id = ? FOR UPDATE', [$reg['installation_id']]);
            $fields = [
                'whatomate_user_id' => $reg['user_id'],
                'whatomate_user_name' => $reg['user_name'],
                'whatomate_user_email' => $reg['user_email'],
                'platform' => $reg['platform'],
                'expo_push_token' => $reg['expo_push_token'],
                'expo_project_id' => $reg['expo_project_id'],
                'app_environment' => $reg['app_environment'],
                'app_version' => $reg['app_version'],
                'device_label' => $reg['device_label'],
                'preview_enabled' => $reg['preview_enabled'] ? 1 : 0,
                'device_secret_hash' => $secretHash,
                'active' => 1,
                'deactivated_reason' => null,
                'deactivated_at' => null,
                'updated_at' => $now,
                'last_registered_at' => $now,
            ];

            if ($existing === null) {
                $row = ['installation_id' => $reg['installation_id'], 'created_at' => $now] + $fields;
                $db->run(
                    'INSERT INTO notify_devices (' . implode(', ', array_keys($row)) . ') VALUES (' . Database::placeholders(count($row)) . ')',
                    array_values($row)
                );
                $previousUser = null;
            } else {
                $set = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($fields)));
                $db->run("UPDATE notify_devices SET {$set} WHERE id = ?", array_merge(array_values($fields), [(int) $existing['id']]));
                $previousUser = (string) $existing['whatomate_user_id'];
            }

            $row = $db->one('SELECT * FROM notify_devices WHERE installation_id = ?', [$reg['installation_id']]);

            return ['row' => $row ?? [], 'previous_user_id' => $previousUser];
        });
    }

    public function deactivate(int $id, string $reason, int $now): void
    {
        $this->db->run(
            'UPDATE notify_devices SET active = 0, deactivated_reason = ?, deactivated_at = ?, updated_at = ? WHERE id = ? AND active = 1',
            [$reason, $now, $now, $id]
        );
    }

    /** Turn alerts back on for a phone a Developer stopped. Returns false if it was not stopped by a Developer. */
    public function reactivate(int $id, int $now): bool
    {
        $stmt = $this->db->run(
            "UPDATE notify_devices SET active = 1, deactivated_reason = NULL, deactivated_at = NULL, updated_at = ?
             WHERE id = ? AND active = 0 AND deactivated_reason = 'admin'",
            [$now, $id]
        );
        return $stmt->rowCount() > 0;
    }

    /** Remove a phone (its delivery history goes with it). The app registers a new row when it next opens. */
    public function delete(int $id): void
    {
        $this->db->transaction(static function (Database $db) use ($id): void {
            $db->run('DELETE r FROM notify_mobile_reads r JOIN notify_devices d ON d.installation_id = r.installation_id WHERE d.id = ?', [$id]);
            $db->run('DELETE FROM notify_devices WHERE id = ?', [$id]);
        });
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function page(string $filter, string $search, int $limit, int $offset): array
    {
        $where = ['1=1'];
        $params = [];
        if ($filter === 'active') {
            $where[] = 'active = 1';
        } elseif ($filter === 'inactive') {
            $where[] = 'active = 0';
        }
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(whatomate_user_name LIKE ? OR whatomate_user_email LIKE ? OR device_label LIKE ? OR installation_id LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int) $this->db->value("SELECT COUNT(*) FROM notify_devices WHERE {$sqlWhere}", $params);
        $rows = $this->db->all(
            "SELECT id, installation_id, whatomate_user_id, whatomate_user_name, whatomate_user_email, platform, expo_project_id, app_environment,
                    app_version, device_label, preview_enabled, active, deactivated_reason, created_at, last_registered_at, deactivated_at
             FROM notify_devices WHERE {$sqlWhere} ORDER BY active DESC, last_registered_at DESC, id DESC LIMIT ? OFFSET ?",
            array_merge($params, [$limit, $offset])
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array{active: int, inactive: int, users: int} */
    public function counts(): array
    {
        $row = $this->db->one(
            'SELECT SUM(active = 1) AS a, SUM(active = 0) AS i, COUNT(DISTINCT CASE WHEN active = 1 THEN whatomate_user_id END) AS u FROM notify_devices'
        ) ?? [];
        return ['active' => (int) ($row['a'] ?? 0), 'inactive' => (int) ($row['i'] ?? 0), 'users' => (int) ($row['u'] ?? 0)];
    }
}
