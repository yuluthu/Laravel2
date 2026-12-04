<?php

namespace App\Models;

use Database\Factories\EventTeamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['event_id', 'team_id', 'active'])]
class EventTeam extends Model
{
    /** @use HasFactory<EventTeamFactory> */
    use HasFactory;
}
