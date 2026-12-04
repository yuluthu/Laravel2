<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['game_id', 'team_id', 'player_id', 'shirt_number', 'player_name', 'reason', 'released_second', 'type_id', 'minute', 'second', 'run_second', 'reverted'])]
class GameEvent extends Model
{
    /** Values of game_events.type_id. */
    public const GOAL = 1;

    public const YELLOW_CARD = 2;

    public const RED_CARD = 3;

    public const TIMEOUT = 4;

    public const FLAG_CATCH = 5;

    public const BLUE_CARD = 6;

    public const CARDS = [self::YELLOW_CARD, self::RED_CARD, self::BLUE_CARD];
}
