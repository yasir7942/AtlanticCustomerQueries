<?php

declare(strict_types=1);

namespace App\Notifications\Push;

use App\Notifications\Organizations\Organization;
use App\Notifications\NotifySettings;

/**
 * Builds one Expo push message (an OS-displayable notification message, so it is shown
 * on locked, backgrounded and closed apps). Only routing identifiers go into "data";
 * media URLs and credentials never do.
 */
final class PushMessageBuilder
{
    public const NEUTRAL_TITLE = 'Atlantic Chat';
    public const NEUTRAL_BODY = 'New message in Atlantic Chat';
    private const BODY_LIMIT = 160;

    public function __construct(private readonly NotifySettings $settings)
    {
    }

    /**
     * @param array{name?: string, phone?: string, type?: string, text?: string} $preview
     * @return array<string, mixed>
     */
    public function build(
        string $pushToken,
        Organization $org,
        string $contactId,
        string $messageId,
        string $whatsappAccount,
        string $eventPublicId,
        array $preview,
        bool $devicePreviewEnabled,
        bool $maskPhoneNumbers,
        string $recipientUserId = '',
    ): array {
        $showPreview = $devicePreviewEnabled && $org->preview === Organization::PREVIEW_ALLOW;
        if ($showPreview) {
            $sender = Masking::senderLabel($preview['name'] ?? '', $preview['phone'] ?? '', $maskPhoneNumbers);
            $title = self::truncate($org->displayName . ' · ' . $sender, 80);
            $body = self::bodyFor($preview['type'] ?? 'text', $preview['text'] ?? '');
        } else {
            $title = self::NEUTRAL_TITLE;
            $body = self::NEUTRAL_BODY;
        }

        return [
            'to' => $pushToken,
            'title' => $title,
            'body' => $body,
            'data' => [
                'type' => 'chat_message',
                'v' => 1,
                'orgId' => $org->organizationId,
                'contactId' => $contactId,
                'messageId' => $messageId,
                'account' => $whatsappAccount,
                'eventId' => $eventPublicId,
                // Lets the phone ignore a tapped alert addressed to a user who is no longer signed in on it.
                'uh' => self::userHash($recipientUserId),
            ],
            'sound' => 'default',
            'priority' => 'high',
            'channelId' => $this->settings->androidChannelId,
            'categoryId' => $this->settings->categoryId,
            'threadId' => self::threadId($org->organizationId, $whatsappAccount, $contactId),
            'interruptionLevel' => 'active',
            'ttl' => $this->settings->pushTtlSeconds,
        ];
    }

    /** First 16 hex characters of SHA-256(lower-case user id); the app computes the same value. */
    public static function userHash(string $userId): string
    {
        return substr(hash('sha256', strtolower($userId)), 0, 16);
    }

    /** Same conversation => same thread, so iOS (and Android where supported) groups alerts without replacing them. */
    public static function threadId(string $orgId, string $account, string $contactId): string
    {
        return 'conv_' . substr(hash('sha256', $orgId . '|' . $account . '|' . $contactId), 0, 32);
    }

    /** Whatomate masks phone numbers and phone-like names, not message text, so neither does this. */
    public static function bodyFor(string $type, string $text): string
    {
        $text = self::clean($text);
        $label = match ($type) {
            'text', 'button_reply', 'button', 'interactive', 'nfm_reply', 'list_reply' => null,
            'image' => '📷 Photo',
            'video' => '🎥 Video',
            'audio', 'voice' => '🎤 Voice message',
            'document' => '📄 Document',
            'sticker' => 'Sticker',
            'location' => '📍 Location',
            'contacts', 'contact' => '👤 Contact card',
            'reaction' => 'Reacted to a message',
            default => 'New message',
        };
        if ($label === null) {
            return $text !== '' ? self::truncate($text, self::BODY_LIMIT) : 'New message';
        }
        if ($text !== '' && in_array($type, ['image', 'video', 'document'], true)) {
            return self::truncate($label . ' · ' . $text, self::BODY_LIMIT);
        }

        return $label;
    }

    private static function clean(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function truncate(string $text, int $limit): string
    {
        return mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, $limit - 1)) . '…';
    }
}
