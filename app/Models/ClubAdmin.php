<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['club_id', 'user_id'])]
class ClubAdmin extends Model
{
    protected $table = 'club_admins';
}
