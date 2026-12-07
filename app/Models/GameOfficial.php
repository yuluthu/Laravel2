<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['game_id', 'user_id', 'position', 'slot'])]
class GameOfficial extends Model
{
    /** Each position's label, how many people fill it, and the referee test they need (null: anyone). */
    public const POSITIONS = [
        1 => ['label' => 'Head referee', 'slots' => 1, 'test' => RefereeTest::HEAD_REFEREE],
        2 => ['label' => 'Flag referee', 'slots' => 1, 'test' => RefereeTest::FLAG_REFEREE],
        3 => ['label' => 'Flag runner', 'slots' => 1, 'test' => RefereeTest::FLAG_REFEREE],
        4 => ['label' => 'Assistant referee', 'slots' => 3, 'test' => RefereeTest::ASSISTANT_REFEREE],
        5 => ['label' => 'Scorekeeper', 'slots' => 2, 'test' => null],
        6 => ['label' => 'Goal referee', 'slots' => 2, 'test' => null],
    ];
}
