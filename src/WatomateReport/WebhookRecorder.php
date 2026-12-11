<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Notifications\Organizations\Organization;
use App\Support\Logger;

/**
 * Records verified Whatomate webhook events for the report, inside the existing per-organization
 * webhook (same URL, same HMAC check). Runs after the signature check and never changes the
 * webhook's response or the mobile alert flow: any failure here is logged and swallowed, e.g.
 * before the report's database tables exist.
 *
 * Events used: message.incoming (customer → business), message.outgoing and message.sent
 * (business → customer, if enabled in Whatomate's webhook settings), test (status only).
 */
final class WebhookRecorder
{
    public const MESSAGE_EVENTS = ['message.incoming', 'message.outgoing', 'message.sent'];

    public function __construct(
        private readonly ReportStore $store,
        private readonly OrgState $state,
        private readonly Attribution $attribution,
        private readonly Logger $logger,
    ) {
    }

    /** @param array<mixed> $payload decoded, signature-verified webhook body */
    public function record(Organization $org, string $event, array $payload): bool
    {
        try {
            $settings = $this->state->get($org->id);
            if ((int) ($settings['enabled'] ?? 0) !== 1) {
                return false;
            }
            $this->state->set($org->id, ['last_webhook_at' => utc_now(), 'last_webhook_event' => mb_substr($event, 0, 64)]);
            if (!in_array($event, self::MESSAGE_EVENTS, true) || !is_array($payload['data'] ?? null)) {
                return false;
            }
            $data = $payload['data'];
            $direction = $event === 'message.incoming' ? 'incoming' : 'outgoing';
            $contactId = Values::uuid($data['contact_id'] ?? null);
            $messageId = Values::uuid($data['message_id'] ?? null);
            $at = Values::utc($payload['timestamp'] ?? null) ?? utc_now();
            if ($contactId === null || $messageId === null) {
                $this->state->set($org->id, ['last_webhook_error' => 'Webhook ' . $event . ' without message_id/contact_id', 'last_webhook_error_at' => utc_now()]);
                return false;
            }
            $now = utc_now();
            $this->store->upsertContact($org->id, [
                'id' => $contactId,
                'phone_number' => $data['contact_phone'] ?? '',
                'profile_name' => $data['contact_name'] ?? '',
                'whatsapp_account' => $data['whatsapp_account'] ?? '',
                'last_message_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC')),
                'last_inbound_at' => $direction === 'incoming' ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC')) : null,
            ], $now);
            $this->store->upsertMessages($org->id, $contactId, [[
                'id' => $messageId,
                'contact_id' => $contactId,
                'whatsapp_account' => $data['whatsapp_account'] ?? '',
                'direction' => $direction,
                'message_type' => $data['message_type'] ?? '',
                'content' => $data['content'] ?? '',
                'reply_to_message_id' => $data['reply_to_message_id'] ?? null,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC')),
            ]], 'webhook', (int) $settings['store_text'] === 1, $now);
            if ($direction === 'incoming') {
                $this->attribution->linkContacts($org->id);
                $this->attribution->forContacts($org->id, [$contactId], (int) $settings['attribution_hours'], (int) $settings['conversation_hours']);
            }
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Watomate report could not record a webhook event', ['org' => $org->key(), 'event' => mb_substr($event, 0, 64), 'type' => $e::class]);
            try {
                $this->state->set($org->id, ['last_webhook_error' => mb_substr('Could not record ' . $event . ': ' . $e->getMessage(), 0, 255), 'last_webhook_error_at' => utc_now()]);
            } catch (\Throwable) {
                // report tables missing: nothing more to do
            }
            return false;
        }
    }
}
