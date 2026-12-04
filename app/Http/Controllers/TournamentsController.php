<?php

namespace App\Http\Controllers;

use App\Events\GameUpdated;
use App\Support\GameClock;
use App\Support\GameScores;
use App\Support\Logo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TournamentsController extends Controller
{
    /** Game minute from which a flag catch can be recorded. */
    private const FLAG_CATCH_MINUTE = 20;

    public function index(Request $request): JsonResponse
    {
        $tournaments = DB::table('tournaments')
            ->orderByDesc('date_start')
            ->orderBy('name')
            ->get(['id', 'name', 'logo', 'tournament_type', 'date_start', 'date_end'])
            ->map(fn ($tournament) => [
                'id' => (int) $tournament->id,
                'name' => $tournament->name,
                'logo' => Logo::url($tournament->logo),
                'tournament_type' => (int) $tournament->tournament_type,
                'date_start' => substr((string) $tournament->date_start, 0, 10),
                'date_end' => substr((string) $tournament->date_end, 0, 10),
            ])
            ->values();

        return response()->json([
            'tournaments' => $tournaments,
            'canCreate' => (bool) $request->user()?->is_admin,
        ]);
    }

    public function show(Request $request, int $tournament): JsonResponse
    {
        $record = DB::table('tournaments')
            ->where('id', $tournament)
            ->first(['id', 'name', 'logo', 'tournament_type', 'date_start', 'date_end']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        $canAddTeams = $this->canAddTeams($record->date_start, $request);
        $canAddGames = (bool) $request->user()?->is_admin && $this->hasNotEnded($record->date_end);

        $teams = DB::table('tournament_teams')
            ->join('teams', 'teams.id', '=', 'tournament_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('tournament_teams.tournament_id', $tournament)
            ->orderBy('teams.name')
            ->get([
                'teams.id',
                'teams.name',
                'clubs.name as club_name',
                'tournament_teams.active',
            ])
            ->map(fn ($team) => [
                'id' => (int) $team->id,
                'name' => $team->name,
                'club_name' => $team->club_name,
                'active' => (bool) $team->active,
            ])
            ->values();

        $availableTeams = [];

        if ($canAddTeams) {
            $available = DB::table('teams')
                ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
                ->orderBy('teams.name');
            $signedUp = $teams->pluck('id');

            if ($signedUp->isNotEmpty()) {
                $available->whereNotIn('teams.id', $signedUp);
            }

            $availableTeams = $available
                ->get(['teams.id', 'teams.name', 'clubs.name as club_name'])
                ->map(fn ($team) => [
                    'id' => (int) $team->id,
                    'name' => $team->name,
                    'club_name' => $team->club_name,
                ])
                ->values();
        }

        return response()->json([
            'tournament' => [
                'id' => (int) $record->id,
                'name' => $record->name,
                'logo' => Logo::url($record->logo),
                'tournament_type' => (int) $record->tournament_type,
                'date_start' => substr((string) $record->date_start, 0, 10),
                'date_end' => substr((string) $record->date_end, 0, 10),
            ],
            'teams' => $teams,
            'canEdit' => (bool) $request->user()?->is_admin,
            'canAddTeams' => $canAddTeams,
            'canAddGames' => $canAddGames,
            'availableTeams' => $availableTeams,
            'games' => $this->gamesFor($tournament),
            'rosters' => $this->rostersFor($request, $tournament),
        ]);
    }

    public function stats(int $tournament): JsonResponse
    {
        $record = DB::table('tournaments')->where('id', $tournament)->first(['id']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        $teams = DB::table('tournament_teams')
            ->join('teams', 'teams.id', '=', 'tournament_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('tournament_teams.tournament_id', $tournament)
            ->orderBy('teams.name')
            ->get(['teams.id', 'teams.name', 'clubs.logo']);

        $totals = [];

        foreach ($teams as $team) {
            $totals[(int) $team->id] = [
                'id' => (int) $team->id,
                'name' => $team->name,
                'club_logo' => Logo::url($team->logo),
                'scored' => 0,
                'conceded' => 0,
            ];
        }

        $games = DB::table('games')
            ->where('tournament_id', (string) $tournament)
            ->get(['id', 'team_a_id', 'team_b_id']);
        $goalCounts = $this->goalCounts($games->pluck('id')->map(fn ($id) => (int) $id)->all());

        foreach ($games as $game) {
            $home = (int) $game->team_a_id;
            $away = (int) $game->team_b_id;
            $homeGoals = $goalCounts[(int) $game->id][$home] ?? 0;
            $awayGoals = $goalCounts[(int) $game->id][$away] ?? 0;

            if (isset($totals[$home])) {
                $totals[$home]['scored'] += $homeGoals;
                $totals[$home]['conceded'] += $awayGoals;
            }

            if (isset($totals[$away])) {
                $totals[$away]['scored'] += $awayGoals;
                $totals[$away]['conceded'] += $homeGoals;
            }
        }

        $events = DB::table('game_events')
            ->join('games', 'games.id', '=', 'game_events.game_id')
            ->where('games.tournament_id', (string) $tournament)
            ->where('game_events.reverted', 0)
            ->whereIn('game_events.type_id', [1, 2, 3, 6])
            ->get([
                'game_events.player_id',
                'game_events.type_id',
            ]);

        $players = [];

        foreach ($events as $event) {
            $typeId = (int) $event->type_id;

            if ($event->player_id === null) {
                continue;
            }

            $playerId = (int) $event->player_id;

            if (! isset($players[$playerId])) {
                $players[$playerId] = [
                    'id' => $playerId,
                    'goals' => 0,
                    'yellow_cards' => 0,
                    'red_cards' => 0,
                    'blue_cards' => 0,
                ];
            }

            if ($typeId === 1) {
                $players[$playerId]['goals']++;
            } elseif ($typeId === 3) {
                $players[$playerId]['red_cards']++;
            } elseif ($typeId === 2) {
                $players[$playerId]['yellow_cards']++;
            } elseif ($typeId === 6) {
                $players[$playerId]['blue_cards']++;
            }
        }

        $names = $players === []
            ? collect()
            : DB::table('users')
                ->leftJoin('club_user', 'club_user.user_id', '=', 'users.id')
                ->leftJoin('clubs', 'clubs.id', '=', 'club_user.club_id')
                ->whereIn('users.id', array_keys($players))
                ->get(['users.id', 'users.name', 'clubs.logo'])
                ->keyBy(fn ($user) => (int) $user->id);

        $playerRows = collect($players)
            ->map(function (array $player) use ($names) {
                $person = $names->get($player['id']);

                return [
                    'id' => $player['id'],
                    'name' => $person->name ?? 'Unknown player',
                    'club_logo' => Logo::url($person?->logo),
                    'goals' => $player['goals'],
                    'yellow_cards' => $player['yellow_cards'],
                    'red_cards' => $player['red_cards'],
                    'blue_cards' => $player['blue_cards'],
                ];
            })
            ->sortBy([
                ['goals', 'desc'],
                ['name', 'asc'],
            ])
            ->values();

        return response()->json([
            'players' => $playerRows,
            'teams' => collect($totals)->sortBy([
                ['scored', 'desc'],
                ['conceded', 'desc'],
                ['name', 'asc'],
            ])->map(fn (array $team) => [
                'id' => $team['id'],
                'name' => $team['name'],
                'club_logo' => $team['club_logo'],
                'scored' => $team['scored'],
                'conceded' => $team['conceded'],
            ])->values(),
        ]);
    }

    public function addTeam(Request $request, int $tournament): JsonResponse
    {
        $record = DB::table('tournaments')->where('id', $tournament)->first(['id', 'date_start']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($request->user()?->is_admin, 403);

        if (! $this->hasNotStarted($record->date_start)) {
            return response()->json([
                'errors' => [
                    'team_id' => ['That event has already started.'],
                ],
            ], 422);
        }

        $data = $request->validate([
            'team_id' => [
                'required',
                'integer',
                'exists:teams,id',
                Rule::unique('tournament_teams', 'team_id')->where('tournament_id', $tournament),
            ],
        ]);

        DB::table('tournament_teams')->insert([
            'tournament_id' => $tournament,
            'team_id' => $data['team_id'],
            'active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $team = DB::table('teams')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('teams.id', $data['team_id'])
            ->first(['teams.id', 'teams.name', 'clubs.name as club_name']);

        return response()->json([
            'id' => (int) $team->id,
            'name' => $team->name,
            'club_name' => $team->club_name,
            'active' => true,
        ], 201);
    }

    public function storeRoster(Request $request, int $tournament, int $team): JsonResponse
    {
        $signedUp = $this->signedUpTeam($tournament, $team);

        if ($signedUp === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($this->canManageRoster($request->user(), $signedUp->admin_id === null ? null : (int) $signedUp->admin_id), 403);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        if ($signedUp->club_id === null || ! DB::table('club_user')->where('club_id', $signedUp->club_id)->where('user_id', $data['user_id'])->exists()) {
            return response()->json([
                'errors' => [
                    'user_id' => ['Choose a player from that club.'],
                ],
            ], 422);
        }

        if (DB::table('tournament_rosters')->where('tournament_id', $tournament)->where('user_id', $data['user_id'])->exists()) {
            return response()->json([
                'errors' => [
                    'user_id' => ['That player is already on a roster for this event.'],
                ],
            ], 422);
        }

        DB::table('tournament_rosters')->insert([
            'tournament_id' => $tournament,
            'team_id' => $team,
            'user_id' => (int) $data['user_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json($this->rostersFor($request, $tournament), 201);
    }

    public function destroyRoster(Request $request, int $tournament, int $team, int $user): JsonResponse
    {
        $signedUp = $this->signedUpTeam($tournament, $team);

        if ($signedUp === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($this->canManageRoster($request->user(), $signedUp->admin_id === null ? null : (int) $signedUp->admin_id), 403);

        $removed = DB::table('tournament_rosters')
            ->where('tournament_id', $tournament)
            ->where('team_id', $team)
            ->where('user_id', $user)
            ->delete();

        abort_unless($removed > 0, 404);

        return response()->json($this->rostersFor($request, $tournament));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'between:5,255', 'unique:tournaments,name'],
            'tournament_type' => ['required', 'integer', Rule::in([1, 2, 3])],
            'date_start' => ['required', 'date'],
            'date_end' => ['required', 'date', 'after_or_equal:date_start'],
            'logo' => Logo::rules(),
        ]);

        $logo = Logo::store($request, 'tournaments');

        $id = DB::table('tournaments')->insertGetId([
            'name' => $data['name'],
            'logo' => $logo,
            'tournament_type' => (int) $data['tournament_type'],
            'date_start' => $data['date_start'],
            'date_end' => $data['date_end'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $id,
            'name' => $data['name'],
            'logo' => Logo::url($logo),
            'tournament_type' => (int) $data['tournament_type'],
            'date_start' => substr((string) $data['date_start'], 0, 10),
            'date_end' => substr((string) $data['date_end'], 0, 10),
        ], 201);
    }

    public function update(Request $request, int $tournament): JsonResponse
    {
        $record = DB::table('tournaments')->where('id', $tournament)->first(['id', 'logo']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($request->user()?->is_admin, 403);

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'between:5,255',
                Rule::unique('tournaments', 'name')->ignore($tournament),
            ],
            'tournament_type' => ['required', 'integer', Rule::in([1, 2, 3])],
            'date_start' => ['required', 'date'],
            'date_end' => ['required', 'date', 'after_or_equal:date_start'],
            'logo' => Logo::rules(),
        ]);

        DB::table('tournaments')->where('id', $tournament)->update([
            'name' => $data['name'],
            'logo' => Logo::replace($request, 'tournaments', $record->logo),
            'tournament_type' => (int) $data['tournament_type'],
            'date_start' => $data['date_start'],
            'date_end' => $data['date_end'],
            'updated_at' => now(),
        ]);

        return response()->json(null, 204);
    }

    public function updateLogo(Request $request, int $tournament): JsonResponse
    {
        $record = DB::table('tournaments')->where('id', $tournament)->first(['id', 'logo']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($request->user()?->is_admin, 403);

        $request->validate([
            'logo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:2048'],
        ]);

        $logo = Logo::replace($request, 'tournaments', $record->logo);

        DB::table('tournaments')->where('id', $tournament)->update([
            'logo' => $logo,
            'updated_at' => now(),
        ]);

        return response()->json([
            'logo' => Logo::url($logo),
        ]);
    }

    public function showGame(Request $request, int $tournament, int $game): JsonResponse
    {
        $record = $this->gameQuery()
            ->where('games.id', $game)
            ->where('games.tournament_id', (string) $tournament)
            ->first();

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        $name = DB::table('tournaments')->where('id', $tournament)->value('name');

        return response()->json([
            'tournament' => [
                'id' => $tournament,
                'name' => $name,
            ],
            'game' => $this->gamePayload($record),
            'targetScore' => $this->gameOutcome($game)['target'],
            'canEdit' => (bool) $request->user()?->is_admin,
            'events' => $this->eventsFor($game),
            'players' => $request->user()?->is_admin
                ? $this->eventPlayers($tournament, (int) $record->team_a_id, (int) $record->team_b_id)
                : [],
        ]);
    }

    public function storeEvent(Request $request, int $tournament, int $game): JsonResponse
    {
        $record = DB::table('games')
            ->where('id', $game)
            ->where('tournament_id', (string) $tournament)
            ->first(['id', 'team_a_id', 'team_b_id', 'finished_at']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($request->user()?->is_admin, 403);

        if ($record->finished_at !== null) {
            return response()->json([
                'errors' => [
                    'type' => ['That game has finished.'],
                ],
            ], 422);
        }

        if ($request->input('player_id') === '') {
            $request->merge(['player_id' => null]);
        }

        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(['goal', 'card', 'timeout', 'flag_catch'])],
            'team_id' => ['required', 'integer', Rule::in([(int) $record->team_a_id, (int) $record->team_b_id])],
            'player_id' => ['nullable', 'integer', 'exists:users,id'],
            'card' => ['required_if:type,card', 'nullable', 'string', Rule::in(['yellow', 'red', 'blue'])],
            'minute' => ['required', 'integer', 'min:0', 'max:120'],
            'second' => ['required', 'integer', 'min:0', 'max:59'],
        ]);

        if ($data['type'] === 'flag_catch' && (int) $data['minute'] < self::FLAG_CATCH_MINUTE) {
            return response()->json([
                'errors' => [
                    'type' => ['The flag can only be caught after '.self::FLAG_CATCH_MINUTE.' minutes.'],
                ],
            ], 422);
        }

        if ($data['type'] === 'flag_catch' && $this->activeFlagCatch($game) !== null) {
            return response()->json([
                'errors' => [
                    'type' => ['The flag has already been caught.'],
                ],
            ], 422);
        }

        if ($data['type'] === 'timeout') {
            $data['player_id'] = null;
        }

        if ($data['player_id'] !== null && ! $this->playerBelongsToTeam($tournament, (int) $data['player_id'], (int) $data['team_id'])) {
            return response()->json([
                'errors' => [
                    'player_id' => ['Choose a player from that team.'],
                ],
            ], 422);
        }

        $id = DB::transaction(function () use ($game, $data) {
            $id = DB::table('game_events')->insertGetId([
                'game_id' => $game,
                'team_id' => (int) $data['team_id'],
                'player_id' => $data['player_id'] === null ? null : (int) $data['player_id'],
                'type_id' => $this->eventTypeId($data['type'], $data['card'] ?? null),
                'minute' => (int) $data['minute'],
                'second' => (int) $data['second'],
                'reverted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->settleGame($game);

            return $id;
        });

        $this->broadcastGame($tournament, $game);

        return response()->json($this->findEvent($id), 201);
    }

    public function destroyEvent(Request $request, int $tournament, int $game, int $event): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(
            DB::table('games')->where('id', $game)->where('tournament_id', (string) $tournament)->exists(),
            404,
        );

        $removed = DB::transaction(function () use ($game, $event) {
            $removed = DB::table('game_events')
                ->where('id', $event)
                ->where('game_id', $game)
                ->where('reverted', 0)
                ->update([
                    'reverted' => 1,
                    'updated_at' => now(),
                ]);

            if ($removed === 0) {
                return false;
            }

            // Removing a flag catch or a goal can reopen a finished game.
            $this->settleGame($game);

            return true;
        });

        abort_unless($removed, 404);

        $this->broadcastGame($tournament, $game);

        return response()->json(null, 204);
    }

    private function activeFlagCatch(int $game): ?object
    {
        return DB::table('game_events')
            ->where('game_id', $game)
            ->where('type_id', GameScores::FLAG_CATCH)
            ->where('reverted', 0)
            ->orderBy('id')
            ->first(['id', 'team_id']);
    }

    /**
     * A flag catch that puts the catching team ahead ends the game. Otherwise
     * the target is the other team's score at the catch plus 3, and the game
     * ends when either team reaches it.
     *
     * @return array{finished: bool, target: int|null}
     */
    private function gameOutcome(int $game): array
    {
        $catch = $this->activeFlagCatch($game);

        if ($catch === null) {
            return ['finished' => false, 'target' => null];
        }

        $teams = DB::table('games')->where('id', $game)->first(['team_a_id', 'team_b_id']);
        $catcher = (int) $catch->team_id;
        $other = $catcher === (int) $teams->team_a_id ? (int) $teams->team_b_id : (int) $teams->team_a_id;
        // shortcut: "score at the catch" means events entered before it, so a goal entered late with an earlier clock time counts after the catch.
        $atCatch = GameScores::forGames([$game], (int) $catch->id)[$game] ?? [];

        if (($atCatch[$catcher] ?? 0) > ($atCatch[$other] ?? 0)) {
            return ['finished' => true, 'target' => null];
        }

        $target = ($atCatch[$other] ?? 0) + 3;
        $now = GameScores::forGames([$game])[$game] ?? [];

        return [
            'finished' => max($now[$catcher] ?? 0, $now[$other] ?? 0) >= $target,
            'target' => $target,
        ];
    }

    /** Store whether the game has finished, based on its current events. */
    private function settleGame(int $game): void
    {
        $finished = $this->gameOutcome($game)['finished'];
        $stored = DB::table('games')->where('id', $game)->value('finished_at') !== null;

        if ($finished !== $stored) {
            DB::table('games')->where('id', $game)->update([
                'finished_at' => $finished ? now() : null,
                'updated_at' => now(),
            ]);
        }
    }

    public function storeGame(Request $request, int $tournament): JsonResponse
    {
        $record = DB::table('tournaments')->where('id', $tournament)->first(['id', 'date_end']);

        if ($record === null) {
            abort(404);
        }

        abort_unless($request->user()?->is_admin, 403);

        if (! $this->hasNotEnded($record->date_end)) {
            return response()->json([
                'errors' => [
                    'start_time' => ['That event has already ended.'],
                ],
            ], 422);
        }

        $data = $this->validatedGame($request, $tournament);

        $id = DB::table('games')->insertGetId([
            'tournament_id' => (string) $tournament,
            'team_a_id' => $data['team_a_id'],
            'team_b_id' => $data['team_b_id'],
            'start_time' => $data['start_time'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json($this->findGame($id), 201);
    }

    public function updateGame(Request $request, int $tournament, int $game): JsonResponse
    {
        abort_unless(DB::table('tournaments')->where('id', $tournament)->exists(), 404);
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(
            DB::table('games')->where('id', $game)->where('tournament_id', (string) $tournament)->exists(),
            404,
        );

        if (DB::table('games')->where('id', $game)->whereNotNull('started_at')->exists()) {
            return response()->json([
                'errors' => ['start_time' => ['This game has started, so it can no longer be edited.']],
            ], 422);
        }

        $data = $this->validatedGame($request, $tournament);

        DB::table('games')->where('id', $game)->update([
            'team_a_id' => $data['team_a_id'],
            'team_b_id' => $data['team_b_id'],
            'start_time' => $data['start_time'],
            'updated_at' => now(),
        ]);

        return response()->json($this->findGame($game));
    }

    public function updateClock(Request $request, int $tournament, int $game): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(
            DB::table('games')->where('id', $game)->where('tournament_id', (string) $tournament)->exists(),
            404,
        );

        $data = $request->validate([
            'elapsed' => ['required', 'integer', 'min:0', 'max:'.GameClock::MAX_MS],
            'running' => ['required', 'boolean'],
        ]);

        DB::table('games')->where('id', $game)->update([
            'clock_elapsed' => $data['elapsed'],
            'clock_started_ms' => $data['running'] ? GameClock::nowMs() : null,
        ]);

        if ($data['running']) {
            // The first start locks the fixture; later starts keep the original time.
            DB::table('games')->where('id', $game)->whereNull('started_at')->update(['started_at' => now()]);
        }

        $this->broadcastGame($tournament, $game);

        return response()->json(null, 204);
    }

    /** Push the game's clock and score to everyone watching the tournament. Call after commit. */
    private function broadcastGame(int $tournament, int $game): void
    {
        $row = DB::table('games')->where('id', $game)->first();
        $scores = GameScores::forGames([$game])[$game] ?? [];

        // The change is saved either way; a down websocket server only costs the live update.
        rescue(fn () => GameUpdated::dispatch($tournament, [
            'game_id' => $game,
            'started' => $row->started_at !== null,
            'finished' => $row->finished_at !== null,
            'clock' => GameClock::payload($row),
            'team_a_score' => $scores[(int) $row->team_a_id] ?? 0,
            'team_b_score' => $scores[(int) $row->team_b_id] ?? 0,
            'flag_catch_team_id' => $this->activeFlagCatch($game)?->team_id,
        ]));
    }

    public function destroyGame(Request $request, int $tournament, int $game): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $removed = DB::table('games')
            ->where('id', $game)
            ->where('tournament_id', (string) $tournament)
            ->delete();

        abort_unless($removed > 0, 404);

        return response()->json(null, 204);
    }

    private function canAddTeams(mixed $dateStart, Request $request): bool
    {
        return (bool) $request->user()?->is_admin && $this->hasNotStarted($dateStart);
    }

    private function signedUpTeam(int $tournament, int $team): ?object
    {
        return DB::table('tournament_teams')
            ->join('teams', 'teams.id', '=', 'tournament_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('tournament_teams.tournament_id', $tournament)
            ->where('teams.id', $team)
            ->first(['teams.id', 'teams.club_id', 'clubs.admin_id']);
    }

    private function canManageRoster(mixed $user, ?int $adminId): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->is_admin) {
            return true;
        }

        return $adminId !== null && $adminId === (int) $user->id;
    }

    private function rostersFor(Request $request, int $tournament)
    {
        $teams = DB::table('tournament_teams')
            ->join('teams', 'teams.id', '=', 'tournament_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('tournament_teams.tournament_id', $tournament)
            ->orderBy('teams.name')
            ->get(['teams.id', 'teams.name', 'teams.club_id', 'clubs.name as club_name', 'clubs.logo as club_logo', 'clubs.admin_id']);

        $rosterRows = DB::table('tournament_rosters')
            ->join('users', 'users.id', '=', 'tournament_rosters.user_id')
            ->where('tournament_rosters.tournament_id', $tournament)
            ->orderBy('users.name')
            ->get(['tournament_rosters.team_id', 'users.id', 'users.name']);

        $playersByTeam = [];
        $taken = [];

        foreach ($rosterRows as $row) {
            $playersByTeam[(int) $row->team_id][] = [
                'id' => (int) $row->id,
                'name' => $row->name,
            ];
            $taken[(int) $row->id] = true;
        }

        $membersByClub = [];
        $clubIds = $teams->pluck('club_id')->filter()->unique()->values()->all();

        if ($clubIds !== []) {
            foreach (DB::table('club_user')
                ->join('users', 'users.id', '=', 'club_user.user_id')
                ->whereIn('club_user.club_id', $clubIds)
                ->orderBy('users.name')
                ->get(['club_user.club_id', 'users.id', 'users.name']) as $member) {
                $membersByClub[(int) $member->club_id][] = $member;
            }
        }

        return $teams->map(function ($team) use ($request, $playersByTeam, $taken, $membersByClub) {
            $canManage = $this->canManageRoster($request->user(), $team->admin_id === null ? null : (int) $team->admin_id);
            $available = [];

            if ($canManage && $team->club_id !== null) {
                foreach ($membersByClub[(int) $team->club_id] ?? [] as $member) {
                    if (isset($taken[(int) $member->id])) {
                        continue;
                    }

                    $available[] = [
                        'id' => (int) $member->id,
                        'name' => $member->name,
                    ];
                }
            }

            return [
                'team_id' => (int) $team->id,
                'team_name' => $team->name,
                'club_name' => $team->club_name,
                'club_logo' => Logo::url($team->club_logo),
                'canManage' => $canManage,
                'players' => $playersByTeam[(int) $team->id] ?? [],
                'available' => $available,
            ];
        })->values();
    }

    private function hasNotStarted(mixed $dateStart): bool
    {
        return Carbon::parse(substr((string) $dateStart, 0, 10))
            ->startOfDay()
            ->greaterThanOrEqualTo(now()->startOfDay());
    }

    private function hasNotEnded(mixed $dateEnd): bool
    {
        return Carbon::parse(substr((string) $dateEnd, 0, 10))
            ->startOfDay()
            ->greaterThanOrEqualTo(now()->startOfDay());
    }

    /**
     * @return array{team_a_id: int, team_b_id: int, start_time: string}
     */
    private function validatedGame(Request $request, int $tournament): array
    {
        $signedUp = Rule::exists('tournament_teams', 'team_id')->where('tournament_id', $tournament);
        $data = $request->validate([
            'team_a_id' => ['required', 'integer', 'different:team_b_id', $signedUp],
            'team_b_id' => ['required', 'integer', 'different:team_a_id', $signedUp],
            'start_time' => ['required', 'date'],
        ]);

        return [
            'team_a_id' => (int) $data['team_a_id'],
            'team_b_id' => (int) $data['team_b_id'],
            'start_time' => Carbon::parse($data['start_time'])->format('Y-m-d H:i:s'),
        ];
    }

    private function eventsFor(int $game)
    {
        return $this->eventQuery()
            ->where('game_events.game_id', $game)
            ->where('game_events.reverted', 0)
            ->orderBy('game_events.minute')
            ->orderBy('game_events.second')
            ->orderBy('game_events.id')
            ->get()
            ->map(fn ($event) => $this->eventPayload($event))
            ->values();
    }

    private function findEvent(int $event): array
    {
        return $this->eventPayload($this->eventQuery()->where('game_events.id', $event)->first());
    }

    private function eventQuery()
    {
        return DB::table('game_events')
            ->join('teams', 'teams.id', '=', 'game_events.team_id')
            ->leftJoin('users', 'users.id', '=', 'game_events.player_id')
            ->select([
                'game_events.id',
                'game_events.type_id',
                'game_events.team_id',
                'game_events.player_id',
                'game_events.minute',
                'game_events.second',
                'game_events.created_at',
                'teams.name as team_name',
                'users.name as player_name',
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function eventPayload(object $event): array
    {
        $kind = $this->eventKind((int) $event->type_id);

        return [
            'id' => (int) $event->id,
            'type' => $kind['type'],
            'card' => $kind['card'],
            'team_id' => (int) $event->team_id,
            'team_name' => $event->team_name,
            'player_id' => $event->player_id === null ? null : (int) $event->player_id,
            'player_name' => $event->player_name,
            'minute' => (int) $event->minute,
            'second' => (int) $event->second,
            // When the event was entered, as an ISO timestamp the browser can
            // show in the viewer's local time.
            'recorded_at' => $event->created_at === null
                ? null
                : Carbon::parse($event->created_at, config('app.timezone'))->toIso8601String(),
        ];
    }

    private function eventTypeId(string $type, ?string $card): int
    {
        return match ($type) {
            'goal' => 1,
            'card' => match ($card) {
                'red' => 3,
                'blue' => 6,
                default => 2,
            },
            'flag_catch' => 5,
            default => 4,
        };
    }

    /**
     * @return array{type: string, card: string|null}
     */
    private function eventKind(int $typeId): array
    {
        return match ($typeId) {
            1 => ['type' => 'goal', 'card' => null],
            3 => ['type' => 'card', 'card' => 'red'],
            4 => ['type' => 'timeout', 'card' => null],
            5 => ['type' => 'flag_catch', 'card' => null],
            6 => ['type' => 'card', 'card' => 'blue'],
            default => ['type' => 'card', 'card' => 'yellow'],
        };
    }

    private function eventPlayers(int $tournament, int $teamA, int $teamB)
    {
        return DB::table('tournament_rosters')
            ->join('users', 'users.id', '=', 'tournament_rosters.user_id')
            ->where('tournament_rosters.tournament_id', $tournament)
            ->whereIn('tournament_rosters.team_id', [$teamA, $teamB])
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'tournament_rosters.team_id'])
            ->map(fn ($player) => [
                'id' => (int) $player->id,
                'name' => $player->name,
                'team_id' => (int) $player->team_id,
            ])
            ->values();
    }

    private function playerBelongsToTeam(int $tournament, int $player, int $team): bool
    {
        return DB::table('tournament_rosters')
            ->where('tournament_id', $tournament)
            ->where('team_id', $team)
            ->where('user_id', $player)
            ->exists();
    }

    private function gamesFor(int $tournament)
    {
        $games = $this->gameQuery()
            ->where('games.tournament_id', (string) $tournament)
            ->orderBy('games.start_time')
            ->orderBy('games.id')
            ->get();
        $counts = $this->goalCounts($games->pluck('id')->all());

        return $games
            ->map(fn ($game) => $this->gamePayload($game, $counts[(int) $game->id] ?? []))
            ->values();
    }

    private function findGame(int $game): array
    {
        $record = $this->gameQuery()->where('games.id', $game)->first();
        $counts = $this->goalCounts([(int) $record->id]);

        return $this->gamePayload($record, $counts[(int) $record->id] ?? []);
    }

    /**
     * @param  array<int, int>  $gameIds
     * @return array<int, array<int, int>>
     */
    private function goalCounts(array $gameIds): array
    {
        // Points, not just goals: a flag catch is worth 3.
        return GameScores::forGames($gameIds);
    }

    private function gameQuery()
    {
        return DB::table('games')
            ->join('teams as team_a', 'team_a.id', '=', 'games.team_a_id')
            ->join('teams as team_b', 'team_b.id', '=', 'games.team_b_id')
            ->leftJoin('clubs as club_a', 'club_a.id', '=', 'team_a.club_id')
            ->leftJoin('clubs as club_b', 'club_b.id', '=', 'team_b.club_id')
            ->select([
                'games.id',
                'games.start_time',
                'games.started_at',
                'games.clock_elapsed',
                'games.clock_started_ms',
                'games.finished_at',
                'team_a.id as team_a_id',
                'team_a.name as team_a_name',
                'club_a.name as club_a_name',
                'club_a.logo as club_a_logo',
                'team_b.id as team_b_id',
                'team_b.name as team_b_name',
                'club_b.name as club_b_name',
                'club_b.logo as club_b_logo',
            ])
            ->selectSub(GameScores::flagCatcherQuery(), 'flag_catch_team_id');
    }

    /**
     * @param  array<int, int>  $goals
     * @return array<string, mixed>
     */
    private function gamePayload(object $game, array $goals = []): array
    {
        $start = Carbon::parse($game->start_time);

        return [
            'id' => (int) $game->id,
            'start_time' => $start->format('Y-m-d\TH:i'),
            'started' => $game->started_at !== null,
            'clock' => GameClock::payload($game),
            'finished' => $game->finished_at !== null,
            'team_a_score' => $goals[(int) $game->team_a_id] ?? 0,
            'team_b_score' => $goals[(int) $game->team_b_id] ?? 0,
            'flag_catch_team_id' => $game->flag_catch_team_id === null ? null : (int) $game->flag_catch_team_id,
            'team_a' => [
                'id' => (int) $game->team_a_id,
                'name' => $game->team_a_name,
                'club_name' => $game->club_a_name,
                'club_logo' => Logo::url($game->club_a_logo),
            ],
            'team_b' => [
                'id' => (int) $game->team_b_id,
                'name' => $game->team_b_name,
                'club_name' => $game->club_b_name,
                'club_logo' => Logo::url($game->club_b_logo),
            ],
        ];
    }
}
