<?php

declare(strict_types=1);

namespace App\Notifications\Auth;

/** Identity proven by Whatomate for the current request. */
final class VerifiedUser
{
    public function __construct(
        public readonly string $userId,
        public readonly string $activeOrganizationId,
        public readonly ?string $name = null,
        public readonly ?string $email = null,
    ) {
    }
}
