<?php

declare(strict_types=1);

namespace App\Notifications\Directory;

/** A user's effective access inside one organization, as reported by Whatomate. */
final class Member
{
    /** @param list<string> $permissions "resource:action" strings from the user's role in this organization */
    public function __construct(
        public readonly string $userId,
        public readonly bool $active,
        public readonly array $permissions,
        public readonly bool $superAdmin = false,
    ) {
    }

    public function has(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }
}
