<?php

declare(strict_types=1);

namespace App\Notifications\Devices;

use App\Notifications\Api\ApiError;
use App\Notifications\Auth\VerifiedUser;
use App\Notifications\NotifySettings;
use App\Notifications\Queue\DeliveryRepository;
use App\Notifications\Support\Clock;
use App\Support\Logger;

/**
 * Registration rules:
 *  - the user id always comes from the Whatomate-verified session, never from the request body;
 *  - organizations are never accepted from the phone; eligibility is resolved server-side at dispatch;
 *  - one row per installation; re-registering with another user rebinds the installation (shared phone);
 *  - a push token can be active on only one installation (reinstall / token moved);
 *  - every registration issues a fresh device secret so a phone can unregister after its session expired.
 */
final class DeviceService
{
    public const TOKEN_PATTERN = '/^(ExponentPushToken|ExpoPushToken)\[[A-Za-z0-9_\-]{10,200}\]$/';

    public function __construct(
        private readonly DeviceRepository $devices,
        private readonly DeliveryRepository $deliveries,
        private readonly NotifySettings $settings,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param array<mixed> $input
     * @return array<string, mixed>
     */
    public function register(VerifiedUser $user, array $input): array
    {
        $installationId = self::installationId($input['installation_id'] ?? null);
        $token = is_string($input['expo_push_token'] ?? null) ? trim($input['expo_push_token']) : '';
        if (!preg_match(self::TOKEN_PATTERN, $token)) {
            throw new ApiError(422, 'invalid_push_token', 'expo_push_token must be an Expo push token.');
        }
        $platform = $input['platform'] ?? null;
        if (!in_array($platform, ['android', 'ios'], true)) {
            throw new ApiError(422, 'invalid_platform', 'platform must be android or ios.');
        }
        $projectId = is_string($input['expo_project_id'] ?? null) ? trim($input['expo_project_id']) : '';
        if ($projectId === '' || strlen($projectId) > 64 || !$this->settings->isProjectAllowed($projectId)) {
            throw new ApiError(422, 'project_not_allowed', 'This app build is not linked to the configured Expo project.');
        }
        $environment = $input['app_environment'] ?? null;
        if (!is_string($environment) || !in_array($environment, $this->settings->allowedAppEnvironments, true)) {
            throw new ApiError(422, 'invalid_app_environment', 'app_environment is not allowed on this server.');
        }
        $preview = $input['preview_enabled'] ?? true;
        if (!is_bool($preview)) {
            throw new ApiError(422, 'invalid_preview_enabled', 'preview_enabled must be a boolean.');
        }

        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();
        $result = $this->devices->register([
            'installation_id' => $installationId,
            'user_id' => $user->userId,
            'user_name' => $user->name,
            'user_email' => $user->email,
            'platform' => $platform,
            'expo_push_token' => $token,
            'expo_project_id' => $projectId,
            'app_environment' => $environment,
            'app_version' => self::optionalString($input['app_version'] ?? null, 64),
            'device_label' => self::optionalString($input['device_label'] ?? null, 120),
            'preview_enabled' => $preview,
        ], self::hashSecret($secret), $now);

        $rebound = $result['previous_user_id'] !== null && $result['previous_user_id'] !== $user->userId;
        $this->logger->info('Notification device registered', [
            'installation_id' => $installationId,
            'user_id' => $user->userId,
            'platform' => $platform,
            'app_environment' => $environment,
            'rebound' => $rebound ? 'yes' : 'no',
            'tok_fp' => Logger::fingerprint($token),
        ]);

        return [
            'installation_id' => $installationId,
            'registered' => true,
            'active' => true,
            'user_id' => $user->userId,
            'platform' => $platform,
            'preview_enabled' => $preview,
            'device_secret' => $secret,
            'rebound_from_previous_user' => $rebound,
            'registered_at' => $now,
        ];
    }

    /** Authenticated by the Whatomate session (must own the installation) or the device secret. */
    public function unregister(string $installationId, ?VerifiedUser $user, ?string $deviceSecret, string $reason = 'logout'): array
    {
        $installationId = self::installationId($installationId);
        $row = $this->devices->findByInstallation($installationId);
        if ($row === null) {
            return ['installation_id' => $installationId, 'registered' => false, 'active' => false];
        }
        $ownsBySession = $user !== null && $user->userId === (string) $row['whatomate_user_id'];
        $ownsBySecret = $deviceSecret !== null && $deviceSecret !== '' && hash_equals((string) $row['device_secret_hash'], self::hashSecret($deviceSecret));
        if (!$ownsBySession && !$ownsBySecret) {
            throw new ApiError(403, 'not_device_owner', 'This installation is not registered to you.');
        }
        $this->devices->deactivate((int) $row['id'], $reason, $this->clock->now());
        $this->logger->info('Notification device unregistered', ['installation_id' => $installationId, 'by' => $ownsBySession ? 'session' : 'device_secret']);

        return ['installation_id' => $installationId, 'registered' => true, 'active' => false];
    }

    /** @return array<string, mixed> */
    public function status(string $installationId, VerifiedUser $user): array
    {
        $installationId = self::installationId($installationId);
        $row = $this->devices->findByInstallation($installationId);
        if ($row === null) {
            return ['installation_id' => $installationId, 'registered' => false, 'active' => false, 'bound_to_you' => false];
        }
        if ((string) $row['whatomate_user_id'] !== $user->userId) {
            // Do not disclose another user's registration details.
            return ['installation_id' => $installationId, 'registered' => true, 'active' => false, 'bound_to_you' => false];
        }
        $last = $this->deliveries->latestForDevice((int) $row['id']);

        return [
            'installation_id' => $installationId,
            'registered' => true,
            'active' => (int) $row['active'] === 1,
            'bound_to_you' => true,
            'platform' => (string) $row['platform'],
            'app_environment' => (string) $row['app_environment'],
            'preview_enabled' => (int) $row['preview_enabled'] === 1,
            'deactivated_reason' => $row['deactivated_reason'],
            'last_registered_at' => (int) $row['last_registered_at'],
            'last_delivery' => $last === null ? null : [
                'state' => (string) $last['state'],
                'error_code' => $last['error_code'],
                'at' => (int) ($last['sent_at'] ?? $last['updated_at']),
            ],
        ];
    }

    public static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public static function installationId(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9-]{16,64}$/', $value)) {
            throw new ApiError(422, 'invalid_installation_id', 'installation_id must be 16-64 letters, digits or dashes.');
        }
        return strtolower($value);
    }

    private static function optionalString(mixed $value, int $max): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', trim($value)) ?? '', 0, $max);
    }
}
