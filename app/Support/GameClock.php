<?php

namespace App\Support;

class GameClock
{
    /** The clock stops at 120:59; keep in sync with maxClockMs in components/game-clock.tsx. */
    public const MAX_MS = (121 * 60 - 1) * 1000;

    /**
     * The clock as of now, from a games row with clock_elapsed, clock_run_ms and clock_started_ms.
     * run is how long the clock has actually run, which nudging the clock doesn't change.
     *
     * @return array{elapsed: int, running: bool, run: int}
     */
    public static function payload(object $game): array
    {
        $running = $game->clock_started_ms !== null;
        $elapsed = (int) $game->clock_elapsed + self::sinceStart($game);

        return ['elapsed' => min(self::MAX_MS, $elapsed), 'running' => $running, 'run' => self::runMs($game)];
    }

    /** How long the clock has actually run, in milliseconds. */
    public static function runMs(object $game): int
    {
        return (int) $game->clock_run_ms + self::sinceStart($game);
    }

    public static function nowMs(): int
    {
        return now()->getTimestampMs();
    }

    private static function sinceStart(object $game): int
    {
        return $game->clock_started_ms === null ? 0 : max(0, self::nowMs() - (int) $game->clock_started_ms);
    }
}
