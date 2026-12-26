<?php

namespace App\Http\Controllers;

use App\Events\GameUpdated;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\GameChange;
use App\Models\GameEvent;
use App\Models\HeldChange;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\GameNeedsAttention;
use App\Support\GameClock;
use App\Support\GameScores;
use App\Support\Logo;
use App\Support\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GamesController extends Controller
{
    /** Game minute from which a flag catch can be recorded. */
    private const FLAG_CATCH_MINUTE = 20;

    /** How long after its clock first starts a non-admin timekeeper can still change a game. */
    private const TIMEKEEPER_HOURS = 2;

    public function showGame(Request $request, int $event, int $game): JsonResponse
    {
        // Read before the rest, so a change made in between counts as one this reader hasn't seen.
        $lastChange = (int) GameChange::where('game_id', $game)->max('id');
        $record = $this->gameQuery()
            ->where('games.id', $game)
            ->where('games.event_id', (string) $event)
            ->first();

        abort_if($record === null, 404);

        $eventRecord = Event::where('id', $event)->first(['name', 'timeouts', 'pitch_streams']);
        $user = $request->user();
        $canEdit = $this->canTimekeep($user, $event, $game);
        $pitchStream = $eventRecord->pitch_streams[(int) $record->pitch] ?? null;

        return response()->json([
            'event' => [
                'id' => $event,
                'name' => $eventRecord->name,
                // Timeouts each team gets per game.
                'timeouts' => (int) $eventRecord->timeouts,
            ],
            'game' => $this->gamePayload($record),
            'targetScore' => $this->gameOutcome($game)['target'],
            'stream' => Stream::embed($record->stream_url ?? $pitchStream, $request->getHost(), $record->finished_at !== null),
            // The links as entered, for the admins who can change them.
            'streamLinks' => $user?->canManageEvents($event) ? ['game' => $record->stream_url, 'pitch' => $pitchStream] : null,
            'canEdit' => $canEdit,
            // The code box: only for a signed-in user while nobody holds the game.
            'canClaim' => $user !== null && ! $canEdit && $record->timekeeper_id === null,
            // The code is only ever sent to admins.
            'timekeeper' => $user?->canManageEvents($event) ? [
                'code' => $record->timekeeper_code,
                'name' => $record->timekeeper_id === null ? null : User::where('id', $record->timekeeper_id)->value('name'),
            ] : null,
            // Only admins are told that a game needs checking, and why.
            'attention' => $user?->canManageEvents($event) ? ($record->attention ?? []) : null,
            'lastChange' => $lastChange,
            // Changes kept out of the game because it had finished; only admins can see them.
            'held' => $user?->canManageEvents($event) ? $this->heldChanges($game) : null,
            'sentToAdmins' => $user !== null && HeldChange::where('game_id', $game)->where('user_id', $user->id)->exists(),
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

            throw ValidationException::withMessages(['code' => "That code isn't right."]);
        }

        // Lets an admin's open page show who took the game.
        $this->gameChanged($request, $event, $game);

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
    private function canTimekeep(?User $user, int $event, int $game, ?CarbonImmutable $at = null): bool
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
            && ($record->started_at === null || ($at ?? now())->lt(Carbon::parse($record->started_at)->addHours(self::TIMEKEEPER_HOURS)));
    }

    /**
     * Stops anyone who can't score this game, and gives the time the change was made. A change made
     * while the scorer's device was offline carries "seen", the last game change it knew about. Those
     * are trusted over what happened here meanwhile, and the game is flagged when that needs checking.
     */
    private function authoriseScoring(Request $request, int $event, int $game): CarbonImmutable
    {
        abort_unless(Game::where('id', $game)->where('event_id', (string) $event)->exists(), 404);

        $data = $request->validate([
            // How long ago it was made, not when: the device's own clock may be wrong. At most 30 days.
            'ago' => ['sometimes', 'integer', 'min:0', 'max:2592000000'],
            'seen' => ['sometimes', 'integer', 'min:0'],
            // Whether the game was still going on that device's screen.
            'playing' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $at = now()->subMilliseconds((int) ($data['ago'] ?? 0));
        $offline = isset($data['seen']);

        if (! $this->canTimekeep($user, $event, $game, $offline ? $at : null)) {
            // Only from someone who has run this game, so nobody else can flag it.
            if ($offline
                && GameChange::where('game_id', $game)->where('user_id', $user->id)->exists()
                && $this->flagGame($event, $game, "Changes {$user->name} made offline were not accepted, because they can't score this game any more. They are still on that device.")) {
                // Not gameChanged: nothing in the game changed, so other offline devices missed nothing.
                $this->broadcastGame($event, $game);
            }

            abort(403);
        }

        // Flagged when it's put aside instead.
        if ($this->shouldHold($request, $game)) {
            return $at;
        }

        if ($offline && GameChange::where('game_id', $game)->where('id', '>', $data['seen'])->where('user_id', '!=', $user->id)->exists()) {
            $this->flagGame($event, $game, "{$user->name} scored offline while someone else changed this game. Both were kept, so check that nothing is counted twice.");
        }

        if ($offline && ! $this->canTimekeep($user, $event, $game)) {
            $this->flagGame($event, $game, "Changes {$user->name} made offline arrived more than ".self::TIMEKEEPER_HOURS.' hours after the game started.');
        }

        return $at;
    }

    /**
     * Whether a change made offline is put aside for the admins: the game has finished, but the device
     * didn't know that. Whatever else the device made in the same spell offline goes with it.
     */
    private function shouldHold(Request $request, int $game): bool
    {
        if (! $request->has('seen')) {
            return false;
        }

        return HeldChange::where('game_id', $game)->where('user_id', $request->user()->id)->where('seen', $request->integer('seen'))->exists()
            || ($request->boolean('playing')
                && Game::where('id', $game)->whereNotNull('finished_at')->exists()
                // Not the event that finished it, sent again because the reply was lost.
                && GameEvent::where('game_id', $game)->where('client_id', $request->integer('client_id'))->doesntExist());
    }

    /**
     * Keep a change for the admins to look at, without changing the game.
     *
     * @param  array<string, mixed>  $data
     */
    private function hold(Request $request, int $event, int $game, CarbonImmutable $at, string $kind, array $data): JsonResponse
    {
        DB::transaction(function () use ($request, $game, $at, $kind, $data) {
            // Locked so nothing is kept for a game being deleted at the same moment.
            Game::whereKey($game)->lockForUpdate()->firstOrFail(['id']);
            HeldChange::create([
                'game_id' => $game,
                'user_id' => $request->user()->id,
                'seen' => $request->integer('seen'),
                'data' => ['kind' => $kind, ...$data],
                'created_at' => $at,
            ]);
        });
        $this->flagGame($event, $game, "Changes {$request->user()->name} made offline arrived after this game had finished, so they are hidden. Reopen the game to see them.");
        // Shows it on admins' open pages. Not gameChanged: other offline devices missed nothing.
        $this->broadcastGame($event, $game);

        return response()->json(null, 202);
    }

    private function heldChanges(int $game)
    {
        return HeldChange::where('game_id', $game)
            ->orderBy('id')
            ->get()
            // How long ago, not when: the admin's own clock may be wrong.
            ->map(fn ($change) => [...$change->data, 'held_id' => (int) $change->id, 'ago' => max(0, (int) $change->created_at->diffInMilliseconds(now()))]);
    }

    /** Ask the event's admins to check a game. They're told once for each reason until it's checked. True if it's new. */
    private function flagGame(int $event, int $game, string $reason): bool
    {
        $added = DB::transaction(function () use ($event, $game, $reason) {
            $record = Game::where('id', $game)->where('event_id', (string) $event)->lockForUpdate()->first(['id', 'attention']);
            $reasons = $record?->attention ?? [];

            if ($record === null || in_array($reason, $reasons, true)) {
                return false;
            }

            return $record->forceFill(['attention' => [...$reasons, $reason]])->save();
        });

        if (! $added) {
            return false;
        }

        $record = $this->gameQuery()->where('games.id', $game)->first();
        $holders = fn (int $role) => User::whereIn('id', UserRole::where('role_id', $role)
            ->where(fn ($query) => $query->whereNull('event_id')->orWhere('event_id', $event))
            ->select('user_id'))->get();
        $admins = $holders(Role::EVENT_ADMIN);

        foreach ($admins->isEmpty() ? $holders(Role::SITE_ADMIN) : $admins as $admin) {
            // The scorer's change still has to be saved, whatever happens to the message about it.
            rescue(fn () => $admin->notify(new GameNeedsAttention($event, $game, "{$record->team_a_name} v {$record->team_b_name}", $reason)));
        }

        return true;
    }

    /** An admin has checked a flagged game, so nobody else needs to. Held changes stay until they're used or thrown away. */
    public function clearAttention(Request $request, int $event, int $game): JsonResponse
    {
        abort_unless($request->user()?->canManageEvents($event), 403);

        $data = $request->validate([
            // The last held change put into the game or thrown away: any later one hasn't been looked at.
            'used' => ['sometimes', 'integer'],
            // The reasons the admin was shown: any other stays. A page opened before a deploy sends none, which clears them all.
            'reasons' => ['sometimes', 'array'],
            'reasons.*' => ['string'],
        ]);

        DB::transaction(function () use ($event, $game, $data) {
            // Locked so a reason added at the same moment isn't lost.
            $record = Game::where('id', $game)->where('event_id', (string) $event)->lockForUpdate()->first(['id', 'attention']);

            abort_if($record === null, 404);

            $left = isset($data['reasons']) ? array_values(array_diff($record->attention ?? [], $data['reasons'])) : [];
            $record->forceFill(['attention' => $left ?: null])->save();

            if (isset($data['used'])) {
                HeldChange::where('game_id', $game)->where('id', '<=', $data['used'])->delete();
            }

            $this->notificationsAbout($game)
                ->whereNull('read_at')
                ->when(isset($data['reasons']), fn ($query) => $query->whereIn('data->text', $data['reasons']))
                ->update(['read_at' => now()]);
        });

        if (isset($data['used'])) {
            // Or another admin's open page could still put them into the game.
            $this->broadcastGame($event, $game);
        }

        return response()->json(null, 204);
    }

    private function notificationsAbout(int $game)
    {
        return DatabaseNotification::where('type', GameNeedsAttention::class)->where('data->game_id', $game);
    }

    public function storeGameEvent(Request $request, int $event, int $game): JsonResponse
    {
        $record = Game::where('id', $game)
            ->where('event_id', (string) $event)
            ->first(['id', 'team_a_id', 'team_b_id', 'clock_run_ms', 'clock_started_ms']);

        abort_if($record === null, 404);

        $at = $this->authoriseScoring($request, $event, $game);
        $offline = $request->has('seen');

        if ($request->input('player_id', '') === '') {
            $request->merge(['player_id' => null]);
        }

        $playing = fn (Game $game) => ['required', 'integer', Rule::in([(int) $game->team_a_id, (int) $game->team_b_id])];
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(['goal', 'card', 'timeout', 'flag_catch'])],
            'team_id' => $playing($record),
            'player_id' => ['nullable', 'integer', 'exists:users,id'],
            'card' => ['required_if:type,card', 'nullable', 'string', Rule::in(['yellow', 'red', 'blue'])],
            'minute' => ['required', 'integer', 'min:0', 'max:120'],
            'second' => ['required', 'integer', 'min:0', 'max:59'],
            // Far above any id of our own, so the two can't be mixed up; the top is the largest exact number in JavaScript.
            'client_id' => ['sometimes', 'integer', 'min:1000000000000000', 'max:9007199254740991'],
            'run_second' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
        ]);

        if ($data['type'] === 'flag_catch' && (int) $data['minute'] < self::FLAG_CATCH_MINUTE) {
            throw ValidationException::withMessages(['type' => 'The flag can only be caught after '.self::FLAG_CATCH_MINUTE.' minutes.']);
        }

        if ($data['type'] === 'timeout') {
            $data['player_id'] = null;
        }

        if ($this->shouldHold($request, $game)) {
            return $this->hold($request, $event, $game, $at, 'record', $data);
        }

        $entry = $data['player_id'] === null
            ? null
            : $this->rosterEntry($event, (int) $data['team_id'], 'user_id', (int) $data['player_id']);

        if ($data['player_id'] !== null && $entry === null) {
            throw ValidationException::withMessages(['player_id' => 'Choose a player from that team.']);
        }

        $id = DB::transaction(function () use ($request, $event, $game, $data, $entry, $record, $playing, $at, $offline) {
            // Locking the game row makes a second scorer's request wait here, so both checks see the first one's event.
            $locked = Game::whereKey($game)->lockForUpdate()->firstOrFail(['team_a_id', 'team_b_id', 'finished_at']);
            $finished = $locked->finished_at !== null;
            // Again, as the teams may have been changed since the first check.
            $request->validate(['team_id' => $playing($locked)]);
            $sentBefore = isset($data['client_id'])
                ? GameEvent::where('game_id', $game)->where('client_id', $data['client_id'])->value('id')
                : null;

            if ($sentBefore !== null) {
                return $sentBefore;
            }

            if ($finished && ! $offline) {
                throw ValidationException::withMessages(['type' => 'That game has finished.']);
            }

            if ($data['type'] === 'flag_catch' && ! $offline && $this->activeFlagCatch($game) !== null) {
                throw ValidationException::withMessages(['type' => 'The flag has already been caught.']);
            }

            $timeoutsUsed = GameEvent::where('game_id', $game)
                ->where('team_id', (int) $data['team_id'])
                ->where('type_id', GameEvent::TIMEOUT)
                ->where('reverted', 0)
                ->count();

            if ($data['type'] === 'timeout' && ! $offline && $timeoutsUsed >= (int) Event::where('id', $event)->value('timeouts')) {
                throw ValidationException::withMessages(['type' => 'That team has no timeouts left.']);
            }

            $id = GameEvent::forceCreate([
                'game_id' => $game,
                'client_id' => $data['client_id'] ?? null,
                'team_id' => (int) $data['team_id'],
                'player_id' => $entry === null ? null : (int) $entry->user_id,
                'shirt_number' => $entry?->shirt_number,
                'type_id' => $this->gameEventTypeId($data['type'], $data['card'] ?? null),
                'minute' => (int) $data['minute'],
                'second' => (int) $data['second'],
                'run_second' => $data['run_second'] ?? intdiv(GameClock::runMs($record), 1000),
                'reverted' => 0,
                'created_at' => $at,
            ])->id;

            if ($data['type'] === 'flag_catch') {
                $this->removeOtherFlagCatches($game, $id);
            }

            $this->settleGame($game);

            return $id;
        });

        $this->gameChanged($request, $event, $game);

        return response()->json($this->findGameEvent($id), 201);
    }

    /**
     * Change who an event is credited to, and a card's reason. A shirt number
     * that matches the team's roster picks that player; otherwise the number
     * and a typed name are kept for a player who isn't on the roster.
     */
    public function updateGameEvent(Request $request, int $event, int $game, int $gameEvent): JsonResponse
    {
        $at = $this->authoriseScoring($request, $event, $game);

        $data = $request->validate([
            'player_id' => ['nullable', 'integer'],
            'shirt_number' => ['nullable', 'integer', 'min:0', 'max:99'],
            'player_name' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if ($this->shouldHold($request, $game)) {
            return $this->hold($request, $event, $game, $at, 'edit', ['id' => $gameEvent, ...$data]);
        }

        $offline = $request->has('seen');
        $record = $this->liveGameEvent($event, $game, $gameEvent, $offline);

        abort_if($record === null, 404);

        $gameEvent = (int) $record->id;

        if ((int) $record->type_id === GameEvent::TIMEOUT) {
            throw ValidationException::withMessages(['player_id' => 'A timeout is not credited to a player.']);
        }

        $team = (int) $record->team_id;
        $playerId = $data['player_id'] ?? null;
        $shirt = $data['shirt_number'] ?? null;
        $entry = match (true) {
            $playerId !== null => $this->rosterEntry($event, $team, 'user_id', (int) $playerId),
            $shirt !== null => $this->rosterEntry($event, $team, 'shirt_number', (int) $shirt),
            default => null,
        };

        // Offline, a player who has left the roster since is kept as the name and number sent.
        if ($playerId !== null && $entry === null && ! $offline) {
            throw ValidationException::withMessages(['player_id' => 'Choose a player from that team.']);
        }

        GameEvent::where('id', $gameEvent)->update([
            ...($entry === null
                ? ['player_id' => null, 'shirt_number' => $shirt, 'player_name' => $data['player_name'] ?? null]
                // A rostered player's own name and number win over anything typed.
                : ['player_id' => (int) $entry->user_id, 'shirt_number' => $entry->shirt_number ?? $shirt, 'player_name' => null]),
            'reason' => in_array((int) $record->type_id, GameEvent::CARDS, true) ? ($data['reason'] ?? null) : null,
        ]);
        $this->restoreGameEvent($game, $record);

        $this->gameChanged($request, $event, $game);

        return response()->json($this->findGameEvent($gameEvent));
    }

    /** End a card's timer, stamped with the run time the scorer's device gives or the game's own. */
    public function releaseCard(Request $request, int $event, int $game, int $gameEvent): JsonResponse
    {
        $at = $this->authoriseScoring($request, $event, $game);

        $data = $request->validate(['released_second' => ['sometimes', 'integer', 'min:0', 'max:4294967295']]);

        if ($this->shouldHold($request, $game)) {
            return $this->hold($request, $event, $game, $at, 'release', ['id' => $gameEvent, ...$data]);
        }

        $offline = $request->has('seen');
        $record = $this->liveGameEvent($event, $game, $gameEvent, $offline);

        abort_unless($record !== null && in_array((int) $record->type_id, GameEvent::CARDS, true), 404);

        $clock = Game::where('id', $game)->firstOrFail(['clock_run_ms', 'clock_started_ms']);

        // The first release counts, and pressing it again changes nothing; one made offline wins.
        GameEvent::where('id', $record->id)
            ->when(! $offline, fn ($query) => $query->whereNull('released_second'))
            ->update(['released_second' => $data['released_second'] ?? intdiv(GameClock::runMs($clock), 1000)]);
        $this->restoreGameEvent($game, $record);

        $this->gameChanged($request, $event, $game);

        return response()->json(null, 204);
    }

    /**
     * A game event that hasn't been removed, checked to belong to this event's game.
     *
     * @param  bool  $removedToo  also find one that has been removed, for a change made offline
     */
    private function liveGameEvent(int $event, int $game, int $gameEvent, bool $removedToo): ?GameEvent
    {
        return GameEvent::join('games', 'games.id', '=', 'game_events.game_id')
            ->where('game_events.id', $this->gameEventId($game, $gameEvent))
            ->where('game_events.game_id', $game)
            ->where('games.event_id', (string) $event)
            ->when(! $removedToo, fn ($query) => $query->where('game_events.reverted', 0))
            ->first(['game_events.id', 'game_events.team_id', 'game_events.type_id', 'game_events.reverted']);
    }

    /** Our own id for an event, which may be named by the id the scorer's device gave it. */
    private function gameEventId(int $game, int $id): int
    {
        return (int) (GameEvent::where('game_id', $game)->where('client_id', $id)->value('id') ?? $id);
    }

    /** Bring back an event someone removed while the device that has just changed it was offline. */
    private function restoreGameEvent(int $game, GameEvent $record): void
    {
        if (! $record->reverted) {
            return;
        }

        DB::transaction(function () use ($game, $record) {
            GameEvent::where('id', $record->id)->update(['reverted' => 0]);

            if ((int) $record->type_id === GameEvent::FLAG_CATCH) {
                $this->removeOtherFlagCatches($game, (int) $record->id);
            }

            $this->settleGame($game);
        });
    }

    /** The flag is only caught once, so a catch recorded offline takes the place of another. */
    private function removeOtherFlagCatches(int $game, int $kept): void
    {
        GameEvent::where('game_id', $game)
            ->where('type_id', GameEvent::FLAG_CATCH)
            ->where('id', '!=', $kept)
            ->update(['reverted' => 1]);
    }

    public function destroyGameEvent(Request $request, int $event, int $game, int $gameEvent): JsonResponse
    {
        $at = $this->authoriseScoring($request, $event, $game);

        if ($this->shouldHold($request, $game)) {
            return $this->hold($request, $event, $game, $at, 'remove', ['id' => $gameEvent]);
        }

        $removed = DB::transaction(function () use ($game, $gameEvent) {
            $removed = GameEvent::where('id', $this->gameEventId($game, $gameEvent))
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

        $this->gameChanged($request, $event, $game);

        return response()->json(null, 204);
    }

    private function activeFlagCatch(int $game): ?GameEvent
    {
        return GameEvent::where('game_id', $game)
            ->where('type_id', GameEvent::FLAG_CATCH)
            ->where('reverted', 0)
            ->orderBy('id')
            ->first(['id', 'team_id', 'run_second']);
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
        // By run time, not the order they arrived: goals made offline can arrive after a later catch.
        // Keep in sync with gameOutcome in resources/js/lib/scoring.ts.
        $atCatch = GameScores::forGames([$game], $catch)[$game] ?? [];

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

        abort_if($record === null, 404);

        abort_unless($request->user()?->canManageEvents($event), 403);

        if (! $this->isTodayOrLater($record->date_end)) {
            throw ValidationException::withMessages(['start_time' => 'That event has already ended.']);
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

        DB::transaction(function () use ($request, $event, $game) {
            // Locked so a clock start or goal sent at the same moment can't slip in between the check and the update.
            $record = Game::where('id', $game)
                ->where('event_id', (string) $event)
                ->lockForUpdate()
                ->first(['id', 'started_at', 'finished_at']);

            abort_if($record === null, 404);

            // Events can be recorded without the clock ever starting.
            if ($record->started_at !== null
                || $record->finished_at !== null
                || GameEvent::where('game_id', $game)->where('reverted', 0)->exists()) {
                throw ValidationException::withMessages(['start_time' => 'This game has started, so it can no longer be edited.']);
            }

            $record->update($this->validatedGame($request, $event, $game));
        });

        return response()->json($this->findGame($game));
    }

    /** Unlike the rest of a game, its stream can change at any time: a link may break, or a recording come later. */
    public function updateStream(Request $request, int $event, int $game): JsonResponse
    {
        $record = Game::where('id', $game)->where('event_id', (string) $event);

        abort_unless($record->exists(), 404);
        abort_unless($request->user()?->canManageEvents($event), 403);

        $data = $request->validate(['url' => ['present', ...Stream::rules()]]);

        $record->update(['stream_url' => $data['url']]);
        $this->broadcastGame($event, $game);

        return response()->json(null, 204);
    }

    public function updateClock(Request $request, int $event, int $game): JsonResponse
    {
        $at = $this->authoriseScoring($request, $event, $game);
        $record = Game::where('id', $game)
            ->where('event_id', (string) $event)
            ->first(['clock_run_ms', 'clock_started_ms']);
        abort_unless($record !== null, 404);

        $data = $request->validate([
            'elapsed' => ['required', 'integer', 'min:0', 'max:'.GameClock::MAX_MS],
            'running' => ['required', 'boolean'],
            // The limit keeps run_second, in seconds, within its unsigned integer column.
            'run' => ['sometimes', 'integer', 'min:0', 'max:4294967295000'],
        ]);

        if ($this->shouldHold($request, $game)) {
            return $this->hold($request, $event, $game, $at, 'clock', $data);
        }

        // The scorer's own count wins: a save sent again after a lost connection arrives late.
        $run = (int) ($data['run'] ?? GameClock::runMs($record));

        Game::where('id', $game)->update([
            'clock_elapsed' => $data['elapsed'],
            'clock_run_ms' => $run,
            'clock_started_ms' => $data['running'] ? $at->getTimestampMs() : null,
        ]);

        // A clock started and paused offline arrives stopped, but it has run.
        if ($data['running'] || $run > 0) {
            // The first start locks the fixture; later starts keep the original time.
            Game::where('id', $game)->whereNull('started_at')->update(['started_at' => $at->subMilliseconds($run)]);
        }

        $this->gameChanged($request, $event, $game);

        return response()->json(null, 204);
    }

    /** Note who changed the game, then tell everyone watching. Call after commit. */
    private function gameChanged(Request $request, int $event, int $game): void
    {
        DB::transaction(function () use ($request, $game) {
            // Locked so no row is left for a game deleted since it was checked: that's a 404.
            Game::whereKey($game)->lockForUpdate()->firstOrFail(['id']);
            GameChange::create(['game_id' => $game, 'user_id' => $request->user()->id]);
        });

        $this->broadcastGame($event, $game);
    }

    /** Push the game's clock and score to everyone watching the event. Call after commit. */
    public function broadcastGame(int $event, int $game): void
    {
        $row = Game::find($game);

        // Deleted since the change was saved, so there's nothing to show.
        if ($row === null) {
            return;
        }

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

        DB::transaction(function () use ($event, $game) {
            // Locked so a clock start or goal sent at the same moment can't slip in between the check and the delete.
            $record = Game::where('id', $game)
                ->where('event_id', (string) $event)
                ->lockForUpdate()
                ->first(['id', 'clock_started_ms', 'finished_at']);

            abort_if($record === null, 404);

            if ($record->finished_at !== null
                || GameEvent::where('game_id', $game)->where('reverted', 0)->exists()) {
                throw ValidationException::withMessages(['game' => 'This game has started, so it can no longer be removed.']);
            }

            // Its scorer may be offline, with goals not sent yet.
            if ($record->clock_started_ms !== null) {
                throw ValidationException::withMessages(['game' => "This game's clock is running. Stop it before removing the game."]);
            }

            $record->delete();
            GameEvent::where('game_id', $game)->delete();
            GameChange::where('game_id', $game)->delete();
            HeldChange::where('game_id', $game)->delete();
            $this->notificationsAbout($game)->delete();
        });

        return response()->json(null, 204);
    }

    /**
     * @param  int|null  $game  the game being edited, so it doesn't clash with itself
     * @return array{team_a_id: int, team_b_id: int, start_time: string, pitch: int}
     */
    private function validatedGame(Request $request, int $event, ?int $game = null): array
    {
        $signedUp = Rule::exists('event_teams', 'team_id')->where('event_id', $event);
        $record = Event::where('id', $event)->first(['date_start', 'date_end', 'pitches']);
        $data = $request->validate([
            'team_a_id' => ['required', 'integer', 'different:team_b_id', $signedUp],
            'team_b_id' => ['required', 'integer', 'different:team_a_id', $signedUp],
            'start_time' => ['required', 'date'],
            'pitch' => ['required', 'integer', 'min:1', 'max:'.(int) $record->pitches],
        ], [
            'pitch.max' => 'This event only has :max pitches.',
        ]);

        $start = Carbon::parse($data['start_time']);
        $firstDay = Carbon::parse(substr((string) $record->date_start, 0, 10));
        $lastDay = Carbon::parse(substr((string) $record->date_end, 0, 10));

        if ($start->toDateString() < $firstDay->toDateString() || $start->toDateString() > $lastDay->toDateString()) {
            $dates = $firstDay->format('j F Y').($firstDay->equalTo($lastDay) ? '' : ' to '.$lastDay->format('j F Y'));

            throw ValidationException::withMessages(['start_time' => "The game must be on the event's dates: {$dates}."]);
        }

        $sameSlot = Game::when($game !== null, fn ($query) => $query->where('games.id', '!=', $game))
            // Strictly inside the window, so games exactly CLASH_MINUTES apart can follow on.
            ->where('games.start_time', '>', $start->copy()->subMinutes(Game::CLASH_MINUTES))
            ->where('games.start_time', '<', $start->copy()->addMinutes(Game::CLASH_MINUTES));
        $taken = $sameSlot->clone()
            ->join('teams as team_a', 'team_a.id', '=', 'games.team_a_id')
            ->join('teams as team_b', 'team_b.id', '=', 'games.team_b_id')
            ->where('games.event_id', (string) $event)
            ->where('games.pitch', (int) $data['pitch'])
            ->first(['games.start_time', 'team_a.name as team_a_name', 'team_b.name as team_b_name']);

        if ($taken !== null) {
            throw ValidationException::withMessages([
                'pitch' => ["Pitch {$data['pitch']} already has {$taken->team_a_name} v {$taken->team_b_name} at ".Carbon::parse($taken->start_time)->format('H:i').'.'],
            ]);
        }

        foreach (['team_a_id', 'team_b_id'] as $field) {
            $team = (int) $data[$field];
            // At any event: a team can't be in two places.
            $busy = $sameSlot->clone()->whereAny(['team_a_id', 'team_b_id'], $team)->value('start_time');

            if ($busy !== null) {
                throw ValidationException::withMessages([
                    $field => Team::where('id', $team)->value('name').' already has a game at '.Carbon::parse($busy)->format('H:i').'.',
                ]);
            }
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
                'game_events.client_id',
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
            // The id the scorer's device gave it, when it has one, so it stays the same on that screen.
            'id' => (int) ($gameEvent->client_id ?? $gameEvent->id),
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

    /** @param  bool  $withCodes  only for admins: adds each game's timekeeper code and whether it needs checking */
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
                'games.attention',
                'games.stream_url',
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
            ...($withCode ? ['timekeeper_code' => $game->timekeeper_code, 'needs_attention' => $game->attention !== null] : []),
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
