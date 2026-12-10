<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Config;

/**
 * Typed notification settings from NOTIFY_* variables in .env (documented in .env.example).
 *
 * Problems are collected instead of thrown: a missing notification setting disables the
 * notification endpoints (503 not_configured) and is listed on Notifications → Setup,
 * but never stops the inquiry pages from loading.
 */
final class NotifySettings
{
    public const DEFAULT_EXPO_PUSH_URL = 'https://exp.host/--/api/v2/push/send';
    public const DEFAULT_EXPO_RECEIPTS_URL = 'https://exp.host/--/api/v2/push/getReceipts';

    /** @var list<string> */
    public array $problems = [];

    public string $whatomateUrl = '';
    public bool $whatomateTlsVerify = true;
    public int $whatomateTimeoutSeconds = 5;
    public ?string $encryptionKey = null;
    /** @var list<string> */
    public array $expoAllowedProjectIds = [];
    /** @var list<string> */
    public array $allowedAppEnvironments = ['development', 'preview', 'production'];
    public ?string $expoAccessToken = null;
    public string $expoPushUrl = self::DEFAULT_EXPO_PUSH_URL;
    public string $expoReceiptsUrl = self::DEFAULT_EXPO_RECEIPTS_URL;
    public int $expoTimeoutSeconds = 15;
    /** Must match the app's config.androidChannelId (new id whenever the alert sound changes). */
    public string $androidChannelId = 'messages_v2';
    public string $categoryId = 'chat_message';
    public int $pushTtlSeconds = 3600;
    public bool $retryUncertain = true;
    public int $alertMaxAgeSeconds = 1800;
    public bool $sendImmediately = true;
    public int $batchSize = 100;
    public int $leaseSeconds = 60;
    public int $maxAttempts = 6;
    public int $backoffBaseSeconds = 5;
    public int $backoffMaxSeconds = 300;
    public int $cronMaxSeconds = 50;
    public int $receiptCheckDelaySeconds = 900;
    public int $receiptGiveUpHours = 24;
    public int $retentionDays = 14;
    public int $previewRetentionSeconds = 7200;
    public int $directoryCacheTtlSeconds = 30;
    public int $webhookMaxBodyBytes = 262144;
    public int $deviceRequestsPerMinute = 30;
    /** @var list<string> */
    public array $testPushInstallations = [];
    public bool $logInfo = true;

