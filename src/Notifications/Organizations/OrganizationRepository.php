<?php

declare(strict_types=1);

namespace App\Notifications\Organizations;

use App\Notifications\Support\Clock;
use App\Notifications\Support\SecretBox;
use App\Notifications\Support\Uuid;
use App\Support\Database;
use App\Support\Logger;
use PDOException;

/**
 * Whatomate organizations stored in notify_organizations. Secrets are encrypted at rest
 * (SecretBox) and only decrypted in memory for the request or cron run that needs them.
 */
final class OrganizationRepository
{
    /** A rotated-out webhook secret keeps working this long, so Whatomate can be updated without lost alerts. */
    public const PREVIOUS_SECRET_GRACE_SECONDS = 86400;

    /** @var array<int, Organization>|null active organizations, loaded once per request/run */
    private ?array $active = null;

    public function __construct(
        private readonly Database $db,
        private readonly ?SecretBox $box,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /** @return list<array<string,mixed>> raw rows for the admin pages (encrypted columns removed) */
    public function listRows(): array
    {
        return array_map([self::class, 'publicRow'], $this->db->all('SELECT * FROM notify_organizations ORDER BY name, id'));
    }

    /** @return array<string,mixed>|null raw row without encrypted columns */
    public function findRow(int $id): ?array
    {
        $row = $this->db->one('SELECT * FROM notify_organizations WHERE id = ?', [$id]);
        return $row === null ? null : self::publicRow($row);
    }

    /** @return list<Organization> active organizations whose secrets could be decrypted */
    public function active(): array
    {
        if ($this->active === null) {
            $this->active = [];
            if ($this->box === null) {
                return [];
            }
            foreach ($this->db->all("SELECT * FROM notify_organizations WHERE status = 'active' ORDER BY id") as $row) {
                try {
                    $this->active[(int) $row['id']] = $this->hydrate($row);
                } catch (\RuntimeException $e) {
                    $this->logger->error('Notification organization secrets could not be decrypted', ['org' => $row['id'], 'detail' => $e->getMessage()]);
                }
            }
        }
        return array_values($this->active);
    }

    /** Constant-time lookup so response timing does not reveal which webhook ids exist. */
    public function byWebhookId(string $webhookId): ?Organization
    {
        $match = null;
        foreach ($this->active() as $org) {
            if (hash_equals($org->webhookId, $webhookId)) {
                $match = $org;
            }
        }
        return $match;
    }

    public function byKey(string $key): ?Organization
    {
        $this->active();
        return ctype_digit($key) ? ($this->active[(int) $key] ?? null) : null;
    }

    public function forget(): void
    {
        $this->active = null;
    }

    /**
     * @param array{name:string,whatomate_org_id:string,api_key:?string,preview:string,mask_phone_numbers:string,whatsapp_accounts:list<string>} $data
     * $webhookId/$webhookSecret keep an existing Whatomate webhook working when importing the
     * former notification service's organizations.json (and give tests known values).
     *
     * @return array{id:int,webhook_secret:string}
     */
    public function create(array $data, ?int $actorId, ?string $webhookId = null, ?string $webhookSecret = null): array
    {
        $box = $this->requireBox();
        if ($webhookId !== null && !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $webhookId)) {
            throw new \DomainException('webhook_id must be 16-128 letters, digits, "_" or "-".');
        }
        if ($webhookSecret !== null && strlen($webhookSecret) < 16) {
            throw new \DomainException('webhook_secret must be at least 16 characters.');
        }
        $secret = $webhookSecret ?? self::newSecret();
        $webhookId ??= self::newWebhookId();
        $now = utc_now();
        // The ciphertext is bound to the row id, so the row is inserted first and the secret set
        // in the same transaction; no other request can see the placeholder.
        $id = $this->db->transaction(function (Database $db) use ($data, $actorId, $now, $box, $secret, $webhookId): int {
            try {
                $id = $db->insert(
                    'INSERT INTO notify_organizations (name, whatomate_org_id, webhook_id, webhook_secret_enc, preview, mask_phone_numbers, whatsapp_accounts, status, created_by, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$data['name'], $data['whatomate_org_id'], $webhookId, 'pending', $data['preview'], $data['mask_phone_numbers'],
                        $data['whatsapp_accounts'] === [] ? null : json_encode($data['whatsapp_accounts'], JSON_UNESCAPED_UNICODE), 'active', $actorId, $now, $now]
                );
            } catch (PDOException $e) {
                if (Database::isDuplicateKey($e)) {
                    throw new \DomainException('This Whatomate organization is already configured.');
                }
                throw $e;
            }
            $db->run('UPDATE notify_organizations SET webhook_secret_enc = ? WHERE id = ?', [$box->encrypt($secret, self::context($id, 'webhook_secret')), $id]);
            if ($data['api_key'] !== null) {
                $db->run(
                    'UPDATE notify_organizations SET api_key_enc = ?, api_key_last4 = ? WHERE id = ?',
                    [$box->encrypt($data['api_key'], self::context($id, 'api_key')), substr($data['api_key'], -4), $id]
                );
            }
            return $id;
        });
        $this->forget();
        return ['id' => $id, 'webhook_secret' => $secret];
    }

    /** @param array{name:string,preview:string,mask_phone_numbers:string,whatsapp_accounts:list<string>} $data */
    public function updateSettings(int $id, array $data): void
    {
        $this->db->run(
            'UPDATE notify_organizations SET name = ?, preview = ?, mask_phone_numbers = ?, whatsapp_accounts = ?, updated_at = ? WHERE id = ?',
            [$data['name'], $data['preview'], $data['mask_phone_numbers'],
                $data['whatsapp_accounts'] === [] ? null : json_encode($data['whatsapp_accounts'], JSON_UNESCAPED_UNICODE), utc_now(), $id]
        );
        $this->forget();
    }

    public function setApiKey(int $id, string $apiKey): void
    {
        $this->db->run(
            'UPDATE notify_organizations SET api_key_enc = ?, api_key_last4 = ?, updated_at = ? WHERE id = ?',
            [$this->requireBox()->encrypt($apiKey, self::context($id, 'api_key')), substr($apiKey, -4), utc_now(), $id]
        );
        $this->forget();
    }

    /** New signing secret; the old one stays valid for 24 h (or is dropped immediately with $keepPrevious=false). */
    public function rotateSecret(int $id, bool $keepPrevious = true): string
    {
        $box = $this->requireBox();
        $row = $this->db->one('SELECT webhook_secret_enc FROM notify_organizations WHERE id = ?', [$id]) ?? throw new \DomainException('Organization not found.');
        $secret = self::newSecret();
        $previous = null;
        if ($keepPrevious) {
            try {
                $previous = $box->encrypt($box->decrypt((string) $row['webhook_secret_enc'], self::context($id, 'webhook_secret')), self::context($id, 'webhook_secret_prev'));
            } catch (\RuntimeException) {
                $previous = null;
            }
        }
        $this->db->run(
            'UPDATE notify_organizations SET webhook_secret_enc = ?, webhook_secret_prev_enc = ?, webhook_secret_prev_expires_at = ?, updated_at = ? WHERE id = ?',
            [$box->encrypt($secret, self::context($id, 'webhook_secret')), $previous, $previous === null ? null : $this->clock->now() + self::PREVIOUS_SECRET_GRACE_SECONDS, utc_now(), $id]
        );
        $this->forget();
        return $secret;
    }

    public function setStatus(int $id, string $status): void
    {
        $this->db->run('UPDATE notify_organizations SET status = ?, updated_at = ? WHERE id = ?', [$status === 'active' ? 'active' : 'inactive', utc_now(), $id]);
        $this->forget();
    }

    /** Decrypted organization for admin actions (connection check), including inactive ones. */
    public function load(int $id): ?Organization
    {
        $row = $this->db->one('SELECT * FROM notify_organizations WHERE id = ?', [$id]);
        return $row === null ? null : $this->hydrate($row);
    }

    public function touch(int $id, string $column, ?string $reason = null): void
    {
        if (!in_array($column, ['last_test_at', 'last_event_at', 'last_rejected_at'], true)) {
            throw new \InvalidArgumentException('Unknown webhook status column.');
        }
        if ($column === 'last_rejected_at') {
            $this->db->run('UPDATE notify_organizations SET last_rejected_at = ?, last_rejected_reason = ? WHERE id = ?', [$this->clock->now(), $reason, $id]);
            return;
        }
        $this->db->run("UPDATE notify_organizations SET {$column} = ? WHERE id = ?", [$this->clock->now(), $id]);
    }

    /**
     * Validate admin form input.
     *
     * @param array<string,string> $in
     * @return array{0: array<string,mixed>, 1: array<string,string>} [clean data, errors]
     */
    public static function validate(array $in, bool $creating): array
    {
        $errors = [];
        $name = trim($in['name'] ?? '');
        if ($name === '' || mb_strlen($name) > 60) {
            $errors['name'] = 'Enter a display name of up to 60 characters. It starts every alert title.';
        }
        $orgId = strtolower(trim($in['whatomate_org_id'] ?? ''));
        if ($creating && !Uuid::isValid($orgId)) {
            $errors['whatomate_org_id'] = 'Paste the organization ID from Whatomate (a UUID such as 3f2b…-…).';
        }
        $apiKey = trim($in['api_key'] ?? '');
        if ($apiKey !== '' && !preg_match('/^whm_[A-Za-z0-9]{32}$/', $apiKey)) {
            $errors['api_key'] = 'This does not look like a Whatomate API key (whm_ followed by 32 letters and digits).';
        }
        $preview = $in['preview'] ?? Organization::PREVIEW_ALLOW;
        if (!in_array($preview, [Organization::PREVIEW_ALLOW, Organization::PREVIEW_NEVER], true)) {
            $errors['preview'] = 'Choose whether alerts may show the sender and message text.';
        }
        $mask = $in['mask_phone_numbers'] ?? 'auto';
        if (!in_array($mask, ['auto', 'yes', 'no'], true)) {
            $errors['mask_phone_numbers'] = 'Choose a phone masking option.';
        }
        $accounts = [];
        foreach (preg_split('/[\r\n,]+/', (string) ($in['whatsapp_accounts'] ?? '')) ?: [] as $a) {
            $a = trim($a);
            if ($a !== '') {
                if (mb_strlen($a) > 100) {
                    $errors['whatsapp_accounts'] = 'Each WhatsApp account name can be at most 100 characters.';
                }
                $accounts[] = $a;
            }
        }
        return [[
            'name' => $name,
            'whatomate_org_id' => $orgId,
            'api_key' => $apiKey === '' ? null : $apiKey,
            'preview' => $preview,
            'mask_phone_numbers' => $mask,
            'whatsapp_accounts' => array_values(array_unique($accounts)),
        ], $errors];
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): Organization
    {
        $box = $this->requireBox();
        $id = (int) $row['id'];
        $secrets = [$box->decrypt((string) $row['webhook_secret_enc'], self::context($id, 'webhook_secret'))];
        if ($row['webhook_secret_prev_enc'] !== null && (int) $row['webhook_secret_prev_expires_at'] > $this->clock->now()) {
            try {
                $secrets[] = $box->decrypt((string) $row['webhook_secret_prev_enc'], self::context($id, 'webhook_secret_prev'));
            } catch (\RuntimeException) {
                // An unreadable previous secret only shortens the rotation window.
            }
        }
        $apiKey = $row['api_key_enc'] === null ? null : $box->decrypt((string) $row['api_key_enc'], self::context($id, 'api_key'));
        $accounts = $row['whatsapp_accounts'] === null ? [] : (json_decode((string) $row['whatsapp_accounts'], true) ?: []);

        return new Organization(
            id: $id,
            organizationId: strtolower((string) $row['whatomate_org_id']),
            displayName: (string) $row['name'],
            webhookId: (string) $row['webhook_id'],
            webhookSecrets: $secrets,
            whatomateApiKey: $apiKey,
            preview: (string) $row['preview'],
            maskPhoneNumbers: match ((string) $row['mask_phone_numbers']) { 'yes' => true, 'no' => false, default => null },
            whatsappAccounts: array_values(array_filter($accounts, 'is_string')),
            active: $row['status'] === 'active',
        );
    }

    private function requireBox(): SecretBox
    {
        return $this->box ?? throw new \DomainException('NOTIFY_ENCRYPTION_KEY is missing or invalid in .env, so organization secrets cannot be stored or read.');
    }

    /** @param array<string,mixed> $row */
    private static function publicRow(array $row): array
    {
        $row['has_api_key'] = $row['api_key_enc'] !== null;
        $row['rotation_until'] = $row['webhook_secret_prev_enc'] !== null ? (int) $row['webhook_secret_prev_expires_at'] : null;
        $row['whatsapp_accounts_list'] = $row['whatsapp_accounts'] === null ? [] : (json_decode((string) $row['whatsapp_accounts'], true) ?: []);
        unset($row['webhook_secret_enc'], $row['webhook_secret_prev_enc'], $row['api_key_enc']);
        return $row;
    }

    private static function context(int $id, string $field): string
    {
        return 'notify_org:' . $id . ':' . $field;
    }

    public static function newWebhookId(): string
    {
        return 'whk_' . rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }

    public static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }
}
