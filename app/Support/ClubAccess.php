<?php

namespace App\Support;

use App\Models\ClubAdmin;
use App\Models\User;

class ClubAccess
{
    public static function allows(?User $user, int $clubId): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->is_admin) {
            return true;
        }

        return ClubAdmin::where('club_id', $clubId)->where('user_id', $user->id)->exists();
    }
}
