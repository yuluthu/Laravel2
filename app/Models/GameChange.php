<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Who changed a game, or took it over as timekeeper, in the order it happened. */
#[Fillable(['game_id', 'user_id'])]
class GameChange extends Model {}
