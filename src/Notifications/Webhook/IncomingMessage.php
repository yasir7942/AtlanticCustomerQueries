<?php

declare(strict_types=1);

namespace App\Notifications\Webhook;

use App\Notifications\Support\Uuid;

/**
 * The fields of a Whatomate "message.incoming" event that the service needs.
 * Media URLs are deliberately dropped: they never enter the queue or a push payload.
 */
final class IncomingMessage
{
    public const PREVIEW_TEXT_LIMIT = 240;

    public function __construct(
        public readonly string $messageId,
        public readonly string $contactId,
        public readonly string $whatsappAccount,
        public readonly string $messageType,
        public readonly string $contactName,
        public readonly string $contactPhone,
        public readonly string $text,
        public readonly ?int $occurredAt,
    ) {
    }

    /**
     * @param array<mixed> $payload decoded webhook body
     * @throws \InvalidArgumentException when required routing fields are missing
     */
    public static function fromPayload(array $payload): self
    {
        $data = $payload['data'] ?? null;
        if (!is_array($data)) {
            throw new \InvalidArgumentException('data object missing');
        }
        $messageId = self::str($data, 'message_id');
        $contactId = strtolower(self::str($data, 'contact_id'));
        $account = self::str($data, 'whatsapp_account');
        if (!Uuid::isValid($messageId) || !Uuid::isValid($contactId)) {
            throw new \InvalidArgumentException('message_id and contact_id must be UUIDs');
        }
        if ($account === '' || mb_strlen($account) > 100) {
            throw new \InvalidArgumentException('whatsapp_account missing');
        }
        $direction = $data['direction'] ?? 'incoming';
        if ($direction !== 'incoming') {
            throw new \InvalidArgumentException('not an incoming message');
        }

        $occurredAt = null;
        if (is_string($payload['timestamp'] ?? null)) {
            $ts = strtotime($payload['timestamp']);
            $occurredAt = $ts === false ? null : $ts;
        }

        $type = preg_replace('/[^a-z_]/', '', strtolower(self::str($data, 'message_type'))) ?: 'text';

        return new self(
            messageId: strtolower($messageId),
            contactId: $contactId,
            whatsappAccount: $account,
            messageType: substr($type, 0, 32),
            contactName: mb_substr(self::str($data, 'contact_name'), 0, 100),
            contactPhone: mb_substr(self::str($data, 'contact_phone'), 0, 32),
            text: mb_substr(self::str($data, 'content'), 0, self::PREVIEW_TEXT_LIMIT),
            occurredAt: $occurredAt,
        );
    }

    /** Organization + business account + message id: identical webhook retries collapse to one alert. */
    public function dedupeKey(string $organizationId): string
    {
        return hash('sha256', strtolower($organizationId) . "\n" . $this->whatsappAccount . "\n" . $this->messageId);
    }

    /** @return array{name: string, phone: string, type: string, text: string} */
    public function previewFields(): array
    {
        return ['name' => $this->contactName, 'phone' => $this->contactPhone, 'type' => $this->messageType, 'text' => $this->text];
    }

    /** @param array<mixed> $data */
    private static function str(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
