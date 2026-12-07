<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefereeTest extends Model
{
    // Fixed rows, inserted by the migration that creates the table.
    public const HEAD_REFEREE = 1;

    public const ASSISTANT_REFEREE = 2;

    public const FLAG_REFEREE = 3;
}
