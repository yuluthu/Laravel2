<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class GameScores
{
    /** game_events.type_id for a goal. */
    public const GOAL = 1;

    /** game_events.type_id for a flag catch. */
    public const FLAG_CATCH = 5;

    /** Points awarded per scoring event type. */
    public const POINTS = [
        self::GOAL => 1,
        self::FLAG_CATCH => 3,
    ];

    /**
     * Subquery for the team that caught the flag in the outer query's `games` row, or null.
     */
    public static function flagCatcherQuery(): Builder
    {
        return DB::table('game_events')
            ->select('team_id')
            ->whereColumn('game_events.game_id', 'games.id')
            ->where('type_id', self::FLAG_CATCH)
            ->where('reverted', 0)
            ->orderBy('id')
            ->limit(1);
    }

    /**
     * Points scored by each team in the given games, from non-reverted events.
     *
     * @param  iterable<int|string>  $gameIds
     * @param  int|null  $upToEventId  only count events recorded up to and including this one
     * @return array<int, array<int, int>> game id => team id => points
     */
    public static function forGames(iterable $gameIds, ?int $upToEventId = null): array
    {
        $ids = collect($gameIds)->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return [];
        }

        $cases = collect(self::POINTS)
            ->map(fn (int $points, int $typeId) => "when {$typeId} then {$points}")
            ->implode(' ');

        $scores = [];

        foreach (DB::table('game_events')
            ->whereIn('game_id', $ids)
            ->whereIn('type_id', array_keys(self::POINTS))
            ->where('reverted', 0)
            ->when($upToEventId !== null, fn ($query) => $query->where('id', '<=', $upToEventId))
            ->groupBy('game_id', 'team_id')
            ->select('game_id', 'team_id', DB::raw("sum(case type_id {$cases} else 0 end) as points"))
            ->get() as $row) {
            $scores[(int) $row->game_id][(int) $row->team_id] = (int) $row->points;
        }

        return $scores;
    }
}
