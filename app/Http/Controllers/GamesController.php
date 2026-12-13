<?php

namespace App\Http\Controllers;

use App\Events\GameUpdated;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\User;
use App\Support\GameClock;
use App\Support\GameScores;
use App\Support\Logo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class GamesController extends Controller
{
    /** Game minute from which a flag catch can be recorded. */
    private const FLAG_CATCH_MINUTE = 20;

    /** How long after its clock first starts a non-admin timekeeper can still change a game. */
    private const TIMEKEEPER_HOURS = 2;

    public function showGame(Request $request, int $event, int $game): JsonResponse
    {
        $record = $this->gameQuery()
            ->where('games.id', $game)
            ->where('games.event_id', (string) $event)
            ->first();

        if ($record === null) {
            throw new NotFoundHttpException;
        }

        $eventRecord = Event::where('id', $event)->first(['name', 'timeouts']);
        $user = $request->user();
        $canEdit = $this->canTimekeep($user, $event, $game);

        return response()->json([
            'event' => [
                'id' => $event,
                'name' => $eventRecord->name,
                // Timeouts each team gets per game.
                'timeouts' => (int) $eventRecord->timeouts,
            ],
            'game' => $this->gamePayload($record),
            'targetScore' => $this->gameOutcome($game)['target'],
            'canEdit' => $canEdit,
            // The code box: only for a signed-in user while nobody holds the game.
            'canClaim' => $user !== null && ! $canEdit && $record->timekeeper_id === null,
            // The code is only ever sent to admins.
            'timekeeper' => $user?->canManageEvents($event) ? [
                'code' => $record->timekeeper_code,
                'name' => $record->timekeeper_id === null ? null : User::where('id', $record->timekeeper_id)->value('name'),
            ] : null,
            'gameEvents' => $this->gameEventsFor($game),
            'players' => $canEdit
                ? $this->gamePlayers($event, (int) $record->team_a_id, (int) $record->team_b_id)
                : [],
        ]);
    }

    /** A signed-in user enters the game's code to become its timekeeper. */
    public function claimTimekeeper(Request $request, int $event, int $game): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);

        // One update, so two people entering the code at once can't both win.
        $claimed = Game::where('id', $game)
            ->where('event_id', (string) $event)
            ->whereNull('timekeeper_id')
            ->where('timekeeper_code', Game::normaliseTimekeeperCode($data['code']))
            ->update(['timekeeper_id' => $request->user()->id]);

        if ($claimed === 0) {
            abort_unless(Game::where('id', $game)->where('event_id', (string) $event)->exists(), 404);

            return response()->json(['errors' => ['code' => ["That code isn't right."]]], 422);
        }

        // Lets an admin's open page show who took the game.
        $this->broadcastGame($event, $game);

        return response()->json(null, 204);
    }

    /** Admins free a game so the next person with its code can take it over. */
    public function unlockTimekeeper(Request $request, int $event, int $game): JsonResponse
    {
        abort_unless($request->user()?->canManageEvents($event), 403);

        $found = Game::where('id', $game)->where('event_id', (string) $event)->update(['timekeeper_id' => null]);

        abort_unless($found > 0, 404);

        $this->broadcastGame($event, $game);

        return response()->json(null, 204);
    }

    /**
     * Admins can run any game; anyone else only the game whose code they entered, until
     * TIMEKEEPER_HOURS after its clock first started, so a result can't be changed later.
     */
    private function canTimekeep(?User $user, int $event, int $game): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->canManageEvents($event)) {
            return true;
        }

        $record = Game::where('id', $game)->first(['timekeeper_id', 'started_at']);

        return $record !== null
            && (int) $record->timekeeper_id === (int) $user->id
            && ($record->started_at === null || now()->lt(Carbon::parse($record->started_at)->addHours(self::TIMEKEEPER_HOURS)));
    }

    public function storeGameEvent(Request $request, int $event, int $game): JsonResponse
    {
        $record = Game::where('id', $game)
            ->where('event_id', (string) $event)
            ->first(['id', 'team_a_id', 'team_b_id', 'clock_run_ms', 'clock_started_ms']);

        if ($record === null) {
            throw new NotFoundHttpException;
        }

        abort_unless($this->canTimekeep($request->user(), $event, $game), 403);

        if ($request->input('player_id', '') === '') {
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

        $id = DB::transaction(function () use ($event, $game, $data, $entry, $record) {
            // Locking the game row makes a second scorer's request wait here, so both checks see the first one's event.
            if (Game::whereKey($game)->lockForUpdate()->value('finished_at') !== null) {
                return 'That game has finished.';
            }

            if ($data['type'] === 'flag_catch' && $this->activeFlagCatch($game) !== null) {
                return 'The flag has already been caught.';
            }

            $timeoutsUsed = GameEvent::where('game_id', $game)
                ->where('team_id', (int) $data['team_id'])
                ->where('type_id', GameEvent::TIMEOUT)
                ->where('reverted', 0)
                ->count();

            if ($data['type'] === 'timeout' && $timeoutsUsed >= (int) Event::where('id', $event)->value('timeouts')) {
                return 'That team has no timeouts left.';
            }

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

        if (is_string($id)) {
            return response()->json(['errors' => ['type' => [$id]]], 422);
        }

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
        abort_unless($this->canTimekeep($request->user(), $event, $game), 403);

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

        $this->broadcastGame($event, $game);

        return response()->json($this->findGameEvent($gameEvent));
    }

    /** End a card's timer now, stamped with the game's run time. */
    public function releaseCard(Request $request, int $event, int $game, int $gameEvent): JsonResponse
    {
        abort_unless($this->canTimekeep($request->user(), $event, $game), 403);

        $record = $this->liveGameEvent($event, $game, $gameEvent);

        abort_unless($record !== null && in_array((int) $record->type_id, GameEvent::CARDS, true), 404);

        $clock = Game::where('id', $game)->first(['clock_run_ms', 'clock_started_ms']);

        // The first release counts; pressing it again changes nothing.
        GameEvent::where('id', $gameEvent)
            ->whereNull('released_second')
            ->update(['released_second' => intdiv(GameClock::runMs($clock), 1000)]);

        $this->broadcastGame($event, $game);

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
        abort_unless($this->canTimekeep($request->user(), $event, $game), 403);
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

        abort_unless($request->user()?->canManageEvents($event), 403);

        if (! $this->isTodayOrLater($record->date_end)) {
            return response()->json([
                'errors' => [
                    'start_time' => ['That event has already ended.'],
                ],
            ], 422);
        }

        $data = $this->validatedGame($request, $event);

        $id = Game::create([
            'event_id' => (string) $event,
            ...$data,
        ])->id;

        return response()->json($this->findGame($id), 201);
    }

    public function updateGame(Request $request, int $event, int $game): JsonResponse
    {
        abort_unless(Event::where('id', $event)->exists(), 404);
        abort_unless($request->user()?->canManageEvents($event), 403);
        abort_unless(
            Game::where('id', $game)->where('event_id', (string) $event)->exists(),
            404,
        );

        if (Game::where('id', $game)->whereNotNull('started_at')->exists()) {
            return response()->json([
                'errors' => ['start_time' => ['This game has started, so it can no longer be edited.']],
            ], 422);
        }

        Game::where('id', $game)->update($this->validatedGame($request, $event, $game));

        return response()->json($this->findGame($game));
    }

    public function updateClock(Request $request, int $event, int $game): JsonResponse
    {
        abort_unless($this->canTimekeep($request->user(), $event, $game), 403);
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
        // toOthers: the tab that made the change reloads itself, so it skips its own echo.
        $update = new GameUpdated($event, [
            'game_id' => $game,
            'started' => $row->started_at !== null,
            'finished' => $row->finished_at !== null,
            'clock' => GameClock::payload($row),
            'team_a_score' => $scores[(int) $row->team_a_id] ?? 0,
            'team_b_score' => $scores[(int) $row->team_b_id] ?? 0,
            'flag_catch_team_id' => $this->activeFlagCatch($game)?->team_id,
        ]);

        // A block body, not fn(): broadcast() sends when its result is dropped, which must happen inside rescue().
        rescue(function () use ($update) {
            broadcast($update)->toOthers();
        });
    }

    public function destroyGame(Request $request, int $event, int $game): JsonResponse
    {
        abort_unless($request->user()?->canManageEvents($event), 403);

        $removed = Game::where('id', $game)
            ->where('event_id', (string) $event)
            ->delete();

        abort_unless($removed > 0, 404);

        return response()->json(null, 204);
    }

    /**
     * @param  int|null  $game  the game being edited, so it doesn't clash with itself
     * @return array{team_a_id: int, team_b_id: int, start_time: string, pitch: int}
     */
    private function validatedGame(Request $request, int $event, ?int $game = null): array
    {
        $signedUp = Rule::exists('event_teams', 'team_id')->where('event_id', $event);
        $data = $request->validate([
            'team_a_id' => ['required', 'integer', 'different:team_b_id', $signedUp],
            'team_b_id' => ['required', 'integer', 'different:team_a_id', $signedUp],
            'start_time' => ['required', 'date'],
            'pitch' => ['required', 'integer', 'min:1', 'max:'.(int) Event::where('id', $event)->value('pitches')],
        ], [
            'pitch.max' => 'This event only has :max pitches.',
        ]);

        $start = Carbon::parse($data['start_time']);
        $taken = Game::join('teams as team_a', 'team_a.id', '=', 'games.team_a_id')
            ->join('teams as team_b', 'team_b.id', '=', 'games.team_b_id')
            ->where('games.event_id', (string) $event)
            ->where('games.pitch', (int) $data['pitch'])
            ->when($game !== null, fn ($query) => $query->where('games.id', '!=', $game))
            // Strictly inside the window, so games exactly CLASH_MINUTES apart can follow on.
            ->where('games.start_time', '>', $start->copy()->subMinutes(Game::CLASH_MINUTES))
            ->where('games.start_time', '<', $start->copy()->addMinutes(Game::CLASH_MINUTES))
            ->first(['games.start_time', 'team_a.name as team_a_name', 'team_b.name as team_b_name']);

        if ($taken !== null) {
            throw ValidationException::withMessages([
                'pitch' => ["Pitch {$data['pitch']} already has {$taken->team_a_name} v {$taken->team_b_name} at ".Carbon::parse($taken->start_time)->format('H:i').'.'],
            ]);
        }

        return [
            'team_a_id' => (int) $data['team_a_id'],
            'team_b_id' => (int) $data['team_b_id'],
            'start_time' => $start->format('Y-m-d H:i:s'),
            'pitch' => (int) $data['pitch'],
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

    /** @param  bool  $withCodes  only for admins: adds each game's timekeeper code */
    public function gamesFor(int $event, bool $withCodes = false)
    {
        $games = $this->gameQuery()
            ->where('games.event_id', (string) $event)
            ->orderBy('games.start_time')
            ->orderBy('games.id')
            ->get();
        $counts = GameScores::forGames($games->pluck('id')->all());

        return $games
            ->map(fn ($game) => $this->gamePayload($game, $counts[(int) $game->id] ?? [], $withCodes))
            ->values();
    }

    /** Only called from admin-only endpoints, so it includes the code. */
    private function findGame(int $game): array
    {
        $record = $this->gameQuery()->where('games.id', $game)->first();
        $counts = GameScores::forGames([(int) $record->id]);

        return $this->gamePayload($record, $counts[(int) $record->id] ?? [], true);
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
                'games.pitch',
                'games.started_at',
                'games.clock_elapsed',
                'games.clock_run_ms',
                'games.clock_started_ms',
                'games.finished_at',
                'games.timekeeper_code',
                'games.timekeeper_id',
                'team_a.id as team_a_id',
                'team_a.name as team_a_name',
                'club_a.name as club_a_name',
                'club_a.logo as club_a_logo',
                'team_a.shorthand_name as team_a_shorthand',
                'team_b.id as team_b_id',
                'team_b.name as team_b_name',
                'club_b.name as club_b_name',
                'club_b.logo as club_b_logo',
                'team_b.shorthand_name as team_b_shorthand',
            ])
            ->selectSub(GameScores::flagCatcherQuery(), 'flag_catch_team_id');
    }

    /**
     * @param  array<int, int>  $goals
     * @return array<string, mixed>
     */
    private function gamePayload(object $game, array $goals = [], bool $withCode = false): array
    {
        $start = Carbon::parse($game->start_time);

        return [
            ...($withCode ? ['timekeeper_code' => $game->timekeeper_code] : []),
            'id' => (int) $game->id,
            'start_time' => $start->format('Y-m-d\TH:i'),
            'pitch' => (int) $game->pitch,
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
                'shorthand_name' => $game->team_a_shorthand,
            ],
            'team_b' => [
                'id' => (int) $game->team_b_id,
                'name' => $game->team_b_name,
                'club_name' => $game->club_b_name,
                'club_logo' => Logo::url($game->club_b_logo),
                'shorthand_name' => $game->team_b_shorthand,
            ],
        ];
    }
}
