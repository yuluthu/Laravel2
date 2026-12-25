<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A change made offline after someone else finished the game: it counts for nothing until an admin uses it. */
#[Fillable(['game_id', 'user_id', 'seen', 'data', 'created_at'])]
class HeldChange extends Model
{
    protected $casts = ['data' => 'array'];
}
