<?php

namespace App\Models;

use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'shorthand_name', 'club_id'])]
class Team extends Model
{
    /** @use HasFactory<TeamFactory> */
    use HasFactory;
}
