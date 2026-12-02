<?php

declare(strict_types=1);

namespace App\Notifications\Auth;

use App\Http\Request;
use App\Notifications\Api\ApiError;

interface SessionVerifier
{
    /** @throws ApiError 401 when there is no valid Whatomate session, 503 when Whatomate cannot be reached */
    public function verify(Request $request): VerifiedUser;

    /** Whether the request carries a Whatomate session at all (used by the logout fallback). */
    public function hasCredentials(Request $request): bool;
}
