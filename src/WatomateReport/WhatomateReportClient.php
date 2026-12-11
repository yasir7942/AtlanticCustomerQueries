<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Notifications\Net\HttpClient;
use App\Notifications\Net\TransportException;
use App\Notifications\Organizations\Organization;

/**
 * Read-only Whatomate API calls used by the Watomate Report, with the organization's existing API key
 * (saved encrypted on Mobile App Notification → Organizations). Verified against the Whatomate source:
 *
 *   GET  /api/campaigns?page=&limit=            data.campaigns[], data.total (newest first, max 100 per page)
 *   GET  /api/campaigns/{id}/recipients         data.recipients[] (all at once; phone masked if the org masks numbers)
 *   GET  /api/contacts?page=&limit=             data.contacts[] (most recent last_message_at first)
 *   GET  /api/contacts/{id}/messages?before_id= data.messages[], data.has_more (cursor mode)
 *   GET  /api/webhooks                          data.webhooks[] (to check this app's webhook is registered)
 *   POST /api/webhooks/{id}/test                Whatomate sends a signed "test" event to that webhook
 *
 * Message history is ALWAYS read in cursor mode (before_id): Whatomate's page mode marks the chat as
 * read for the agents, which the report must never do. A random, non-existent before_id returns the
 * newest messages without that side effect.
 */
final class WhatomateReportClient
{
    public const PAGE_SIZE = 100;
    /** Never matches a real message, so Whatomate returns the newest page in cursor mode. */
    public const NEWEST_CURSOR = '00000000-0000-0000-0000-000000000000';

    public int $calls = 0;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $baseUrl,
        private readonly bool $verifyTls,
        private readonly int $timeoutSeconds,
    ) {
    }

    /** @return array{items: list<array<mixed>>, total: int} */
    public function campaigns(Organization $org, int $page): array
    {
        $data = $this->get($org, sprintf('/api/campaigns?page=%d&limit=%d', $page, self::PAGE_SIZE));
        return ['items' => self::listOf($data, 'campaigns', '/api/campaigns'), 'total' => is_int($data['total'] ?? null) ? $data['total'] : 0];
    }

    /** @return list<array<mixed>> */
    public function recipients(Organization $org, string $campaignId): array
    {
        $data = $this->get($org, '/api/campaigns/' . rawurlencode($campaignId) . '/recipients', max(30, $this->timeoutSeconds));
        return self::listOf($data, 'recipients', '/api/campaigns/{id}/recipients');
    }

    /** @return array{items: list<array<mixed>>, total: int} */
    public function contacts(Organization $org, int $page): array
    {
        $data = $this->get($org, sprintf('/api/contacts?page=%d&limit=%d', $page, self::PAGE_SIZE));
        return ['items' => self::listOf($data, 'contacts', '/api/contacts'), 'total' => is_int($data['total'] ?? null) ? $data['total'] : 0];
    }

    /**
     * Up to 100 messages older than $beforeId (newest page when null), oldest first.
     *
     * @return array{items: list<array<mixed>>, has_more: bool}
     */
    public function messages(Organization $org, string $contactId, ?string $beforeId): array
    {
        $path = sprintf('/api/contacts/%s/messages?limit=%d&before_id=%s', rawurlencode($contactId), self::PAGE_SIZE, rawurlencode($beforeId ?? self::NEWEST_CURSOR));
        $data = $this->get($org, $path);
        return ['items' => self::listOf($data, 'messages', '/api/contacts/{id}/messages'), 'has_more' => ($data['has_more'] ?? false) === true];
    }

    /** @return list<array<mixed>> */
    public function webhooks(Organization $org): array
    {
        return self::listOf($this->get($org, '/api/webhooks'), 'webhooks', '/api/webhooks');
    }

    public function testWebhook(Organization $org, string $webhookUuid): void
    {
        $this->call($org, 'POST', '/api/webhooks/' . rawurlencode($webhookUuid) . '/test', 20);
    }

    /** @return array<mixed> */
    private function get(Organization $org, string $pathAndQuery, ?int $timeout = null): array
    {
        return $this->call($org, 'GET', $pathAndQuery, $timeout);
    }

    /** @return array<mixed> the "data" member of Whatomate's success envelope */
    private function call(Organization $org, string $method, string $pathAndQuery, ?int $timeout = null): array
    {
        $route = (string) strtok($pathAndQuery, '?');
        if ($org->whatomateApiKey === null) {
            throw new ReportApiError('missing_api_key', sprintf('No Whatomate API key is saved for "%s". Add it on Mobile App Notification → Organizations.', $org->displayName));
        }
        $this->calls++;
        try {
            $response = $this->http->request($method, $this->baseUrl . $pathAndQuery, [
                'Accept' => 'application/json',
                'X-API-Key' => $org->whatomateApiKey,
            ], $method === 'POST' ? '{}' : null, $timeout ?? $this->timeoutSeconds, $this->verifyTls);
        } catch (TransportException $e) {
            throw new ReportApiError('transport', 'Whatomate API unreachable: ' . $e->getMessage());
        }
        if ($response->status === 401) {
            throw new ReportApiError('http_401', sprintf('Whatomate rejected the API key for "%s" (expired or revoked).', $org->displayName));
        }
        if ($response->status === 403) {
            throw new ReportApiError('http_403', sprintf('The API key for "%s" is not allowed to use %s. Create the key as an Admin of that organization.', $org->displayName, self::routeName($route)));
        }
        if (!$response->isSuccess()) {
            throw new ReportApiError('http_' . $response->status, sprintf('Whatomate %s returned HTTP %d.', self::routeName($route), $response->status));
        }
        $json = $response->json();
        if (!is_array($json) || ($json['status'] ?? null) !== 'success' || !is_array($json['data'] ?? null)) {
            throw new ReportApiError('unexpected_payload', sprintf('Whatomate %s returned an unexpected body.', self::routeName($route)));
        }
        return $json['data'];
    }

    /** Route without ids, for messages. */
    private static function routeName(string $route): string
    {
        return (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '{id}', $route);
    }

    /**
     * @param array<mixed> $data
     * @return list<array<mixed>>
     */
    private static function listOf(array $data, string $key, string $route): array
    {
        $items = $data[$key] ?? null;
        if ($items === null && $key === 'webhooks') {
            return [];
        }
        if (!is_array($items)) {
            throw new ReportApiError('unexpected_payload', sprintf('Whatomate %s did not return "%s".', $route, $key));
        }
        return array_values(array_filter($items, 'is_array'));
    }
}
