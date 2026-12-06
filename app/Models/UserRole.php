<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A role a user holds: everywhere when club_id and event_id are null, else for that club or event. */
#[Fillable(['user_id', 'role_id', 'club_id', 'event_id'])]
class UserRole extends Model
{
    protected $table = 'user_roles';
}
