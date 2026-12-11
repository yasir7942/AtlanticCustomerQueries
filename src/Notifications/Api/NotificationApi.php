<?php

declare(strict_types=1);

namespace App\Notifications\Api;

use App\Http\Request;
use App\Http\Response;
use App\Notifications\Devices\DeviceService;
use App\Notifications\NotificationServices;
use App\Notifications\Queue\DeliveryRepository;
use App\Notifications\Support\Uuid;
use App\Notifications\Webhook\IncomingMessage;
use App\Notifications\Webhook\SignatureVerifier;
use App\Notifications\Worker\Runner;

/**
 * JSON API used by the Atlantic Chat mobile app and by Whatomate, under /api/notifications:
 *
 *   GET    /api/notifications/v1/health                            public; counts only, never configuration
 *   POST   /api/notifications/v1/devices                           register this phone   (Whatomate session)
 *   GET    /api/notifications/v1/devices/{installation_id}         registration status   (Whatomate session)
 *   DELETE /api/notifications/v1/devices/{installation_id}         unregister            (session or X-Device-Secret)
 *   GET    /api/notifications/v1/devices/{installation_id}/unread  this phone's unread counts per chat (?organization_id=)
 *   POST   /api/notifications/v1/devices/{installation_id}/read    chat opened on this phone {organization_id, contact_id}
 *   POST   /api/notifications/v1/devices/{installation_id}/read-all  mark all chats read on this phone
 *   POST   /api/notifications/v1/webhooks/whatomate/{webhook_id}   Whatomate webhook     (HMAC signature)
 *
 * The phone proves who it is with its Whatomate session ("Authorization: Bearer <whm_access>"),
 * which is checked against Whatomate. This application's own login (Developer/Director/User)
 * is not used by phones.
 */
final class NotificationApi
{
    public const PREFIX = '/api/notifications';

    public function __construct(private readonly NotificationServices $services)
    {
    }

    public function handle(Request $request): Response
    {
        $path = substr($request->path, strlen(self::PREFIX)) ?: '/';
        try {
            if ($path === '/v1/health') {
                return $this->only($request, 'GET') ?? $this->health();
            }
            if (!$this->services->settings->isConfigured()) {
                throw new ApiError(503, 'not_configured', 'Mobile notifications are not configured on this server yet.');
            }
            if ($path === '/v1/devices') {
                return $this->only($request, 'POST') ?? $this->register($request);
            }
            if (preg_match('#^/v1/devices/([^/]+)$#', $path, $m)) {
                return match ($request->method) {
                    'GET' => $this->status($request, rawurldecode($m[1])),
                    'DELETE' => $this->unregister($request, rawurldecode($m[1])),
                    default => self::error(new ApiError(405, 'method_not_allowed', 'Use GET or DELETE.', ['Allow' => 'GET, DELETE'])),
                };
            }
            if (preg_match('#^/v1/devices/([^/]+)/(unread|read|read-all)$#', $path, $m)) {
                return $this->only($request, $m[2] === 'unread' ? 'GET' : 'POST') ?? $this->mobileUnread($request, rawurldecode($m[1]), $m[2]);
            }
            if (preg_match('#^/v1/webhooks/whatomate/([A-Za-z0-9_-]{1,128})$#', $path, $m)) {
                return $this->only($request, 'POST') ?? $this->webhook($request, $m[1]);
            }
            throw new ApiError(404, 'not_found', 'Unknown notification endpoint.');
        } catch (ApiError $e) {
            return self::error($e);
        }
    }

    private function only(Request $request, string $method): ?Response
    {
        return $request->method === $method || ($method === 'GET' && $request->method === 'HEAD')
            ? null
            : self::error(new ApiError(405, 'method_not_allowed', 'Use ' . $method . '.', ['Allow' => $method]));
    }

    private function health(): Response
    {
        $s = $this->services;
        if (!$s->settings->isConfigured()) {
            return Response::json(['status' => 'not_configured', 'service' => 'atlantic-notifications'], 503);
        }
        try {
            $now = $s->clock()->now();
            $backlog = $s->deliveries()->backlogSeconds($now);
            $pendingEvents = (int) $s->db->value("SELECT COUNT(*) FROM notify_events WHERE state = 'pending'");
            $waiting = (int) $s->db->value("SELECT COUNT(*) FROM notify_deliveries WHERE state IN ('queued', 'retry')");
            $issues = count($s->providerIssues()->open());
            $cron = $s->runtime()->get(Runner::LAST_CRON);
        } catch (\Throwable) {
            return Response::json(['status' => 'error', 'service' => 'atlantic-notifications', 'database' => 'unavailable'], 503);
        }
        $cronAge = $cron === null ? null : max(0, $now - $cron['updated_at']);
        $healthy = $backlog < 300 && $cronAge !== null && $cronAge < 300;

        return Response::json([
            'status' => $healthy ? 'ok' : 'degraded',
            'service' => 'atlantic-notifications',
            'database' => 'ok',
            'cron_last_run_seconds_ago' => $cronAge,
            'queue' => ['events_pending' => $pendingEvents, 'deliveries_waiting' => $waiting, 'oldest_due_seconds' => $backlog],
            'push_credentials' => $issues === 0 ? 'ok' : 'attention_required',
        ], $healthy ? 200 : 503);
    }

