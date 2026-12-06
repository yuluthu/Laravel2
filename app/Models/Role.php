<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    // Fixed rows, inserted by the migration that creates the table.
    public const SITE_ADMIN = 1;

    public const EVENT_ADMIN = 2;

    public const CLUB_ADMIN = 3;
}
