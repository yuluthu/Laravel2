<?php

namespace App\Support;

use App\Models\GameEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class GameScores
{
    /** Points awarded per scoring event type. */
    public const POINTS = [
        GameEvent::GOAL => 1,
        GameEvent::FLAG_CATCH => 3,
    ];

    /**
     * Subquery for the team that caught the flag in the outer query's `games` row, or null.
     */
    public static function flagCatcherQuery(): Builder
    {
        return GameEvent::query()
            ->select('team_id')
            ->whereColumn('game_events.game_id', 'games.id')
            ->where('type_id', GameEvent::FLAG_CATCH)
            ->where('reverted', 0)
            ->orderBy('id')
            ->limit(1);
    }

    /**
     * Points scored by each team in the given games, from non-reverted events.
     *
     * @param  iterable<int|string>  $gameIds
     * @param  GameEvent|null  $upTo  only count events up to and including this one, by the run time they were recorded at
     * @return array<int, array<int, int>> game id => team id => points
     */
    public static function forGames(iterable $gameIds, ?GameEvent $upTo = null): array
    {
        $ids = collect($gameIds)->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return [];
        }

        $cases = collect(self::POINTS)
            ->map(fn (int $points, int $typeId) => "when {$typeId} then {$points}")
            ->implode(' ');

        $scores = [];

        foreach (GameEvent::whereIn('game_id', $ids)
            ->whereIn('type_id', array_keys(self::POINTS))
            ->where('reverted', 0)
            ->when($upTo !== null, fn ($query) => $query->where(fn ($query) => $query
                ->where('run_second', '<', $upTo->run_second)
                ->orWhere(fn ($query) => $query->where('run_second', $upTo->run_second)->where('id', '<=', $upTo->id))))
            ->groupBy('game_id', 'team_id')
            ->select('game_id', 'team_id', DB::raw("sum(case type_id {$cases} else 0 end) as points"))
            ->get() as $row) {
            $scores[(int) $row->game_id][(int) $row->team_id] = (int) $row->points;
        }

        return $scores;
    }
}
