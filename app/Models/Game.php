<?php

namespace App\Models;

use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['event_id', 'team_a_id', 'team_b_id', 'start_time'])]
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory;
}
