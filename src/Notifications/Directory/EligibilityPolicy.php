<?php

declare(strict_types=1);

namespace App\Notifications\Directory;

/**
 * Mirrors Whatomate's inbox visibility (v0.1.1-beta-0.18, internal/handlers/contacts.go scopeAssignedContact):
 *  - super admins with a membership can open any chat in the organization;
 *  - otherwise the role must grant chat:read;
 *  - contacts:read gives every conversation; without it only assigned/transferred contacts are visible.
 */
final class EligibilityPolicy
{
    /** @param callable(): list<string> $contactOwners lazily resolves assigned/transferred users */
    public static function canReceive(?Member $member, callable $contactOwners): bool
    {
        if ($member === null || !$member->active) {
            return false;
        }
        if ($member->superAdmin) {
            return true;
        }
        if (!$member->has('chat:read')) {
            return false;
        }
        if ($member->has('contacts:read')) {
            return true;
        }

        return in_array($member->userId, $contactOwners(), true);
    }

    /**
     * @return list<string> user ids that should be alerted for this contact
     * @throws DirectoryUnavailable
     */
    public static function eligibleUserIds(OrgAccessSnapshot $snapshot, callable $contactOwners): array
    {
        $owners = null;
        $lazyOwners = static function () use (&$owners, $contactOwners): array {
            if ($owners === null) {
                $owners = $contactOwners();
            }

            return $owners;
        };
        $out = [];
        foreach ($snapshot->members as $member) {
            if (self::canReceive($member, $lazyOwners)) {
                $out[] = $member->userId;
            }
        }

        return $out;
    }
}
