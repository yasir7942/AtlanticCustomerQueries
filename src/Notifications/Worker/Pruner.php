<?php

declare(strict_types=1);

namespace App\Notifications\Worker;

use App\Notifications\NotifySettings;
use App\Notifications\Support\Clock;
use App\Support\Database;

/**
 * Data minimisation: message previews are erased soon after alerts were sent, and old
 * queue rows and long-inactive installations are deleted after NOTIFY_RETENTION_DAYS.
 */
final class Pruner
{
    public function __construct(private readonly Database $db, private readonly NotifySettings $settings, private readonly Clock $clock)
    {
    }

    /** @return array{previews_cleared: int, events_deleted: int, devices_deleted: int, cache_deleted: int} */
    public function prune(): array
    {
        $now = $this->clock->now();
        $previewCutoff = $now - max($this->settings->previewRetentionSeconds, $this->settings->alertMaxAgeSeconds + 300);
        $cleared = $this->db->run('UPDATE notify_events SET preview_json = NULL WHERE preview_json IS NOT NULL AND received_at < ?', [$previewCutoff])->rowCount();

        $events = $this->db->run('DELETE FROM notify_events WHERE received_at < ?', [$now - $this->settings->retentionDays * 86400])->rowCount();
        $devices = $this->db->run(
            'DELETE FROM notify_devices WHERE active = 0 AND deactivated_at IS NOT NULL AND deactivated_at < ?',
            [$now - max(90, $this->settings->retentionDays) * 86400]
        )->rowCount();
        $cache = $this->db->run('DELETE FROM notify_directory_cache WHERE expires_at < ?', [$now])->rowCount();
        // Unread cursors of phones that no longer exist (pruned above or deleted by a Developer).
        (new \App\Notifications\Devices\MobileReadRepository($this->db))->pruneOrphans();

        return ['previews_cleared' => $cleared, 'events_deleted' => $events, 'devices_deleted' => $devices, 'cache_deleted' => $cache];
    }
}
