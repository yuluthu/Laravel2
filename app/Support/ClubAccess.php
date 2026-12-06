<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;

class ClubAccess
{
    public static function allows(?User $user, int $clubId): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->is_admin || $user->hasRole(Role::CLUB_ADMIN, $clubId);
    }
}