    private function register(Request $request): Response
    {
        $this->throttle($request);
        $user = $this->services->sessionVerifier()->verify($request);
        return Response::json($this->services->deviceService()->register($user, $this->jsonBody($request)));
    }

    /**
     * Per-phone unread state, independent of Whatomate's web read state. The phone must be
     * registered to the Whatomate user making the request.
     */
    private function mobileUnread(Request $request, string $installationId, string $action): Response
    {
        $installationId = DeviceService::installationId($installationId);
        // Phones poll this; staff phones on one office network share an IP, so the limit is per
        // installation, with a much larger cap per IP against abuse.
        $limit = $this->services->settings->deviceRequestsPerMinute;
        $ip = $request->ip((array) $this->services->config->get('trusted_proxies', []));
        $limiter = $this->services->rateLimiter();
        foreach ([['notify-unread-ip|' . $ip, $limit * 10], ['notify-unread|' . $installationId, max(20, $limit)]] as [$bucket, $max]) {
            $hit = $limiter->hit($bucket, $max, 60);
            if (!$hit['allowed']) {
                throw new ApiError(429, 'rate_limited', 'Too many requests. Try again shortly.', ['Retry-After' => (string) $hit['retry_after']]);
            }
        }
        $user = $this->services->sessionVerifier()->verify($request);
        $device = $this->services->devices()->findByInstallation($installationId);
        if ($device === null || (string) $device['whatomate_user_id'] !== $user->userId) {
            throw new ApiError(403, 'not_device_owner', 'This installation is not registered to you.');
        }
        $reads = $this->services->mobileReads();
        $now = $this->services->clock()->now();
        if ($action === 'read-all') {
            $reads->markAllRead($installationId, $now);
            return Response::json(['ok' => true]);
        }
        $body = $action === 'read' ? $this->jsonBody($request) : [];
        $orgId = strtolower($action === 'read' ? (string) ($body['organization_id'] ?? '') : $request->query('organization_id'));
        if (!Uuid::isValid($orgId)) {
            throw new ApiError(422, 'invalid_organization_id', 'organization_id must be a UUID.');
        }
        if ($action === 'unread') {
            // Organizations without a working webhook have no events: the app must not show them as all read.
            if (!$reads->isTracked($orgId)) {
                return Response::json(['organization_id' => $orgId, 'tracked' => false, 'counts' => (object) [], 'total' => 0]);
            }
            $counts = $reads->counts($installationId, $orgId, (int) $device['created_at']);
            return Response::json(['organization_id' => $orgId, 'tracked' => true, 'counts' => (object) $counts, 'total' => array_sum($counts)]);
        }
        $contactId = strtolower((string) ($body['contact_id'] ?? ''));
        if (!Uuid::isValid($contactId)) {
            throw new ApiError(422, 'invalid_contact_id', 'contact_id must be a UUID.');
        }
        // Timestamp (Whatomate's clock) of the newest message the phone showed; optional.
        $seenAt = null;
        if (isset($body['seen_at'])) {
            $ts = is_string($body['seen_at']) ? strtotime($body['seen_at']) : false;
            if ($ts === false) {
                throw new ApiError(422, 'invalid_seen_at', 'seen_at must be an ISO 8601 date-time.');
            }
            $seenAt = $ts;
        }
        $reads->markContactRead($installationId, $orgId, $contactId, $seenAt, $now);
        return Response::json(['ok' => true]);
    }

    private function status(Request $request, string $installationId): Response
    {
        $this->throttle($request);
        $user = $this->services->sessionVerifier()->verify($request);
        return Response::json($this->services->deviceService()->status($installationId, $user));
    }

    /**
     * Logout path. Works with a live Whatomate session or, when the session has already
     * expired, with the device secret issued at registration (X-Device-Secret).
     */
    private function unregister(Request $request, string $installationId): Response
    {
        $this->throttle($request);
        $secret = $request->header('X-Device-Secret');
        $verifier = $this->services->sessionVerifier();
        $user = null;
        if ($verifier->hasCredentials($request)) {
            try {
                $user = $verifier->verify($request);
            } catch (ApiError $e) {
                if ($secret === null) {
                    throw $e;
                }
            }
        }
        if ($user === null && $secret === null) {
            throw new ApiError(401, 'session_required', 'Sign in or provide the device secret.');
        }
        return Response::json($this->services->deviceService()->unregister($installationId, $user, $secret));
    }

