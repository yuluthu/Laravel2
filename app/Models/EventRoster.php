<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['event_id', 'team_id', 'user_id', 'shirt_number'])]
class EventRoster extends Model {}
