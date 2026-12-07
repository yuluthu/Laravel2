<?php

namespace App\Models;

use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['event_id', 'team_a_id', 'team_b_id', 'start_time', 'pitch'])]
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory;

    /** Games starting within this many minutes of each other share a time slot. */
    public const CLASH_MINUTES = 50;

    /** No 0/O or 1/I, so a code read off paper can't be misread. */
    private const CODE_LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected static function booted(): void
    {
        static::creating(function (Game $game) {
            $game->timekeeper_code ??= self::newTimekeeperCode();
        });
    }

    public static function newTimekeeperCode(): string
    {
        $code = '';

        for ($i = 0; $i < 6; $i++) {
            $code .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
        }

        return $code;
    }

    /** What someone typed, as stored: spaces and dashes dropped, capitals. */
    public static function normaliseTimekeeperCode(string $typed): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $typed));
    }
}
