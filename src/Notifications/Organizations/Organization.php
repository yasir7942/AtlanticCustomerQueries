<?php

declare(strict_types=1);

namespace App\Notifications\Organizations;

/**
 * One Whatomate organization this application accepts webhooks for, with its secrets decrypted.
 * Configured by a Developer on Notifications → Organizations; never supplied by a phone.
 */
final class Organization
{
    public const PREVIEW_ALLOW = 'allow';
    public const PREVIEW_NEVER = 'never';

    /**
     * @param list<string> $webhookSecrets current secret first, then the previous one while a rotation is in progress
     * @param list<string> $whatsappAccounts optional allow-list of receiving WhatsApp account names
     */
    public function __construct(
        public readonly int $id,
        public readonly string $organizationId,
        public readonly string $displayName,
        public readonly string $webhookId,
        public readonly array $webhookSecrets,
        public readonly ?string $whatomateApiKey,
        public readonly string $preview,
        public readonly ?bool $maskPhoneNumbers,
        public readonly array $whatsappAccounts,
        public readonly bool $active = true,
    ) {
    }

    /** Short identifier used in queue rows and logs. */
    public function key(): string
    {
        return (string) $this->id;
    }

    public function acceptsAccount(string $account): bool
    {
        return $this->whatsappAccounts === [] || in_array($account, $this->whatsappAccounts, true);
    }
}
