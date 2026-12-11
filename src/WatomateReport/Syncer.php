<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Notifications\Organizations\Organization;
use App\Notifications\Organizations\OrganizationRepository;
use App\Notifications\Support\Clock;
use App\Support\Database;
use App\Support\Logger;

/**
 * Incremental Whatomate → report sync, safe for shared hosting (no long-running worker): each run
 * works within a time budget and continues where the last one stopped.
 *
 *  1. Campaigns: the full list (small; Whatomate's counters change while a campaign runs).
 *  2. Recipients: only for campaigns whose counters changed since the last read (plus a 6-hourly
 *     re-read of campaigns from the last 7 days), newest first.
 *  3. Contacts: newest activity first, stopping at the previous watermark (first run: back to the
 *     backfill limit).
 *  4. Message history: contacts with activity newer than what is stored, newest first, cursor paging
 *     (never marks chats read), back to the backfill limit or the previously stored messages.
 *  5. Reply attribution for everything that changed, then the text retention clean-up.
 */
final class Syncer
{
    private const MAX_CAMPAIGN_PAGES = 50;
    private const MAX_CONTACT_PAGES = 200;
    private const MAX_MESSAGE_PAGES_PER_CONTACT = 20;
    private const LOCK = 'atlantic_wr_sync_';

    public function __construct(
        private readonly Database $db,
        private readonly OrganizationRepository $organizations,
        private readonly WhatomateReportClient $api,
        private readonly ReportStore $store,
        private readonly Attribution $attribution,
        private readonly OrgState $state,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Sync every active organization that has an API key and the report enabled.
     *
     * @return array<int, array<string, mixed>> org id => result
     */
    public function syncAll(int $maxSeconds, string $trigger = 'cron'): array
    {
        $results = [];
        $started = $this->clock->now();
        $orgs = array_values(array_filter($this->organizations->active(), static fn (Organization $o): bool => $o->whatomateApiKey !== null));
        foreach ($orgs as $i => $org) {
            $left = $maxSeconds - ($this->clock->now() - $started);
            if ($left < 3) {
                break;
            }
            // Share the remaining time fairly between the organizations still to do.
            $results[$org->id] = $this->syncOrg($org, max(3, intdiv($left, count($orgs) - $i)), $trigger);
        }
        return $results;
    }

    /** @return array<string, mixed> */
    public function syncOrg(Organization $org, int $maxSeconds, string $trigger = 'cron'): array
    {
        $settings = $this->state->get($org->id);
        if ((int) $settings['enabled'] !== 1) {
            return ['skipped' => 'disabled'];
        }
        if ((int) $this->db->value('SELECT GET_LOCK(?, 0)', [self::LOCK . $org->id]) !== 1) {
            return ['skipped' => 'locked'];
        }
        $startedAt = utc_now();
        $deadline = $this->clock->now() + $maxSeconds;
        $this->api->calls = 0;
        $detail = ['campaigns' => 0, 'recipients' => 0, 'contacts' => 0, 'messages' => 0, 'contacts_with_history' => 0, 'complete' => false];
        $error = null;
        $this->state->set($org->id, ['sync_started_at' => $startedAt]);
        try {
            $hours = (int) $settings['attribution_hours'];
            $conv = (int) $settings['conversation_hours'];
            $now = utc_now();

            $toRead = $this->syncCampaigns($org, $now, $detail);
            $readCampaigns = [];
            foreach ($toRead as [$campaignRef, $campaignId, $signature]) {
                if ($this->clock->now() >= $deadline) {
                    break;
                }
                $detail['recipients'] += $this->store->upsertRecipients($org->id, $campaignRef, $this->api->recipients($org, $campaignId), utc_now());
                $this->db->run('UPDATE wr_campaigns SET recipients_synced_at = ?, recipients_signature = ? WHERE id = ?', [utc_now(), $signature, $campaignRef]);
                $readCampaigns[] = $campaignRef;
            }

            if ($this->clock->now() < $deadline) {
                $this->syncContacts($org, $settings, $deadline, $detail);
            }
            $touched = $this->clock->now() < $deadline ? $this->syncMessages($org, $settings, $deadline, $detail) : [];

            $this->attribution->linkContacts($org->id);
            foreach ($readCampaigns as $campaignRef) {
                $this->attribution->forCampaign($org->id, $campaignRef, $hours, $conv);
            }
            if ($touched !== []) {
                $this->attribution->forContacts($org->id, $touched, $hours, $conv);
            }
            $this->attribution->sentSince($org->id, gmdate('Y-m-d H:i:s', $this->clock->now() - ($hours + 48) * 3600), $hours, $conv);

            if ($settings['last_prune_at'] === null || strtotime($settings['last_prune_at'] . ' UTC') < $this->clock->now() - 86400) {
                $detail['text_erased'] = $this->store->pruneText($org->id, (int) $settings['text_retention_days'], utc_now());
                $this->state->set($org->id, ['last_prune_at' => utc_now()]);
            }
            $detail['complete'] = count($readCampaigns) === count($toRead) && $this->pendingContacts($org->id, $settings) === 0;
            $this->state->set($org->id, ['last_ok_at' => utc_now(), 'sync_finished_at' => utc_now(), 'last_error' => null]);
        } catch (ReportApiError $e) {
            $error = $e->getMessage();
        } catch (\Throwable $e) {
            $error = 'Sync failed: ' . $e->getMessage();
            $this->logger->error('Watomate report sync failed', ['org' => $org->key(), 'type' => $e::class, 'detail' => $e->getMessage()]);
        } finally {
            if ($error !== null) {
                $this->state->set($org->id, ['last_error' => mb_substr($error, 0, 500), 'last_error_at' => utc_now(), 'sync_finished_at' => utc_now()]);
            }
            $this->state->logRun($org->id, $trigger, $startedAt, $error === null, $this->api->calls, $detail, $error);
            $this->db->value('SELECT RELEASE_LOCK(?)', [self::LOCK . $org->id]);
        }

        return $detail + ['ok' => $error === null, 'error' => $error, 'api_calls' => $this->api->calls];
    }

    /** Contacts whose stored message history is behind Whatomate (within the backfill limit). */
    public function pendingContacts(int $orgRef, array $settings): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM wr_contacts WHERE org_ref = ? AND last_message_at >= ?
               AND (messages_through_at IS NULL OR last_message_at > messages_through_at)',
            [$orgRef, $this->backfillCut($settings)]
        );
    }

    /** Refresh one customer's history now (customer page button). */
    public function syncContactHistory(Organization $org, string $contactId): int
    {
        $settings = $this->state->get($org->id);
        $detail = ['messages' => 0, 'contacts_with_history' => 0];
        $this->readHistory($org, $contactId, null, (bool) $settings['store_text'], $this->backfillCut($settings), $this->clock->now() + 20, $detail);
        $this->attribution->linkContacts($org->id);
        $this->attribution->forContacts($org->id, [$contactId], (int) $settings['attribution_hours'], (int) $settings['conversation_hours']);
        return $detail['messages'];
    }

    /**
     * @param array<string, mixed> $detail
     * @return list<array{0: int, 1: string, 2: string}> campaigns whose recipients must be read
     */
    private function syncCampaigns(Organization $org, string $now, array &$detail): array
    {
        $toRead = [];
        $seen = [];
        for ($page = 1; $page <= self::MAX_CAMPAIGN_PAGES; $page++) {
            $result = $this->api->campaigns($org, $page);
            foreach ($result['items'] as $c) {
                $row = $this->store->upsertCampaign($org->id, $c, $now);
                if ($row === null) {
                    continue;
                }
                $seen[] = $row['id'];
                $detail['campaigns']++;
                if ($row['needs_recipients']) {
                    $toRead[] = [$row['id'], (string) $c['id'], $row['signature']];
                }
            }
            if (count($result['items']) < WhatomateReportClient::PAGE_SIZE || $detail['campaigns'] >= $result['total']) {
                // Complete list: campaigns no longer in Whatomate are kept for history but flagged.
                if ($seen !== []) {
                    $this->db->run('UPDATE wr_campaigns SET removed_in_whatomate = 1 WHERE org_ref = ? AND id NOT IN (' . Database::placeholders(count($seen)) . ')', array_merge([$org->id], $seen));
                }
                break;
            }
        }
        $this->state->set($org->id, ['campaigns_synced_at' => utc_now()]);
        return $toRead;
    }

    /** @param array<string, mixed> $settings @param array<string, mixed> $detail */
    private function syncContacts(Organization $org, array $settings, int $deadline, array &$detail): void
    {
        $watermark = $settings['contacts_watermark'];
        $backfilled = (int) $settings['contacts_backfilled'] === 1;
        // Overlap of 10 minutes so contacts updated during the previous run are not missed.
        $stopAt = $backfilled && $watermark !== null ? gmdate('Y-m-d H:i:s', strtotime($watermark . ' UTC') - 600) : $this->backfillCut($settings);
        // The first (backfill) pass may take several runs: it resumes at the next page and leaves
        // at least half of the run for message history.
        $startPage = $backfilled ? 1 : (int) $settings['contacts_resume_page'] + 1;
        $phaseEnd = $backfilled ? $deadline : min($deadline, $this->clock->now() + max(3, intdiv($deadline - $this->clock->now(), 2)));
        $newest = $watermark;
        $finished = false;
        $lastPage = $startPage - 1;
        for ($page = $startPage; $page < $startPage + self::MAX_CONTACT_PAGES && $this->clock->now() < $phaseEnd; $page++) {
            $result = $this->api->contacts($org, $page);
            $lastPage = $page;
            foreach ($result['items'] as $c) {
                $last = Values::utc($c['last_message_at'] ?? null);
                if ($last === null || $last < $stopAt) {
                    $finished = true;
                    break;
                }
                if ($this->store->upsertContact($org->id, $c, utc_now()) !== null) {
                    $detail['contacts']++;
                    $newest = $newest === null || $last > $newest ? $last : $newest;
                }
            }
            if ($finished || count($result['items']) < WhatomateReportClient::PAGE_SIZE) {
                $finished = true;
                break;
            }
        }
        // The watermark only moves once a pass reached the previous one, so an interrupted pass restarts.
        if ($finished) {
            $this->state->set($org->id, ['contacts_watermark' => $newest, 'contacts_backfilled' => 1, 'contacts_resume_page' => 0]);
        } elseif (!$backfilled) {
            $this->state->set($org->id, ['contacts_watermark' => $newest, 'contacts_resume_page' => $lastPage]);
        }
    }

    /**
     * @param array<string, mixed> $settings @param array<string, mixed> $detail
     * @return list<string> contacts that received new messages
     */
    private function syncMessages(Organization $org, array $settings, int $deadline, array &$detail): array
    {
        $cut = $this->backfillCut($settings);
        $touched = [];
        $contacts = $this->db->all(
            'SELECT contact_id, messages_through_at FROM wr_contacts
             WHERE org_ref = ? AND last_message_at >= ? AND (messages_through_at IS NULL OR last_message_at > messages_through_at)
             ORDER BY last_message_at DESC LIMIT 500',
            [$org->id, $cut]
        );
        foreach ($contacts as $c) {
            if ($this->clock->now() >= $deadline) {
                break;
            }
            if ($this->readHistory($org, (string) $c['contact_id'], $c['messages_through_at'], (bool) $settings['store_text'], $cut, $deadline, $detail) > 0) {
                $touched[] = (string) $c['contact_id'];
            }
        }
        return $touched;
    }

    /**
     * Newest → older pages until the previously stored point, the backfill limit or the end.
     *
     * @param array<string, mixed> $detail
     */
    private function readHistory(Organization $org, string $contactId, ?string $throughAt, bool $storeText, string $cut, int $deadline, array &$detail): int
    {
        $before = null;
        $stored = 0;
        $newest = null;
        $complete = false;
        for ($page = 0; $page < self::MAX_MESSAGE_PAGES_PER_CONTACT; $page++) {
            $result = $this->api->messages($org, $contactId, $before);
            $r = $this->store->upsertMessages($org->id, $contactId, $result['items'], 'api', $storeText, utc_now());
            $stored += $r['stored'];
            if ($r['newest_at'] !== null && ($newest === null || $r['newest_at'] > $newest)) {
                $newest = $r['newest_at'];
            }
            $reachedStored = $throughAt !== null && $r['oldest_at'] !== null && $r['oldest_at'] <= $throughAt;
            $reachedCut = $r['oldest_at'] !== null && $r['oldest_at'] < $cut;
            if (!$result['has_more'] || $r['oldest_id'] === null || $reachedStored || $reachedCut) {
                $complete = true;
                break;
            }
            if ($this->clock->now() >= $deadline) {
                break;
            }
            $before = $r['oldest_id'];
        }
        $detail['messages'] += $stored;
        $detail['contacts_with_history']++;
        if ($complete) {
            // Everything up to the newest message is stored; contacts with no history are marked done too.
            $this->db->run(
                'UPDATE wr_contacts SET messages_synced_at = ?, messages_through_at = GREATEST(COALESCE(?, last_message_at), COALESCE(last_message_at, ?)) WHERE org_ref = ? AND contact_id = ?',
                [utc_now(), $newest, $newest ?? utc_now(), $org->id, $contactId]
            );
            $this->db->run(
                'UPDATE wr_contacts c
                 JOIN (SELECT MAX(m.created_at) AS last_in FROM wr_messages m WHERE m.org_ref = ? AND m.contact_id = ? AND m.direction = \'incoming\') x
                 SET c.last_inbound_at = COALESCE(GREATEST(c.last_inbound_at, x.last_in), c.last_inbound_at, x.last_in)
                 WHERE c.org_ref = ? AND c.contact_id = ?',
                [$org->id, $contactId, $org->id, $contactId]
            );
        }
        return $stored;
    }

    /** @param array<string, mixed> $settings */
    private function backfillCut(array $settings): string
    {
        return gmdate('Y-m-d H:i:s', $this->clock->now() - (int) $settings['backfill_days'] * 86400);
    }
}
