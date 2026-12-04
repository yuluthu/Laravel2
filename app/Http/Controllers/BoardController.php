<?php

namespace App\Http\Controllers;

use App\Support\GameClock;
use App\Support\GameScores;
use App\Support\Logo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
     *     tournament_id: int|null,
     *     tournament: string,
     *     polled_at: string,
     *     source: string,
     *     teams: array<int, array{id: int, name: string, logo: string|null}>,
     *     fixtures: array<int, array{
     *         group: string,
     *         team_a_id: int,
     *         team_b_id: int,
     *         team_a_score: int|null,
     *         team_b_score: int|null,
     *         flag_catch_team_id?: int|null,
     *         when: string,
     *         live: bool
     *     }>
     * }
     */
    public function payload(bool $roster = false, ?int $userId = null): array
    {
        try {
            $teams = DB::table('teams')
                ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
                ->select('teams.id', 'teams.name', 'clubs.logo')
                ->orderBy('teams.name')
                ->get();
            $latest = DB::table('tournaments')
                ->orderByDesc('date_start')
                ->orderByDesc('id')
                ->first(['id', 'name']);

            if ($latest === null || $teams->isEmpty()) {
                return $this->sample();
            }

            $games = DB::table('games')
                ->select('games.*')
                ->selectSub(GameScores::flagCatcherQuery(), 'flag_catch_team_id')
                ->where('tournament_id', (string) $latest->id)
                ->where('start_time', '>=', now()->subHour())
                ->orderBy('start_time')
                ->limit(8);

            if ($roster) {
                $teamIds = $userId === null
                    ? collect()
                    : DB::table('tournament_rosters')
                        ->where('tournament_id', $latest->id)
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

            if (! $roster && $games->isEmpty() && ! DB::table('games')->where('tournament_id', (string) $latest->id)->exists()) {
                return $this->sample();
            }

            $goals = GameScores::forGames($games->pluck('id'));

            return [
                    'tournament_id' => (int) $latest->id,
                    'tournament' => $latest->name,
                    'polled_at' => now()->toIso8601String(),
                    'source' => 'database',
                    'teams' => $teams->map(fn ($team) => [
                        'id' => (int) $team->id,
                        'name' => $team->name,
                        'logo' => Logo::url($team->logo),
                    ])->values()->all(),
                    'fixtures' => $games->map(function ($game) use ($goals) {
                        $kickoff = Carbon::parse($game->start_time);

                        return [
                            'game_id' => (int) $game->id,
                            'tournament_id' => (int) $game->tournament_id,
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
        } catch (Throwable) {
            // The landing board still polls when the database is unreachable.
        }

        return $this->sample();
    }

    /**
     * @return array{
     *     tournament_id: int|null,
     *     tournament: string,
     *     polled_at: string,
     *     source: string,
     *     teams: array<int, array{id: int, name: string, logo: string|null}>,
     *     fixtures: array<int, array{
     *         group: string,
     *         team_a_id: int,
     *         team_b_id: int,
     *         team_a_score: int|null,
     *         team_b_score: int|null,
     *         flag_catch_team_id?: int|null,
     *         when: string,
     *         live: bool
     *     }>
     * }
     */
    private function sample(): array
    {
        return [
            'tournament_id' => null,
            'tournament' => 'Harbour Cup',
            'polled_at' => now()->toIso8601String(),
            'source' => 'sample',
            'teams' => [
                ['id' => 1, 'name' => 'Riverside', 'logo' => null],
                ['id' => 2, 'name' => 'Harbour', 'logo' => null],
                ['id' => 3, 'name' => 'North End', 'logo' => null],
                ['id' => 4, 'name' => 'Kingsway', 'logo' => null],
                ['id' => 5, 'name' => 'Milltown', 'logo' => null],
                ['id' => 6, 'name' => 'Oakfield', 'logo' => null],
                ['id' => 7, 'name' => 'Westgate', 'logo' => null],
                ['id' => 8, 'name' => 'Priory', 'logo' => null],
            ],
            'fixtures' => [
                [
                    'group' => 'Group A',
                    'team_a_id' => 1,
                    'team_b_id' => 2,
                    'team_a_score' => 2,
                    'team_b_score' => 1,
                    'when' => 'Full time',
                    'live' => false,
                ],
                [
                    'group' => 'Group A',
                    'team_a_id' => 3,
                    'team_b_id' => 4,
                    'team_a_score' => 0,
                    'team_b_score' => 0,
                    'when' => 'Sat · 14:00',
                    'live' => true,
                ],
                [
                    'group' => 'Group B',
                    'team_a_id' => 5,
                    'team_b_id' => 6,
                    'team_a_score' => null,
                    'team_b_score' => null,
                    'when' => 'Sat · 16:30',
                    'live' => false,
                ],
                [
                    'group' => 'Group B',
                    'team_a_id' => 7,
                    'team_b_id' => 8,
                    'team_a_score' => null,
                    'team_b_score' => null,
                    'when' => 'Sun · 11:00',
                    'live' => false,
                ],
            ],
        ];
    }
}
