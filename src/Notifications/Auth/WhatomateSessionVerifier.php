<?php

declare(strict_types=1);

namespace App\Notifications\Auth;

use App\Http\Request;
use App\Notifications\Api\ApiError;
use App\Notifications\Net\HttpClient;
use App\Notifications\Net\TransportException;
use App\Notifications\Support\Uuid;
use App\Support\Logger;

/**
 * Proves who is calling by asking Whatomate.
 *
 * Staff sign in to the mobile app with their Whatomate email and password; Whatomate keeps the
 * session in its HttpOnly whm_access cookie. This application runs on another domain
 * (order.atlantichealthline.com), so the phone sends that session value as
 * "Authorization: Bearer <whm_access>" over HTTPS. It is forwarded only to NOTIFY_WHATOMATE_URL/api/me,
 * as the whm_access cookie, with redirects disabled. It is never stored or logged here.
 * Whatomate validates it and returns the user; the user id is never taken from the phone.
 */
final class WhatomateSessionVerifier implements SessionVerifier
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $whatomateUrl,
        private readonly bool $verifyTls,
        private readonly int $timeoutSeconds,
        private readonly Logger $logger,
    ) {
    }

    public static function token(Request $request): ?string
    {
        $header = (string) $request->header('Authorization');
        if (!preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m)) {
            return null;
        }
        return $m[1];
    }

    public function hasCredentials(Request $request): bool
    {
        return self::token($request) !== null;
    }

    public function verify(Request $request): VerifiedUser
    {
        $access = self::token($request);
        if ($access === null) {
            throw new ApiError(401, 'session_required', 'Sign in to Atlantic Chat again.');
        }
        if (strlen($access) > 4096 || !preg_match('/^[A-Za-z0-9._-]+$/', $access)) {
            throw new ApiError(401, 'session_invalid', 'Sign in to Atlantic Chat again.');
        }

        try {
            $response = $this->http->request('GET', $this->whatomateUrl . '/api/me', [
                'Accept' => 'application/json',
                'Cookie' => 'whm_access=' . $access,
            ], null, $this->timeoutSeconds, $this->verifyTls);
        } catch (TransportException $e) {
            $this->logger->warning('Whatomate session check failed', ['detail' => $e->getMessage()]);
            throw new ApiError(503, 'whatomate_unavailable', 'Whatomate could not be reached. Try again shortly.');
        }

        if ($response->status === 401 || $response->status === 403) {
            throw new ApiError(401, 'session_invalid', 'Your Whatomate session has expired.');
        }
        if (!$response->isSuccess()) {
            $this->logger->warning('Unexpected Whatomate /api/me status', ['status' => $response->status]);
            throw new ApiError(503, 'whatomate_unavailable', 'Whatomate returned an unexpected response.');
        }

        $json = $response->json();
        $data = is_array($json['data'] ?? null) ? $json['data'] : null;
        $userId = is_array($data) && is_string($data['id'] ?? null) ? strtolower($data['id']) : '';
        $orgId = is_array($data) && is_string($data['organization_id'] ?? null) ? strtolower($data['organization_id']) : '';
        if (!Uuid::isValid($userId)) {
            throw new ApiError(503, 'whatomate_unavailable', 'Whatomate returned an unexpected user payload.');
        }
        if (isset($data['is_active']) && $data['is_active'] === false) {
            throw new ApiError(401, 'account_disabled', 'This Whatomate account is disabled.');
        }
        $name = is_string($data['full_name'] ?? null) ? $data['full_name'] : (is_string($data['name'] ?? null) ? $data['name'] : null);
        $email = is_string($data['email'] ?? null) ? $data['email'] : null;

        return new VerifiedUser(
            $userId,
            Uuid::isValid($orgId) ? $orgId : '',
            $name === null ? null : mb_substr(trim($name), 0, 190),
            $email === null ? null : mb_substr(trim($email), 0, 190),
        );
    }
}
