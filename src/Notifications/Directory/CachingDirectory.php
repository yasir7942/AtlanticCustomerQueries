<?php

declare(strict_types=1);

namespace App\Notifications\Directory;

use App\Notifications\Organizations\Organization;
use App\Notifications\Support\Clock;
use App\Support\Database;

/**
 * Short cache (NOTIFY_DIRECTORY_CACHE_TTL_SECONDS) so a burst of messages does not query Whatomate
 * for every alert. On shared hosting every request is a new PHP process, so the cache lives in
 * MySQL (notify_directory_cache) with an in-memory layer for the current run.
 * Failures are never cached: eligibility is re-verified on the next attempt.
 */
final class CachingDirectory implements RecipientDirectory
{
    /** @var array<string, OrgAccessSnapshot> */
    private array $snapshots = [];

    /** @var array<string, array{at: int, owners: list<string>}> */
    private array $owners = [];

    public function __construct(
        private readonly RecipientDirectory $inner,
        private readonly Clock $clock,
        private readonly int $ttlSeconds,
        private readonly ?Database $db = null,
    ) {
    }

    public function snapshot(Organization $org): OrgAccessSnapshot
    {
        $now = $this->clock->now();
        $cached = $this->snapshots[$org->organizationId] ?? null;
        if ($cached !== null && $now - $cached->fetchedAt < $this->ttlSeconds) {
            return $cached;
        }
        $key = hash('sha256', 'snapshot|' . $org->id . '|' . $org->organizationId);
        $stored = $this->read($key, $now);
        if (is_array($stored)) {
            $snapshot = OrgAccessSnapshot::fromArray($stored);
            if ($snapshot->organizationId === $org->organizationId) {
                return $this->snapshots[$org->organizationId] = $snapshot;
            }
        }
        $snapshot = $this->inner->snapshot($org);
        $this->write($key, $snapshot->toArray(), $now);

        return $this->snapshots[$org->organizationId] = $snapshot;
    }

    public function contactOwners(Organization $org, string $contactId): array
    {
        $now = $this->clock->now();
        $memKey = $org->organizationId . '|' . $contactId;
        $cached = $this->owners[$memKey] ?? null;
        if ($cached !== null && $now - $cached['at'] < $this->ttlSeconds) {
            return $cached['owners'];
        }
        $key = hash('sha256', 'owners|' . $org->id . '|' . $contactId);
        $stored = $this->read($key, $now);
        if (is_array($stored) && isset($stored['owners']) && is_array($stored['owners'])) {
            $owners = array_values(array_filter($stored['owners'], 'is_string'));
        } else {
            $owners = $this->inner->contactOwners($org, $contactId);
            $this->write($key, ['owners' => $owners], $now);
        }
        if (count($this->owners) > 5000) {
            $this->owners = [];
        }
        $this->owners[$memKey] = ['at' => $now, 'owners' => $owners];

        return $owners;
    }

    /** Drop cached membership (after an admin change, or in tests). */
    public function forget(): void
    {
        $this->snapshots = [];
        $this->owners = [];
        $this->db?->run('DELETE FROM notify_directory_cache');
    }

    public function pruneExpired(): int
    {
        return $this->db === null ? 0 : $this->db->run('DELETE FROM notify_directory_cache WHERE expires_at < ?', [$this->clock->now()])->rowCount();
    }

    private function read(string $key, int $now): ?array
    {
        if ($this->db === null || $this->ttlSeconds <= 0) {
            return null;
        }
        $payload = $this->db->value('SELECT payload FROM notify_directory_cache WHERE cache_key = ? AND expires_at > ?', [$key, $now]);
        if (!is_string($payload)) {
            return null;
        }
        $data = json_decode($payload, true);
        return is_array($data) ? $data : null;
    }

    private function write(string $key, array $data, int $now): void
    {
        if ($this->db === null || $this->ttlSeconds <= 0) {
            return;
        }
        $this->db->run(
            'INSERT INTO notify_directory_cache (cache_key, payload, expires_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), expires_at = VALUES(expires_at)',
            [$key, json_encode($data, JSON_UNESCAPED_SLASHES), $now + $this->ttlSeconds]
        );
    }
}
