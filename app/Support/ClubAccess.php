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

        return (int) DB::table('clubs')->where('id', $clubId)->value('admin_id') === (int) $user->id;
    }
}
