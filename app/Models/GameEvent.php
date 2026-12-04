<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['game_id', 'team_id', 'player_id', 'type_id', 'minute', 'second', 'reverted'])]
class GameEvent extends Model {}
