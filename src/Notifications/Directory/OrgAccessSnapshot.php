<?php

declare(strict_types=1);

namespace App\Notifications\Directory;

final class OrgAccessSnapshot
{
    /** @param array<string, Member> $members keyed by user id */
    public function __construct(
        public readonly string $organizationId,
        public readonly array $members,
        public readonly bool $maskPhoneNumbers,
        public readonly int $fetchedAt,
    ) {
    }

    public function member(string $userId): ?Member
    {
        return $this->members[$userId] ?? null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $members = [];
        foreach ($this->members as $m) {
            $members[] = ['u' => $m->userId, 'a' => $m->active, 'p' => $m->permissions, 's' => $m->superAdmin];
        }
        return ['o' => $this->organizationId, 'm' => $members, 'k' => $this->maskPhoneNumbers, 't' => $this->fetchedAt];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $members = [];
        foreach ((array) ($data['m'] ?? []) as $m) {
            if (is_array($m) && is_string($m['u'] ?? null)) {
                $members[$m['u']] = new Member($m['u'], (bool) ($m['a'] ?? false), array_values(array_filter((array) ($m['p'] ?? []), 'is_string')), (bool) ($m['s'] ?? false));
            }
        }
        return new self((string) ($data['o'] ?? ''), $members, (bool) ($data['k'] ?? false), (int) ($data['t'] ?? 0));
    }
}
