<?php

namespace App\Models;

use Database\Factories\ClubFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'logo', 'club_type', 'location', 'active', 'admin_id'])]
class Club extends Model
{
    /** @use HasFactory<ClubFactory> */
    use HasFactory;
}
