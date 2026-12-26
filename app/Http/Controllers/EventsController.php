<?php

namespace App\Http\Controllers;

use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use App\Support\ClubAccess;
use App\Support\GameScores;
use App\Support\Logo;
use App\Support\Stream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EventsController extends Controller
{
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
            'canCreate' => (bool) $request->user()?->canManageEvents(),
        ]);
    }

    public function show(Request $request, int $event, GamesController $games): JsonResponse
    {
        $record = Event::where('id', $event)
            ->first(['id', 'name', 'logo', 'event_type', 'date_start', 'date_end', 'pitches', 'timeouts', 'pitch_streams']);

        abort_if($record === null, 404);

        $canEdit = (bool) $request->user()?->canManageEvents($event);
        $canAssignAdmins = (bool) $request->user()?->canManageEvents();
        $canAddTeams = $canEdit && $this->isTodayOrLater($record->date_start);
        $canAddGames = $canEdit && $this->isTodayOrLater($record->date_end);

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
                'pitches' => (int) $record->pitches,
                'timeouts' => (int) $record->timeouts,
                // Stream links by pitch, as entered, for the admins who can change them.
                'streams' => $canEdit ? (object) $record->pitch_streams : null,
            ],
            'teams' => $teams,
            'canEdit' => $canEdit,
            'canAddTeams' => $canAddTeams,
            'canAddGames' => $canAddGames,
            'availableTeams' => $availableTeams,
            'games' => $games->gamesFor($event, $canEdit),
            'rosters' => $this->rostersFor($request, $event),
            'canAssignAdmins' => $canAssignAdmins,
            'admins' => $canEdit ? $this->adminsFor($event) : [],
            'adminChoices' => $canAssignAdmins ? $this->adminChoices($event, (bool) $request->user()?->is_admin) : [],
        ]);
    }

    public function stats(int $event): JsonResponse
    {
        $record = Event::where('id', $event)->first(['id']);

        abort_if($record === null, 404);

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
        $goalCounts = GameScores::forGames($games->pluck('id')->map(fn ($id) => (int) $id)->all());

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
                'game_events.team_id',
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
                    // The team they played for here; its initial stands in for a missing club logo.
                    'team_name' => $totals[(int) $gameEvent->team_id]['name'] ?? null,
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
                    'team_name' => $player['team_name'],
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
                ['conceded', 'asc'],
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

        abort_if($record === null, 404);

        abort_unless($request->user()?->canManageEvents($event), 403);

        if (! $this->isTodayOrLater($record->date_start)) {
            throw ValidationException::withMessages(['team_id' => 'That event has already started.']);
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

        abort_if($signedUp === null, 404);

        abort_unless($this->canManageRoster($request->user(), $signedUp->club_id), 403);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'shirt_number' => $this->shirtNumberRules($event, $team),
        ]);

        if ($signedUp->club_id === null || ! ClubUser::where('club_id', $signedUp->club_id)->where('user_id', $data['user_id'])->exists()) {
            throw ValidationException::withMessages(['user_id' => 'Choose a player from that club.']);
        }

        if (EventRoster::where('event_id', $event)->where('user_id', $data['user_id'])->exists()) {
            throw ValidationException::withMessages(['user_id' => 'That player is already on a roster for this event.']);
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

        abort_if($signedUp === null, 404);

        abort_unless($this->canManageRoster($request->user(), $signedUp->club_id), 403);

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

        abort_if($signedUp === null, 404);

        abort_unless($this->canManageRoster($request->user(), $signedUp->club_id), 403);

        $removed = EventRoster::where('event_id', $event)
            ->where('team_id', $team)
            ->where('user_id', $user)
            ->delete();

        abort_unless($removed > 0, 404);

        return response()->json($this->rostersFor($request, $event));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()?->canManageEvents(), 403);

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

    public function update(Request $request, int $event, GamesController $gamesController): JsonResponse
    {
        $record = Event::where('id', $event)->first(['id', 'logo', 'date_start', 'date_end', 'pitch_streams']);

        abort_if($record === null, 404);

        abort_unless($request->user()?->canManageEvents($event), 403);

        // Fewer pitches than a game is already on would strand that game.
        $inUse = (int) Game::where('event_id', (string) $event)->max('pitch');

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
            'pitches' => ['required', 'integer', 'min:'.max(1, $inUse), 'max:50'],
            'timeouts' => ['required', 'integer', 'min:0', 'max:99'],
            // By pitch number.
            'streams' => ['sometimes', 'array'],
            'streams.*' => Stream::rules(),
            'logo' => Logo::rules(),
        ], [
            'pitches.min' => $inUse > 1 ? "A game is on pitch {$inUse}, so there must be at least {$inUse} pitches." : 'There must be at least 1 pitch.',
        ]);

        // Only games inside the current dates: older events can have some outside, which must not block saving.
        $games = Game::where('event_id', (string) $event)
            ->whereDate('start_time', '>=', substr((string) $record->date_start, 0, 10))
            ->whereDate('start_time', '<=', substr((string) $record->date_end, 0, 10));
        $first = $games->min('start_time');
        $last = $games->max('start_time');
        $errors = [];

        if ($first !== null && Carbon::parse($first)->toDateString() < Carbon::parse($data['date_start'])->toDateString()) {
            $errors['date_start'] = 'A game is on '.Carbon::parse($first)->format('j F Y').', so the event must start by then.';
        }

        if ($last !== null && Carbon::parse($last)->toDateString() > Carbon::parse($data['date_end'])->toDateString()) {
            $errors['date_end'] = 'A game is on '.Carbon::parse($last)->format('j F Y').", so the event can't end before then.";
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $oldStreams = $record->pitch_streams ?? [];
        $streams = array_intersect_key(array_filter($data['streams'] ?? $oldStreams), array_flip(range(1, (int) $data['pitches'])));
        $logo = Logo::store($request, 'events');

        Event::where('id', $event)->update([
            'name' => $data['name'],
            'logo' => $logo ?? $record->logo,
            'event_type' => (int) $data['event_type'],
            'date_start' => $data['date_start'],
            'date_end' => $data['date_end'],
            'pitches' => (int) $data['pitches'],
            'timeouts' => (int) $data['timeouts'],
            'pitch_streams' => $streams === [] ? null : $streams,
        ]);

        if ($logo !== null) {
            Logo::delete($record->logo);
        }

        // People already watching a game there get the new link; everyone else gets it when they open one.
        Game::where('event_id', (string) $event)
            ->whereIn('pitch', array_keys(array_diff_assoc($streams, $oldStreams) + array_diff_assoc($oldStreams, $streams)))
            ->whereNotNull('started_at')
            ->whereNull('finished_at')
            ->pluck('id')
            ->each(fn ($id) => $gamesController->broadcastGame($event, (int) $id));

        return response()->json(null, 204);
    }

    /** Site admins and global event admins make someone an admin of this event only. */
    public function assignAdmin(Request $request, int $event): JsonResponse
    {
        abort_unless(Event::where('id', $event)->exists(), 404);
        abort_unless($request->user()?->canManageEvents(), 403);

        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);

        UserRole::firstOrCreate(['user_id' => $data['user_id'], 'role_id' => Role::EVENT_ADMIN, 'club_id' => null, 'event_id' => $event]);

        return response()->json(null, 204);
    }

    public function removeAdmin(Request $request, int $event, int $user): JsonResponse
    {
        abort_unless($request->user()?->canManageEvents(), 403);
        abort_unless($this->eventAdmins($event)->where('user_id', $user)->delete() > 0, 404);

        return response()->json(null, 204);
    }

    /** Admins of this event only, not the global event admins. */
    private function eventAdmins(int $event)
    {
        // Qualified, as callers join tables that also have event_id.
        return UserRole::where('user_roles.role_id', Role::EVENT_ADMIN)->where('user_roles.event_id', $event);
    }

    /** Everyone who could be made an admin of this event, the likeliest first: on its rosters, then admins of other events. */
    private function adminChoices(int $event, bool $withEmails)
    {
        // A player is on one team's roster per event.
        $teamOf = EventRoster::join('teams', 'teams.id', '=', 'event_rosters.team_id')
            ->where('event_rosters.event_id', $event)
            ->pluck('teams.name', 'event_rosters.user_id');
        $pastAdmin = UserRole::where('role_id', Role::EVENT_ADMIN)
            ->whereNotNull('event_id')
            ->where('event_id', '!=', $event)
            ->pluck('user_id')
            ->flip();
        $global = $this->globalRoles();
        // A user belongs to one club at most.
        $clubOf = ClubUser::join('clubs', 'clubs.id', '=', 'club_user.club_id')->pluck('clubs.name', 'club_user.user_id');

        return User::whereNotIn('id', $this->eventAdmins($event)->select('user_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            // Stable sort, so names stay in order within each group.
            ->sortBy(fn ($user) => $teamOf->has($user->id) ? 0 : ($pastAdmin->has($user->id) ? 1 : 2))
            ->map(fn ($user) => [
                'id' => (int) $user->id,
                'name' => $user->name,
                // Only site admins see emails.
                'email' => $withEmails ? $user->email : null,
                'team' => $teamOf[$user->id] ?? null,
                'club' => $clubOf[$user->id] ?? null,
                'past_admin' => $pastAdmin->has($user->id),
                'global_role' => $global[$user->id] ?? null,
            ])
            ->values();
    }

    /** Label for each user id who runs every event: site admin wins over global event admin. */
    private function globalRoles()
    {
        return UserRole::whereIn('role_id', [Role::SITE_ADMIN, Role::EVENT_ADMIN])
            ->whereNull('club_id')
            ->whereNull('event_id')
            // Site admin rows come last, so they overwrite in the keyed pluck.
            ->orderByDesc('role_id')
            ->pluck('role_id', 'user_id')
            ->map(fn ($role) => (int) $role === Role::SITE_ADMIN ? 'Site admin' : 'Global event admin');
    }

    private function adminsFor(int $event)
    {
        $global = $this->globalRoles();

        return $this->eventAdmins($event)
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            // Their team at this event, if they're on a roster.
            ->leftJoin('event_rosters', fn ($join) => $join->on('event_rosters.user_id', '=', 'user_roles.user_id')
                ->where('event_rosters.event_id', $event))
            ->leftJoin('teams', 'teams.id', '=', 'event_rosters.team_id')
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'teams.name as team'])
            ->map(fn ($user) => [
                'id' => (int) $user->id,
                'name' => $user->name,
                'team' => $user->team,
                'global_role' => $global[$user->id] ?? null,
            ])
            ->values();
    }

    private function signedUpTeam(int $event, int $team): ?object
    {
        return EventTeam::join('teams', 'teams.id', '=', 'event_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('event_teams.event_id', $event)
            ->where('teams.id', $team)
            ->first(['teams.id', 'teams.club_id']);
    }

    /** Rosters belong to clubs: site admins and that club's admins only, not event admins. */
    private function canManageRoster(?User $user, mixed $clubId): bool
    {
        return (bool) $user?->is_admin || ($clubId !== null && ClubAccess::allows($user, (int) $clubId));
    }

    private function rostersFor(Request $request, int $event)
    {
        $teams = EventTeam::join('teams', 'teams.id', '=', 'event_teams.team_id')
            ->leftJoin('clubs', 'clubs.id', '=', 'teams.club_id')
            ->where('event_teams.event_id', $event)
            ->orderBy('teams.name')
            ->get(['teams.id', 'teams.name', 'teams.club_id', 'clubs.name as club_name', 'clubs.logo as club_logo']);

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

        $user = $request->user();
        $isAdmin = (bool) $user?->is_admin;
        // The same rule as canManageRoster(), without a query per team; RolesTest holds the two together.
        $adminClubs = $user === null || $isAdmin ? collect() : UserRole::where('user_id', $user->id)
            ->where('role_id', Role::CLUB_ADMIN)
            ->whereNotNull('club_id')
            ->whereNull('event_id')
            ->pluck('club_id');

        return $teams->map(function ($team) use ($isAdmin, $adminClubs, $playersByTeam, $taken, $membersByClub) {
            $canManage = $isAdmin || $adminClubs->contains($team->club_id);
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
}
