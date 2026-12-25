<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\GameOfficial;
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
     * The next unfinished games from every event, soonest first; the page groups them by event.
     *
     * @return array{
     *     events: array<int, array{id: int, name: string}>,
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
     *         pitch: int,
     *         live: bool,
     *         clock: array{elapsed: int, running: bool}|null,
     *         role: string|null
     *     }>
     * }
     */
    public function payload(bool $roster = false, ?int $userId = null): array
    {
        $empty = [
            'events' => [],
            'polled_at' => now()->toIso8601String(),
            'teams' => [],
            'fixtures' => [],
        ];

        try {
            $teams = Team::leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
                ->select('teams.id', 'teams.name', 'clubs.logo')
                ->orderBy('teams.name')
                ->get();

            $games = Game::select('games.*')
                ->selectSub(GameScores::flagCatcherQuery(), 'flag_catch_team_id')
                ->where('start_time', '>=', now()->subHour(3))
                ->whereNull('finished_at')
                // Only the user's own games: their team plays (they're on its roster at that
                // game's event), or they're scheduled to officiate.
                ->when($roster, fn ($query) => $query->where(fn ($own) => $own
                    ->whereExists(fn ($rostered) => $rostered
                        ->from('event_rosters')
                        ->whereColumn('event_rosters.event_id', 'games.event_id')
                        ->where('event_rosters.user_id', $userId ?? 0)
                        ->where(fn ($team) => $team
                            ->whereColumn('event_rosters.team_id', 'games.team_a_id')
                            ->orWhereColumn('event_rosters.team_id', 'games.team_b_id')))
                    ->orWhereExists(fn ($officiating) => $officiating
                        ->from('game_officials')
                        ->whereColumn('game_officials.game_id', 'games.id')
                        ->where('game_officials.user_id', $userId ?? 0))))
                ->orderBy('start_time')
                ->orderBy('id')
                ->limit(8)
                ->get();

            $goals = GameScores::forGames($games->pluck('id'));
            // In the order their first game comes up.
            $eventIds = $games->pluck('event_id')->map(fn ($id) => (int) $id)->unique()->values();
            $names = Event::whereIn('id', $eventIds)->pluck('name', 'id');
            $roles = $roster && $userId !== null ? $this->roles($games, $userId, $teams->pluck('name', 'id')) : [];

            return [
                'events' => $eventIds->map(fn (int $id) => ['id' => $id, 'name' => $names[$id] ?? 'Event'])->all(),
                'polled_at' => now()->toIso8601String(),
                'teams' => $teams->map(fn ($team) => [
                    'id' => (int) $team->id,
                    'name' => $team->name,
                    'logo' => Logo::url($team->logo),
                ])->values()->all(),
                'fixtures' => $games->map(function ($game) use ($goals, $roles) {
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
                        'when' => $kickoff->format('D j M · H:i'),
                        'pitch' => (int) $game->pitch,
                        'live' => $kickoff->lessThanOrEqualTo(now()),
                        'clock' => $game->started_at === null ? null : GameClock::payload($game),
                        'role' => $roles[(int) $game->id] ?? null,
                    ];
                })->values()->all(),
            ];
        } catch (Throwable $e) {
            // The home page still renders, with an empty board, when the database is unreachable.
            report($e);
        }

        return $empty;
    }

    /**
     * What the user does in each game: "Playing for Harriers", or their officials position.
     *
     * @return array<int, string> keyed by game id
     */
    private function roles($games, int $userId, $teamNames): array
    {
        $teamAt = EventRoster::where('user_id', $userId)
            ->whereIn('event_id', $games->pluck('event_id')->map(fn ($id) => (int) $id)->unique())
            ->pluck('team_id', 'event_id');
        $positions = GameOfficial::where('user_id', $userId)
            ->whereIn('game_id', $games->pluck('id'))
            ->pluck('position', 'game_id');

        $roles = [];

        foreach ($games as $game) {
            $team = (int) ($teamAt[(int) $game->event_id] ?? 0);
            $parts = [];

            if (in_array($team, [(int) $game->team_a_id, (int) $game->team_b_id], true)) {
                $parts[] = 'Playing for '.$teamNames[$team];
            }

            if (isset($positions[$game->id])) {
                $parts[] = GameOfficial::POSITIONS[$positions[$game->id]]['label'];
            }

            if ($parts !== []) {
                $roles[(int) $game->id] = implode(' · ', $parts);
            }
        }

        return $roles;
    }
}
