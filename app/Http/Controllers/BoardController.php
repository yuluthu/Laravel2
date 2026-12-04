<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\Team;
use App\Support\GameClock;
use App\Support\GameScores;
use App\Support\Logo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

class BoardController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->payload(
            $request->boolean('roster'),
            $request->user()?->id,
        ));
    }

    /**
     * @return array{
     *     event_id: int|null,
     *     event: string,
     *     polled_at: string,
     *     teams: array<int, array{id: int, name: string, logo: string|null}>,
     *     fixtures: array<int, array{
     *         game_id: int,
     *         event_id: int,
     *         group: string,
     *         team_a_id: int,
     *         team_b_id: int,
     *         team_a_score: int,
     *         team_b_score: int,
     *         flag_catch_team_id: int|null,
     *         when: string,
     *         live: bool,
     *         clock: array{elapsed: int, running: bool}|null
     *     }>
     * }
     */
    public function payload(bool $roster = false, ?int $userId = null): array
    {
        $empty = [
            'event_id' => null,
            'event' => '',
            'polled_at' => now()->toIso8601String(),
            'teams' => [],
            'fixtures' => [],
        ];

        try {
            $teams = Team::leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
                ->select('teams.id', 'teams.name', 'clubs.logo')
                ->orderBy('teams.name')
                ->get();
            $latest = Event::whereDate('date_start', '<=', today())->orderByDesc('date_start')->orderByDesc('id')->first(['id','name']) ?? Event::orderBy('date_start')->first(['id','name']);

            if ($latest === null || $teams->isEmpty()) {
                return $empty;
            }

            $games = Game::select('games.*')
                ->selectSub(GameScores::flagCatcherQuery(), 'flag_catch_team_id')
                ->where('event_id', (string) $latest->id)
                ->where('start_time', '>=', now()->subHour())
                ->orderBy('start_time')
                ->limit(8);

            if ($roster) {
                $teamIds = $userId === null
                    ? collect()
                    : EventRoster::where('event_id', $latest->id)
                        ->where('user_id', $userId)
                        ->pluck('team_id');

                $games = $teamIds->isEmpty()
                    ? collect()
                    : $games->where(function ($query) use ($teamIds) {
                        $query->whereIn('team_a_id', $teamIds)->orWhereIn('team_b_id', $teamIds);
                    })->get();
            } else {
                $games = $games->get();
            }

            $goals = GameScores::forGames($games->pluck('id'));

            return [
                    'event_id' => (int) $latest->id,
                    'event' => $latest->name,
                    'polled_at' => now()->toIso8601String(),
                    'teams' => $teams->map(fn ($team) => [
                        'id' => (int) $team->id,
                        'name' => $team->name,
                        'logo' => Logo::url($team->logo),
                    ])->values()->all(),
                    'fixtures' => $games->map(function ($game) use ($goals) {
                        $kickoff = Carbon::parse($game->start_time);

                        return [
                            'game_id' => (int) $game->id,
                            'event_id' => (int) $game->event_id,
                            'group' => 'Fixture',
                            'team_a_id' => (int) $game->team_a_id,
                            'team_b_id' => (int) $game->team_b_id,
                            'team_a_score' => $goals[(int) $game->id][(int) $game->team_a_id] ?? 0,
                            'team_b_score' => $goals[(int) $game->id][(int) $game->team_b_id] ?? 0,
                            'flag_catch_team_id' => $game->flag_catch_team_id === null ? null : (int) $game->flag_catch_team_id,
                            'when' => $kickoff->format('D · H:i'),
                            'live' => $kickoff->lessThanOrEqualTo(now()),
                            'clock' => $game->started_at === null ? null : GameClock::payload($game),
                        ];
                    })->values()->all(),
                ];
        } catch (Throwable $e) {
            // The home page still renders, with an empty board, when the database is unreachable.
            report($e);
        }

        return $empty;
    }
}
