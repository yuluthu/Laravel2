<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'logo', 'event_type', 'date_start', 'date_end', 'pitches', 'timeouts'])]
class Event extends Model
{
    //
}
