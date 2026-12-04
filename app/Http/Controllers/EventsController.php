<?php

namespace App\Http\Controllers;

use App\Events\GameUpdated;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\Team;
use App\Models\User;
use App\Support\GameClock;
use App\Support\GameScores;
use App\Support\Logo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EventsController extends Controller
{
    /** Game minute from which a flag catch can be recorded. */
    private const FLAG_CATCH_MINUTE = 20;

    public function index(Request $request): JsonResponse
    {
        $events = Event::orderByDesc('date_start')
            ->orderBy('name')
            ->get(['id', 'name', 'logo', 'event_type', 'date_start', 'date_end'])
            ->map(fn ($event) => [
                'id' => (int) $event->id,
                'name' => $event->name,
                'logo' => Logo::url($event->logo),
                'event_type' => (int) $event->event_type,
                'date_start' => substr((string) $event->date_start, 0, 10),
                'date_end' => substr((string) $event->date_end, 0, 10),
            ])
            ->values();

        return response()->json([
            'events' => $events,
            'canCreate' => (bool) $request->user()?->is_admin,
        ]);
    }

    public function show(Request $request, int $event): JsonResponse
    {
        $record = Event::where('id', $event)
            ->first(['id', 'name', 'logo', 'event_type', 'date_start', 'date_end']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        $canAddTeams = $this->canAddTeams($record->date_start, $request);
        $canAddGames = (bool) $request->user()?->is_admin && $this->hasNotEnded($record->date_end);

        $teams = EventTeam::join('teams', 'teams.id', '=', 'event_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('event_teams.event_id', $event)
            ->orderBy('teams.name')
            ->get([
                'teams.id',
                'teams.name',
                'clubs.name as club_name',
                'event_teams.active',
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
            $available = Team::leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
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
            'event' => [
                'id' => (int) $record->id,
                'name' => $record->name,
                'logo' => Logo::url($record->logo),
                'event_type' => (int) $record->event_type,
                'date_start' => substr((string) $record->date_start, 0, 10),
                'date_end' => substr((string) $record->date_end, 0, 10),
            ],
            'teams' => $teams,
            'canEdit' => (bool) $request->user()?->is_admin,
            'canAddTeams' => $canAddTeams,
            'canAddGames' => $canAddGames,
            'availableTeams' => $availableTeams,
            'games' => $this->gamesFor($event),
            'rosters' => $this->rostersFor($request, $event),
        ]);
    }

    public function stats(int $event): JsonResponse
    {
        $record = Event::where('id', $event)->first(['id']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        $teams = EventTeam::join('teams', 'teams.id', '=', 'event_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('event_teams.event_id', $event)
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

        $games = Game::where('event_id', (string) $event)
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

        $gameEvents = GameEvent::join('games', 'games.id', '=', 'game_events.game_id')
            ->where('games.event_id', (string) $event)
            ->where('game_events.reverted', 0)
            ->whereIn('game_events.type_id', [GameEvent::GOAL, GameEvent::YELLOW_CARD, GameEvent::RED_CARD, GameEvent::BLUE_CARD])
            ->get([
                'game_events.player_id',
                'game_events.type_id',
            ]);

        $players = [];

        foreach ($gameEvents as $gameEvent) {
            $typeId = (int) $gameEvent->type_id;

            if ($gameEvent->player_id === null) {
                continue;
            }

            $playerId = (int) $gameEvent->player_id;

            if (! isset($players[$playerId])) {
                $players[$playerId] = [
                    'id' => $playerId,
                    'goals' => 0,
                    'yellow_cards' => 0,
                    'red_cards' => 0,
                    'blue_cards' => 0,
                ];
            }

            if ($typeId === GameEvent::GOAL) {
                $players[$playerId]['goals']++;
            } elseif ($typeId === GameEvent::RED_CARD) {
                $players[$playerId]['red_cards']++;
            } elseif ($typeId === GameEvent::YELLOW_CARD) {
                $players[$playerId]['yellow_cards']++;
            } elseif ($typeId === GameEvent::BLUE_CARD) {
                $players[$playerId]['blue_cards']++;
            }
        }

        $names = $players === []
            ? collect()
            : User::leftJoin('club_user', 'club_user.user_id', '=', 'users.id')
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

    public function addTeam(Request $request, int $event): JsonResponse
    {
        $record = Event::where('id', $event)->first(['id', 'date_start']);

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
                Rule::unique('event_teams', 'team_id')->where('event_id', $event),
            ],
        ]);

        EventTeam::create([
            'event_id' => $event,
            'team_id' => $data['team_id'],
            'active' => 1,
        ]);

        $team = Team::leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('teams.id', $data['team_id'])
            ->first(['teams.id', 'teams.name', 'clubs.name as club_name']);

        return response()->json([
            'id' => (int) $team->id,
            'name' => $team->name,
            'club_name' => $team->club_name,
            'active' => true,
        ], 201);
    }

    public function storeRoster(Request $request, int $event, int $team): JsonResponse
    {
        $signedUp = $this->signedUpTeam($event, $team);

        if ($signedUp === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($this->canManageRoster($request->user(), $signedUp->admin_id === null ? null : (int) $signedUp->admin_id), 403);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'shirt_number' => $this->shirtNumberRules($event, $team),
        ]);

        if ($signedUp->club_id === null || ! ClubUser::where('club_id', $signedUp->club_id)->where('user_id', $data['user_id'])->exists()) {
            return response()->json([
                'errors' => [
                    'user_id' => ['Choose a player from that club.'],
                ],
            ], 422);
        }

        if (EventRoster::where('event_id', $event)->where('user_id', $data['user_id'])->exists()) {
            return response()->json([
                'errors' => [
                    'user_id' => ['That player is already on a roster for this event.'],
                ],
            ], 422);
        }

        EventRoster::create([
            'event_id' => $event,
            'team_id' => $team,
            'user_id' => (int) $data['user_id'],
            'shirt_number' => $data['shirt_number'] ?? null,
        ]);

        return response()->json($this->rostersFor($request, $event), 201);
    }

    public function updateRoster(Request $request, int $event, int $team, int $user): JsonResponse
    {
        $signedUp = $this->signedUpTeam($event, $team);

        if ($signedUp === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($this->canManageRoster($request->user(), $signedUp->admin_id === null ? null : (int) $signedUp->admin_id), 403);

        $entry = EventRoster::where('event_id', $event)
            ->where('team_id', $team)
            ->where('user_id', $user);

        abort_unless($entry->exists(), 404);

        $data = $request->validate([
            'shirt_number' => $this->shirtNumberRules($event, $team, $user),
        ]);

        $entry->update(['shirt_number' => $data['shirt_number'] ?? null]);

        return response()->json($this->rostersFor($request, $event));
    }

    /** A shirt number is optional, and unique within a team's roster for the event. */
    private function shirtNumberRules(int $event, int $team, ?int $user = null): array
    {
        return [
            'nullable',
            'integer',
            'min:0',
            'max:99',
            Rule::unique('event_rosters', 'shirt_number')
                ->where('event_id', $event)
                ->where('team_id', $team)
                ->ignore($user, 'user_id'),
        ];
    }

    public function destroyRoster(Request $request, int $event, int $team, int $user): JsonResponse
    {
        $signedUp = $this->signedUpTeam($event, $team);

        if ($signedUp === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($this->canManageRoster($request->user(), $signedUp->admin_id === null ? null : (int) $signedUp->admin_id), 403);

        $removed = EventRoster::where('event_id', $event)
            ->where('team_id', $team)
            ->where('user_id', $user)
            ->delete();

        abort_unless($removed > 0, 404);

        return response()->json($this->rostersFor($request, $event));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'between:5,255', 'unique:events,name'],
            'event_type' => ['required', 'integer', Rule::in([1, 2, 3])],
            'date_start' => ['required', 'date'],
            'date_end' => ['required', 'date', 'after_or_equal:date_start'],
            'logo' => Logo::rules(),
        ]);

        $logo = Logo::store($request, 'events');

        $id = Event::create([
            'name' => $data['name'],
            'logo' => $logo,
            'event_type' => (int) $data['event_type'],
            'date_start' => $data['date_start'],
            'date_end' => $data['date_end'],
        ])->id;

        return response()->json([
            'id' => $id,
            'name' => $data['name'],
            'logo' => Logo::url($logo),
            'event_type' => (int) $data['event_type'],
            'date_start' => substr((string) $data['date_start'], 0, 10),
            'date_end' => substr((string) $data['date_end'], 0, 10),
        ], 201);
    }

    public function update(Request $request, int $event): JsonResponse
    {
        $record = Event::where('id', $event)->first(['id', 'logo']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($request->user()?->is_admin, 403);

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'between:5,255',
                Rule::unique('events', 'name')->ignore($event),
            ],
            'event_type' => ['required', 'integer', Rule::in([1, 2, 3])],
            'date_start' => ['required', 'date'],
            'date_end' => ['required', 'date', 'after_or_equal:date_start'],
            'logo' => Logo::rules(),
        ]);

        Event::where('id', $event)->update([
            'name' => $data['name'],
            'logo' => Logo::replace($request, 'events', $record->logo),
            'event_type' => (int) $data['event_type'],
            'date_start' => $data['date_start'],
            'date_end' => $data['date_end'],
        ]);

        return response()->json(null, 204);
    }

    public function updateLogo(Request $request, int $event): JsonResponse
    {
        $record = Event::where('id', $event)->first(['id', 'logo']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        abort_unless($request->user()?->is_admin, 403);

        $request->validate([
            'logo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:2048'],
        ]);

        $logo = Logo::replace($request, 'events', $record->logo);

        Event::where('id', $event)->update([
            'logo' => $logo,
        ]);

        return response()->json([
            'logo' => Logo::url($logo),
        ]);
    }

    public function showGame(Request $request, int $event, int $game): JsonResponse
    {
        $record = $this->gameQuery()
            ->where('games.id', $game)
            ->where('games.event_id', (string) $event)
            ->first();

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        $name = Event::where('id', $event)->value('name');

        return response()->json([
            'event' => [
                'id' => $event,
                'name' => $name,
            ],
            'game' => $this->gamePayload($record),
            'targetScore' => $this->gameOutcome($game)['target'],
            'canEdit' => (bool) $request->user()?->is_admin,
            'gameEvents' => $this->gameEventsFor($game),
            'players' => $request->user()?->is_admin
                ? $this->gamePlayers($event, (int) $record->team_a_id, (int) $record->team_b_id)
                : [],
        ]);
    }

    public function storeGameEvent(Request $request, int $event, int $game): JsonResponse
    {
        $record = Game::where('id', $game)
            ->where('event_id', (string) $event)
            ->first(['id', 'team_a_id', 'team_b_id', 'finished_at', 'clock_run_ms', 'clock_started_ms']);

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

        $entry = $data['player_id'] === null
            ? null
            : $this->rosterEntry($event, (int) $data['team_id'], 'user_id', (int) $data['player_id']);

        if ($data['player_id'] !== null && $entry === null) {
            return response()->json([
                'errors' => [
                    'player_id' => ['Choose a player from that team.'],
                ],
            ], 422);
        }

        $id = DB::transaction(function () use ($game, $data, $entry, $record) {
            $id = GameEvent::create([
                'game_id' => $game,
                'team_id' => (int) $data['team_id'],
                'player_id' => $entry === null ? null : (int) $entry->user_id,
                'shirt_number' => $entry?->shirt_number,
                'type_id' => $this->gameEventTypeId($data['type'], $data['card'] ?? null),
                'minute' => (int) $data['minute'],
                'second' => (int) $data['second'],
                'run_second' => intdiv(GameClock::runMs($record), 1000),
                'reverted' => 0,
            ])->id;

            $this->settleGame($game);

            return $id;
        });

        $this->broadcastGame($event, $game);

        return response()->json($this->findGameEvent($id), 201);
    }

    /**
     * Change who an event is credited to, and a card's reason. A shirt number
     * that matches the team's roster picks that player; otherwise the number
     * and a typed name are kept for a player who isn't on the roster.
     */
    public function updateGameEvent(Request $request, int $event, int $game, int $gameEvent): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $record = $this->liveGameEvent($event, $game, $gameEvent);

        abort_if($record === null, 404);

        if ((int) $record->type_id === GameEvent::TIMEOUT) {
            return response()->json([
                'errors' => [
                    'player_id' => ['A timeout is not credited to a player.'],
                ],
            ], 422);
        }

        $data = $request->validate([
            'player_id' => ['nullable', 'integer'],
            'shirt_number' => ['nullable', 'integer', 'min:0', 'max:99'],
            'player_name' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $team = (int) $record->team_id;
        $playerId = $data['player_id'] ?? null;
        $shirt = $data['shirt_number'] ?? null;
        $entry = match (true) {
            $playerId !== null => $this->rosterEntry($event, $team, 'user_id', (int) $playerId),
            $shirt !== null => $this->rosterEntry($event, $team, 'shirt_number', (int) $shirt),
            default => null,
        };

        if ($playerId !== null && $entry === null) {
            return response()->json([
                'errors' => [
                    'player_id' => ['Choose a player from that team.'],
                ],
            ], 422);
        }

        GameEvent::where('id', $gameEvent)->update([
            ...($entry === null
                ? ['player_id' => null, 'shirt_number' => $shirt, 'player_name' => $data['player_name'] ?? null]
                // A rostered player's own name and number win over anything typed.
                : ['player_id' => (int) $entry->user_id, 'shirt_number' => $entry->shirt_number ?? $shirt, 'player_name' => null]),
            'reason' => in_array((int) $record->type_id, GameEvent::CARDS, true) ? ($data['reason'] ?? null) : null,
        ]);

        return response()->json($this->findGameEvent($gameEvent));
    }

    /** End a card's timer now, stamped with the game's run time. */
    public function releaseCard(Request $request, int $event, int $game, int $gameEvent): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $record = $this->liveGameEvent($event, $game, $gameEvent);

        abort_unless($record !== null && in_array((int) $record->type_id, GameEvent::CARDS, true), 404);

        $clock = Game::where('id', $game)->first(['clock_run_ms', 'clock_started_ms']);

        // The first release counts; pressing it again changes nothing.
        GameEvent::where('id', $gameEvent)
            ->whereNull('released_second')
            ->update(['released_second' => intdiv(GameClock::runMs($clock), 1000)]);

        return response()->json(null, 204);
    }

    /** A game event that hasn't been removed, checked to belong to this event's game. */
    private function liveGameEvent(int $event, int $game, int $gameEvent): ?GameEvent
    {
        return GameEvent::join('games', 'games.id', '=', 'game_events.game_id')
            ->where('game_events.id', $gameEvent)
            ->where('game_events.game_id', $game)
            ->where('games.event_id', (string) $event)
            ->where('game_events.reverted', 0)
            ->first(['game_events.team_id', 'game_events.type_id']);
    }

    public function destroyGameEvent(Request $request, int $event, int $game, int $gameEvent): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(
            Game::where('id', $game)->where('event_id', (string) $event)->exists(),
            404,
        );

        $removed = DB::transaction(function () use ($game, $gameEvent) {
            $removed = GameEvent::where('id', $gameEvent)
                ->where('game_id', $game)
                ->where('reverted', 0)
                ->update([
                    'reverted' => 1,
                ]);

            if ($removed === 0) {
                return false;
            }

            // Removing a flag catch or a goal can reopen a finished game.
            $this->settleGame($game);

            return true;
        });

        abort_unless($removed, 404);

        $this->broadcastGame($event, $game);

        return response()->json(null, 204);
    }

    private function activeFlagCatch(int $game): ?object
    {
        return GameEvent::where('game_id', $game)
            ->where('type_id', GameEvent::FLAG_CATCH)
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

        $teams = Game::where('id', $game)->first(['team_a_id', 'team_b_id']);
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
        $stored = Game::where('id', $game)->value('finished_at') !== null;

        if ($finished !== $stored) {
            Game::where('id', $game)->update([
                'finished_at' => $finished ? now() : null,
            ]);
        }
    }

    public function storeGame(Request $request, int $event): JsonResponse
    {
        $record = Event::where('id', $event)->first(['id', 'date_end']);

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

        $data = $this->validatedGame($request, $event);

        $id = Game::create([
            'event_id' => (string) $event,
            'team_a_id' => $data['team_a_id'],
            'team_b_id' => $data['team_b_id'],
            'start_time' => $data['start_time'],
        ])->id;

        return response()->json($this->findGame($id), 201);
    }

    public function updateGame(Request $request, int $event, int $game): JsonResponse
    {
        abort_unless(Event::where('id', $event)->exists(), 404);
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(
            Game::where('id', $game)->where('event_id', (string) $event)->exists(),
            404,
        );

        if (Game::where('id', $game)->whereNotNull('started_at')->exists()) {
            return response()->json([
                'errors' => ['start_time' => ['This game has started, so it can no longer be edited.']],
            ], 422);
        }

        $data = $this->validatedGame($request, $event);

        Game::where('id', $game)->update([
            'team_a_id' => $data['team_a_id'],
            'team_b_id' => $data['team_b_id'],
            'start_time' => $data['start_time'],
        ]);

        return response()->json($this->findGame($game));
    }

    public function updateClock(Request $request, int $event, int $game): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        $record = Game::where('id', $game)
            ->where('event_id', (string) $event)
            ->first(['clock_run_ms', 'clock_started_ms']);
        abort_unless($record !== null, 404);

        $data = $request->validate([
            'elapsed' => ['required', 'integer', 'min:0', 'max:'.GameClock::MAX_MS],
            'running' => ['required', 'boolean'],
        ]);

        Game::where('id', $game)->update([
            'clock_elapsed' => $data['elapsed'],
            // Bank the run so far; the elapsed time sent can be nudged, this can't.
            'clock_run_ms' => GameClock::runMs($record),
            'clock_started_ms' => $data['running'] ? GameClock::nowMs() : null,
        ]);

        if ($data['running']) {
            // The first start locks the fixture; later starts keep the original time.
            Game::where('id', $game)->whereNull('started_at')->update(['started_at' => now()]);
        }

        $this->broadcastGame($event, $game);

        return response()->json(null, 204);
    }

    /** Push the game's clock and score to everyone watching the event. Call after commit. */
    private function broadcastGame(int $event, int $game): void
    {
        $row = Game::find($game);
        $scores = GameScores::forGames([$game])[$game] ?? [];

        // The change is saved either way; a down websocket server only costs the live update.
        rescue(fn () => GameUpdated::dispatch($event, [
            'game_id' => $game,
            'started' => $row->started_at !== null,
            'finished' => $row->finished_at !== null,
            'clock' => GameClock::payload($row),
            'team_a_score' => $scores[(int) $row->team_a_id] ?? 0,
            'team_b_score' => $scores[(int) $row->team_b_id] ?? 0,
            'flag_catch_team_id' => $this->activeFlagCatch($game)?->team_id,
        ]));
    }

    public function destroyGame(Request $request, int $event, int $game): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $removed = Game::where('id', $game)
            ->where('event_id', (string) $event)
            ->delete();

        abort_unless($removed > 0, 404);

        return response()->json(null, 204);
    }

    private function canAddTeams(mixed $dateStart, Request $request): bool
    {
        return (bool) $request->user()?->is_admin && $this->hasNotStarted($dateStart);
    }

    private function signedUpTeam(int $event, int $team): ?object
    {
        return EventTeam::join('teams', 'teams.id', '=', 'event_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('event_teams.event_id', $event)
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

    private function rostersFor(Request $request, int $event)
    {
        $teams = EventTeam::join('teams', 'teams.id', '=', 'event_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('event_teams.event_id', $event)
            ->orderBy('teams.name')
            ->get(['teams.id', 'teams.name', 'teams.club_id', 'clubs.name as club_name', 'clubs.logo as club_logo', 'clubs.admin_id']);

        $rosterRows = EventRoster::join('users', 'users.id', '=', 'event_rosters.user_id')
            ->where('event_rosters.event_id', $event)
            ->orderBy('users.name')
            ->get(['event_rosters.team_id', 'event_rosters.shirt_number', 'users.id', 'users.name']);

        $playersByTeam = [];
        $taken = [];

        foreach ($rosterRows as $row) {
            $playersByTeam[(int) $row->team_id][] = [
                'id' => (int) $row->id,
                'name' => $row->name,
                'shirt_number' => $row->shirt_number === null ? null : (int) $row->shirt_number,
            ];
            $taken[(int) $row->id] = true;
        }

        $membersByClub = [];
        $clubIds = $teams->pluck('club_id')->filter()->unique()->values()->all();

        if ($clubIds !== []) {
            foreach (ClubUser::join('users', 'users.id', '=', 'club_user.user_id')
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
    private function validatedGame(Request $request, int $event): array
    {
        $signedUp = Rule::exists('event_teams', 'team_id')->where('event_id', $event);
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

    private function gameEventsFor(int $game)
    {
        return $this->gameEventQuery()
            ->where('game_events.game_id', $game)
            ->where('game_events.reverted', 0)
            ->orderBy('game_events.minute')
            ->orderBy('game_events.second')
            ->orderBy('game_events.id')
            ->get()
            ->map(fn ($gameEvent) => $this->gameEventPayload($gameEvent))
            ->values();
    }

    private function findGameEvent(int $gameEvent): array
    {
        return $this->gameEventPayload($this->gameEventQuery()->where('game_events.id', $gameEvent)->first());
    }

    private function gameEventQuery()
    {
        return GameEvent::query()
            ->join('teams', 'teams.id', '=', 'game_events.team_id')
            ->leftJoin('users', 'users.id', '=', 'game_events.player_id')
            ->select([
                'game_events.id',
                'game_events.type_id',
                'game_events.team_id',
                'game_events.player_id',
                'game_events.shirt_number',
                'game_events.player_name as entered_name',
                'game_events.reason',
                'game_events.released_second',
                'game_events.run_second',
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
    private function gameEventPayload(object $gameEvent): array
    {
        $kind = $this->gameEventKind((int) $gameEvent->type_id);

        return [
            'id' => (int) $gameEvent->id,
            'type' => $kind['type'],
            'card' => $kind['card'],
            'team_id' => (int) $gameEvent->team_id,
            'team_name' => $gameEvent->team_name,
            'player_id' => $gameEvent->player_id === null ? null : (int) $gameEvent->player_id,
            'player_name' => $gameEvent->player_name ?? $gameEvent->entered_name,
            'shirt_number' => $gameEvent->shirt_number === null ? null : (int) $gameEvent->shirt_number,
            'reason' => $gameEvent->reason,
            'released_second' => $gameEvent->released_second === null ? null : (int) $gameEvent->released_second,
            'run_second' => (int) $gameEvent->run_second,
            'minute' => (int) $gameEvent->minute,
            'second' => (int) $gameEvent->second,
            // When the event was entered, as an ISO timestamp the browser can
            // show in the viewer's local time.
            'recorded_at' => $gameEvent->created_at === null
                ? null
                : Carbon::parse($gameEvent->created_at, config('app.timezone'))->toIso8601String(),
        ];
    }

    private function gameEventTypeId(string $type, ?string $card): int
    {
        return match ($type) {
            'goal' => GameEvent::GOAL,
            'card' => match ($card) {
                'red' => GameEvent::RED_CARD,
                'blue' => GameEvent::BLUE_CARD,
                default => GameEvent::YELLOW_CARD,
            },
            'flag_catch' => GameEvent::FLAG_CATCH,
            default => GameEvent::TIMEOUT,
        };
    }

    /**
     * @return array{type: string, card: string|null}
     */
    private function gameEventKind(int $typeId): array
    {
        return match ($typeId) {
            GameEvent::GOAL => ['type' => 'goal', 'card' => null],
            GameEvent::RED_CARD => ['type' => 'card', 'card' => 'red'],
            GameEvent::TIMEOUT => ['type' => 'timeout', 'card' => null],
            GameEvent::FLAG_CATCH => ['type' => 'flag_catch', 'card' => null],
            GameEvent::BLUE_CARD => ['type' => 'card', 'card' => 'blue'],
            default => ['type' => 'card', 'card' => 'yellow'],
        };
    }

    private function gamePlayers(int $event, int $teamA, int $teamB)
    {
        return EventRoster::join('users', 'users.id', '=', 'event_rosters.user_id')
            ->where('event_rosters.event_id', $event)
            ->whereIn('event_rosters.team_id', [$teamA, $teamB])
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'event_rosters.team_id', 'event_rosters.shirt_number'])
            ->map(fn ($player) => [
                'id' => (int) $player->id,
                'name' => $player->name,
                'team_id' => (int) $player->team_id,
                'shirt_number' => $player->shirt_number === null ? null : (int) $player->shirt_number,
            ])
            ->values();
    }

    /** The team's roster entry for this event whose user_id or shirt_number matches. */
    private function rosterEntry(int $event, int $team, string $column, int $value): ?EventRoster
    {
        return EventRoster::where('event_id', $event)
            ->where('team_id', $team)
            ->where($column, $value)
            ->first(['user_id', 'shirt_number']);
    }

    private function gamesFor(int $event)
    {
        $games = $this->gameQuery()
            ->where('games.event_id', (string) $event)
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
        return Game::query()
            ->join('teams as team_a', 'team_a.id', '=', 'games.team_a_id')
            ->join('teams as team_b', 'team_b.id', '=', 'games.team_b_id')
            ->leftJoin('clubs as club_a', 'club_a.id', '=', 'team_a.club_id')
            ->leftJoin('clubs as club_b', 'club_b.id', '=', 'team_b.club_id')
            ->select([
                'games.id',
                'games.start_time',
                'games.started_at',
                'games.clock_elapsed',
                'games.clock_run_ms',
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
