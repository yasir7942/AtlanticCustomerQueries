<?php

declare(strict_types=1);

namespace App\Notifications\Directory;

use App\Notifications\Net\HttpClient;
use App\Notifications\Net\HttpResponse;
use App\Notifications\Net\TransportException;
use App\Notifications\Organizations\Organization;
use App\Notifications\Support\Clock;
use App\Notifications\Support\Uuid;

/**
 * Whatomate's own API with one organization-scoped API key per organization.
 *
 * Verified against Whatomate v0.1.1-beta-0.18:
 *   GET /api/organizations/members?page=&limit=   -> data.members[].user_id, role_id, is_active
 *   GET /api/roles?page=&limit=                   -> data.roles[].id, permissions["resource:action"]
 *   GET /api/org/settings                          -> data.mask_phone_numbers
 *   GET /api/contacts/{id}                         -> data.assigned_user_id
 * API keys are sent only to NOTIFY_WHATOMATE_URL, never to the phone.
 */
final class WhatomateApiDirectory implements RecipientDirectory
{
    private const PAGE_SIZE = 100;
    private const MAX_PAGES = 50;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $baseUrl,
        private readonly bool $verifyTls,
        private readonly int $timeoutSeconds,
        private readonly Clock $clock,
    ) {
    }

    public function snapshot(Organization $org): OrgAccessSnapshot
    {
        $roles = [];
        foreach ($this->paged($org, '/api/roles', 'roles') as $role) {
            if (is_array($role) && is_string($role['id'] ?? null)) {
                $perms = is_array($role['permissions'] ?? null) ? array_values(array_filter($role['permissions'], 'is_string')) : [];
                $roles[strtolower($role['id'])] = $perms;
            }
        }

        $members = [];
        foreach ($this->paged($org, '/api/organizations/members', 'members') as $row) {
            if (!is_array($row) || !is_string($row['user_id'] ?? null) || !Uuid::isValid($row['user_id'])) {
                continue;
            }
            $userId = strtolower($row['user_id']);
            $roleId = is_string($row['role_id'] ?? null) ? strtolower($row['role_id']) : null;
            $members[$userId] = new Member(
                userId: $userId,
                active: ($row['is_active'] ?? false) === true,
                permissions: $roleId !== null ? ($roles[$roleId] ?? []) : [],
            );
        }

        $mask = $org->maskPhoneNumbers;
        if ($mask === null) {
            $settings = $this->getJson($org, '/api/org/settings');
            $mask = ($settings['mask_phone_numbers'] ?? false) === true;
        }

        return new OrgAccessSnapshot($org->organizationId, $members, $mask, $this->clock->now());
    }

    public function contactOwners(Organization $org, string $contactId): array
    {
        if (!Uuid::isValid($contactId)) {
            return [];
        }
        try {
            $contact = $this->getJson($org, '/api/contacts/' . strtolower($contactId));
        } catch (DirectoryUnavailable $e) {
            if ($e->reason === 'http_404') {
                return [];
            }
            throw $e;
        }
        $assigned = $contact['assigned_user_id'] ?? null;

        return is_string($assigned) && Uuid::isValid($assigned) ? [strtolower($assigned)] : [];
    }

    /** Cheap check used by the admin "Check connection" button. @return array{members:int, roles:int, mask:bool} */
    public function check(Organization $org): array
    {
        $snapshot = $this->snapshot($org);
        return ['members' => count($snapshot->members), 'roles' => count(array_filter($snapshot->members, static fn (Member $m): bool => $m->permissions !== [])), 'mask' => $snapshot->maskPhoneNumbers];
    }

    /** @return list<mixed> */
    private function paged(Organization $org, string $path, string $key): array
    {
        $items = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $this->getJson($org, sprintf('%s?page=%d&limit=%d', $path, $page, self::PAGE_SIZE));
            $chunk = $data[$key] ?? null;
            if (!is_array($chunk)) {
                throw new DirectoryUnavailable('unexpected_payload', sprintf('Whatomate %s did not return "%s".', $path, $key));
            }
            array_push($items, ...array_values($chunk));
            $total = is_int($data['total'] ?? null) ? $data['total'] : count($items);
            if (count($chunk) < self::PAGE_SIZE || count($items) >= $total) {
                return $items;
            }
        }
        throw new DirectoryUnavailable('too_many_pages', sprintf('Whatomate %s returned more than %d pages.', $path, self::MAX_PAGES));
    }

    /** @return array<mixed> the "data" member of Whatomate's success envelope */
    private function getJson(Organization $org, string $pathAndQuery): array
    {
        if ($org->whatomateApiKey === null) {
            throw new DirectoryUnavailable('missing_api_key', sprintf('No Whatomate API key is saved for organization "%s".', $org->displayName));
        }
        try {
            $response = $this->http->request('GET', $this->baseUrl . $pathAndQuery, [
                'Accept' => 'application/json',
                'X-API-Key' => $org->whatomateApiKey,
            ], null, $this->timeoutSeconds, $this->verifyTls);
        } catch (TransportException $e) {
            throw new DirectoryUnavailable('transport', 'Whatomate API unreachable: ' . $e->getMessage());
        }

        return $this->unwrap($response, $pathAndQuery, $org);
    }

    /** @return array<mixed> */
    private function unwrap(HttpResponse $response, string $path, Organization $org): array
    {
        $route = (string) strtok($path, '?');
        if ($response->status === 401) {
            throw new DirectoryUnavailable('http_401', sprintf('Whatomate rejected the API key for "%s" (expired or revoked).', $org->displayName));
        }
        if ($response->status === 403) {
            throw new DirectoryUnavailable('http_403', sprintf('The API key for "%s" lacks permission for %s. Create it as an Admin of that organization.', $org->displayName, $route));
        }
        if (!$response->isSuccess()) {
            throw new DirectoryUnavailable('http_' . $response->status, sprintf('Whatomate %s returned HTTP %d.', $route, $response->status));
        }
        $json = $response->json();
        if (!is_array($json) || ($json['status'] ?? null) !== 'success' || !is_array($json['data'] ?? null)) {
            throw new DirectoryUnavailable('unexpected_payload', sprintf('Whatomate %s returned an unexpected body.', $route));
        }

        return $json['data'];
    }
}