    public static function fromConfig(Config $config): self
    {
        /** @var array<string,string> $raw */
        $raw = (array) $config->get('notify', []);
        $s = new self();
        $get = static fn (string $k, ?string $d = null): ?string => (isset($raw[$k]) && trim($raw[$k]) !== '') ? trim($raw[$k]) : $d;
        $int = static function (string $k, int $d, int $min, int $max) use ($get): int {
            $v = $get($k);
            return $v === null || !preg_match('/^-?\d+$/', $v) ? $d : max($min, min($max, (int) $v));
        };
        $bool = static fn (string $k, bool $d): bool => ($v = $get($k)) === null ? $d : filter_var($v, FILTER_VALIDATE_BOOLEAN);
        $list = static fn (string $k): array => array_values(array_filter(array_map('trim', explode(',', (string) $get($k, ''))), static fn (string $x): bool => $x !== ''));
        $production = $config->get('env') === 'production';

        $url = rtrim((string) $get('WHATOMATE_URL', ''), '/');
        if ($url === '') {
            $s->problems[] = 'NOTIFY_WHATOMATE_URL is not set (the Whatomate address, e.g. https://whatsapp.atlantichealthline.com).';
        } elseif (!self::isHttpUrl($url)) {
            $s->problems[] = 'NOTIFY_WHATOMATE_URL must be an absolute http(s) address.';
            $url = '';
        } elseif ($production && !str_starts_with($url, 'https://')) {
            $s->problems[] = 'NOTIFY_WHATOMATE_URL must use https:// in production.';
        }
        $s->whatomateUrl = $url;
        $s->whatomateTlsVerify = $bool('WHATOMATE_TLS_VERIFY', true);
        $s->whatomateTimeoutSeconds = $int('WHATOMATE_TIMEOUT_SECONDS', 5, 1, 30);

        $key = $get('ENCRYPTION_KEY');
        if ($key === null) {
            $s->problems[] = 'NOTIFY_ENCRYPTION_KEY is not set (generate one with: php bin/notifications.php key:generate).';
        } else {
            $decoded = base64_decode($key, true);
            if ($decoded === false || strlen($decoded) !== 32) {
                $s->problems[] = 'NOTIFY_ENCRYPTION_KEY must be 32 random bytes, base64-encoded (php bin/notifications.php key:generate).';
            } else {
                $s->encryptionKey = $decoded;
            }
        }

        $s->expoAllowedProjectIds = $list('EXPO_ALLOWED_PROJECT_IDS');
        if ($production && $s->expoAllowedProjectIds === []) {
            $s->problems[] = 'NOTIFY_EXPO_ALLOWED_PROJECT_IDS must list the app\'s EAS project ID in production.';
        }
        $s->allowedAppEnvironments = $list('EXPO_ALLOWED_APP_ENVIRONMENTS') ?: ['development', 'preview', 'production'];
        $s->expoAccessToken = $get('EXPO_ACCESS_TOKEN');
        $s->expoPushUrl = (string) $get('EXPO_PUSH_URL', self::DEFAULT_EXPO_PUSH_URL);
        $s->expoReceiptsUrl = (string) $get('EXPO_RECEIPTS_URL', self::DEFAULT_EXPO_RECEIPTS_URL);
        $s->expoTimeoutSeconds = $int('EXPO_TIMEOUT_SECONDS', 15, 2, 60);

        $s->androidChannelId = (string) $get('PUSH_ANDROID_CHANNEL_ID', 'messages_v2');
        $s->categoryId = (string) $get('PUSH_CATEGORY_ID', 'chat_message');
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $s->androidChannelId) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $s->categoryId)) {
            $s->problems[] = 'NOTIFY_PUSH_ANDROID_CHANNEL_ID and NOTIFY_PUSH_CATEGORY_ID may only contain letters, digits and underscores.';
            $s->androidChannelId = 'messages_v2';
            $s->categoryId = 'chat_message';
        }
        $s->pushTtlSeconds = $int('PUSH_TTL_SECONDS', 3600, 0, 2419200);
        $s->retryUncertain = $bool('PUSH_RETRY_UNCERTAIN', true);
        $s->alertMaxAgeSeconds = $int('ALERT_MAX_AGE_SECONDS', 1800, 60, 86400);
        $s->sendImmediately = $bool('SEND_IMMEDIATELY', true);
        $s->batchSize = $int('BATCH_SIZE', 100, 1, 100);
        $s->leaseSeconds = $int('LEASE_SECONDS', 60, 10, 3600);
        $s->maxAttempts = $int('MAX_ATTEMPTS', 6, 1, 50);
        $s->backoffBaseSeconds = $int('BACKOFF_BASE_SECONDS', 5, 1, 3600);
        $s->backoffMaxSeconds = $int('BACKOFF_MAX_SECONDS', 300, 1, 86400);
        $s->cronMaxSeconds = $int('CRON_MAX_SECONDS', 50, 5, 3600);
        $s->receiptCheckDelaySeconds = $int('RECEIPT_CHECK_DELAY_SECONDS', 900, 0, 86400);
        $s->receiptGiveUpHours = $int('RECEIPT_GIVE_UP_HOURS', 24, 1, 48);
        $s->retentionDays = $int('RETENTION_DAYS', 14, 1, 3650);
        $s->previewRetentionSeconds = $int('PREVIEW_RETENTION_SECONDS', 7200, 60, 604800);
        $s->directoryCacheTtlSeconds = $int('DIRECTORY_CACHE_TTL_SECONDS', 30, 0, 600);
        $s->webhookMaxBodyBytes = $int('WEBHOOK_MAX_BODY_BYTES', 262144, 1024, 10485760);
        $s->deviceRequestsPerMinute = $int('DEVICE_REQUESTS_PER_MINUTE', 30, 1, 10000);
        $s->testPushInstallations = array_map('strtolower', $list('TEST_PUSH_ALLOWED_INSTALLATIONS'));
        $s->logInfo = $bool('LOG_INFO', true);

        return $s;
    }

    public function isConfigured(): bool
    {
        return $this->problems === [];
    }

    public function isProjectAllowed(string $projectId): bool
    {
        return $this->expoAllowedProjectIds === [] || in_array($projectId, $this->expoAllowedProjectIds, true);
    }

    private static function isHttpUrl(string $url): bool
    {
        $p = parse_url($url);
        return is_array($p) && isset($p['scheme'], $p['host']) && in_array(strtolower($p['scheme']), ['http', 'https'], true);
    }
}
