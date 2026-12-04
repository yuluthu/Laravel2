<?php

namespace App\Support;

class GameClock
{
    /** The clock stops at 120:59; keep in sync with maxClockMs in components/game-clock.tsx. */
    public const MAX_MS = (121 * 60 - 1) * 1000;

    /**
     * The clock as of now, from a games row with clock_elapsed and clock_started_ms.
     *
     * @return array{elapsed: int, running: bool}
     */
    public static function payload(object $game): array
    {
        $running = $game->clock_started_ms !== null;
        $elapsed = (int) $game->clock_elapsed
            + ($running ? max(0, self::nowMs() - (int) $game->clock_started_ms) : 0);

        return ['elapsed' => min(self::MAX_MS, $elapsed), 'running' => $running];
    }

    public static function nowMs(): int
    {
        return now()->getTimestampMs();
    }
}