    /**
     * One URL per organization. The webhook id selects the organization and its signing secret;
     * the payload itself carries no organization id. The HMAC is checked over the exact raw body
     * before parsing. Only "message.incoming" creates alerts. Verified events are stored durably
     * (deduplicated on organization + account + message id) before the 2xx is returned, then sent
     * right after the response (and by the cron job if that does not finish).
     */
    private function webhook(Request $request, string $webhookId): Response
    {
        $s = $this->services;
        $org = $s->organizations()->byWebhookId($webhookId);
        if ($org === null) {
            $s->logger->warning('Notification webhook for unknown id rejected');
            throw new ApiError(404, 'unknown_webhook');
        }
        $max = $s->settings->webhookMaxBodyBytes;
        if ((int) $request->header('Content-Length') > $max) {
            $s->organizations()->touch($org->id, 'last_rejected_at', 'too_large');
            throw new ApiError(413, 'payload_too_large');
        }
        $raw = $request->body($max);
        if ($raw === null) {
            $s->organizations()->touch($org->id, 'last_rejected_at', 'too_large');
            throw new ApiError(413, 'payload_too_large');
        }
        if (!SignatureVerifier::verify($raw, $request->header('X-Webhook-Signature'), $org->webhookSecrets)) {
            $s->organizations()->touch($org->id, 'last_rejected_at', 'invalid_signature');
            $s->logger->warning('Notification webhook signature rejected', ['org' => $org->key()]);
            throw new ApiError(401, 'invalid_signature');
        }

        $payload = json_decode($raw, true, 64);
        if (!is_array($payload) || !is_string($payload['event'] ?? null)) {
            throw new ApiError(400, 'invalid_payload');
        }
        $event = $payload['event'];
        // Watomate Report: keep a copy of verified message events for analytics. Never throws and
        // never changes the response or the alert flow below.
        (new \App\WatomateReport\ReportServices($s))->recorder()->record($org, $event, $payload);
        if ($event === 'test') {
            $s->organizations()->touch($org->id, 'last_test_at');
            $s->logger->info('Notification webhook test received', ['org' => $org->key()]);
            return Response::json(['status' => 'ok', 'event' => 'test', 'organization' => $org->displayName]);
        }
        if ($event !== 'message.incoming') {
            return Response::json(['status' => 'ignored', 'event' => mb_substr($event, 0, 64)]);
        }

        try {
            $message = IncomingMessage::fromPayload($payload);
        } catch (\InvalidArgumentException $e) {
            $s->logger->warning('Notification webhook payload rejected', ['org' => $org->key(), 'detail' => $e->getMessage()]);
            throw new ApiError(422, 'invalid_message_payload', $e->getMessage());
        }
        if (!$org->acceptsAccount($message->whatsappAccount)) {
            $s->logger->warning('Notification webhook for a WhatsApp account that is not listed was ignored', ['org' => $org->key()]);
            return Response::json(['status' => 'ignored', 'reason' => 'account_not_configured']);
        }

        $now = $s->clock()->now();
        $id = $s->events()->enqueue($org, $message, $now);
        $s->organizations()->touch($org->id, 'last_event_at');
        if ($id === null) {
            $s->logger->info('Duplicate notification webhook ignored', ['org' => $org->key(), 'message_id' => $message->messageId]);
            return Response::json(['status' => 'duplicate']);
        }
        $s->logger->info('Notification webhook queued', ['org' => $org->key(), 'message_id' => $message->messageId, 'queue_id' => $id]);

        $response = Response::json(['status' => 'queued'], 202);
        if ($s->settings->sendImmediately) {
            $response->after = static function () use ($s): void {
                if (PHP_SAPI !== 'cli') {
                    @set_time_limit(60); // web request only: never cap a CLI process (cron, test runner)
                }
                $s->runner()->runOnce(false);
            };
        }
        return $response;
    }

    private function throttle(Request $request): void
    {
        $limit = $this->services->settings->deviceRequestsPerMinute;
        $ip = $request->ip((array) $this->services->config->get('trusted_proxies', []));
        $hit = $this->services->rateLimiter()->hit('notify-device|' . $ip, $limit, 60);
        if (!$hit['allowed']) {
            throw new ApiError(429, 'rate_limited', 'Too many requests. Try again shortly.', ['Retry-After' => (string) $hit['retry_after']]);
        }
    }

    /** @return array<mixed> */
    private function jsonBody(Request $request): array
    {
        $raw = $request->body(16384);
        if ($raw === null) {
            throw new ApiError(413, 'payload_too_large');
        }
        $data = json_decode($raw === '' ? '{}' : $raw, true, 16);
        if (!is_array($data)) {
            throw new ApiError(400, 'invalid_json', 'Send a JSON object.');
        }
        return $data;
    }

    public static function error(ApiError $e): Response
    {
        return Response::json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->status, $e->headers);
    }

    /** Delivery states counted as "sent" on the admin pages. */
    public const SENT_STATES = [DeliveryRepository::ACCEPTED_EXPO, DeliveryRepository::ACCEPTED_PLATFORM];

    /** Installation id format, shared with the admin pages. */
    public static function validInstallationId(string $id): bool
    {
        try {
            DeviceService::installationId($id);
            return true;
        } catch (ApiError) {
            return false;
        }
    }
}
