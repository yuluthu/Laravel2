<?php

namespace App\Http\Controllers;

use Illuminate\Support\Carbon;

abstract class Controller
{
    /** Whether the date's day is today or later; the time of day is ignored. */
    protected function isTodayOrLater(mixed $date): bool
    {
        return Carbon::parse(substr((string) $date, 0, 10))
            ->startOfDay()
            ->greaterThanOrEqualTo(now()->startOfDay());
    }
}
