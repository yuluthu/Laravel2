<?php

namespace App\Support;

use App\Models\Club;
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

        return (int) Club::where('id', $clubId)->value('admin_id') === (int) $user->id;
    }
}
