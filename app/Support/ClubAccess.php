<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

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

        return DB::table('club_user')
            ->where('club_id', $clubId)
            ->where('user_id', $user->id)
            ->exists();
    }
}
