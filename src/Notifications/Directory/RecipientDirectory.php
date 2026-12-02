<?php

declare(strict_types=1);

namespace App\Notifications\Directory;

use App\Notifications\Organizations\Organization;

/**
 * Authoritative source of "who currently belongs to this organization and may read its inbox".
 * Implementations read Whatomate; they never write to it.
 */
interface RecipientDirectory
{
    /** @throws DirectoryUnavailable */
    public function snapshot(Organization $org): OrgAccessSnapshot;

    /**
     * User ids that can see this contact without contacts:read (the assigned agent).
     *
     * @return list<string>
     * @throws DirectoryUnavailable
     */
    public function contactOwners(Organization $org, string $contactId): array;
}
