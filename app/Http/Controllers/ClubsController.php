<?php

namespace App\Http\Controllers;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use App\Support\ClubAccess;
use App\Support\Logo;
use App\Support\UkPlaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClubsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $clubs = Club::select([
            'clubs.id',
            'clubs.name',
            'clubs.logo',
            'clubs.club_type',
            'clubs.active',
        ])
            ->selectRaw('(select count(*) from teams where teams.club_id = clubs.id) as teams_count')
            ->selectRaw('(select count(*) from club_user where club_user.club_id = clubs.id) as players_count')
            ->orderBy('clubs.name')
            ->get()
            ->map(fn ($club) => [
                'id' => (int) $club->id,
                'name' => $club->name,
                'logo' => Logo::url($club->logo),
                'club_type' => (int) $club->club_type,
                'active' => (bool) $club->active,
                'teams_count' => (int) $club->teams_count,
                'players_count' => (int) $club->players_count,
            ])
            ->values();

        $siteAdmin = (bool) $request->user()?->is_admin;

        return response()->json([
            'clubs' => $clubs,
            'locations' => UkPlaces::all(),
            'canAssignAdmin' => $siteAdmin,
            'adminChoices' => $siteAdmin ? $this->adminChoices() : [],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $data = $this->validatedClub($request);

        if (Team::where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => 'A team with that name already exists.']);
        }

        if ($data['admin_id'] !== null && ClubUser::where('user_id', $data['admin_id'])->exists()) {
            throw ValidationException::withMessages(['admin_id' => 'That player is already associated with a club.']);
        }

        $clubId = DB::transaction(function () use ($request, $data) {
            $clubId = Club::create([
                'name' => $data['name'],
                'logo' => Logo::store($request, 'clubs'),
                'club_type' => $data['club_type'],
                'location' => $data['location'],
                'active' => $data['active'],
            ])->id;

            if ($data['admin_id'] !== null) {
                UserRole::create([
                    'role_id' => Role::CLUB_ADMIN,
                    'club_id' => $clubId,
                    'user_id' => $data['admin_id'],
                ]);
                ClubUser::create([
                    'club_id' => $clubId,
                    'user_id' => $data['admin_id'],
                ]);
            }

            Team::create([
                'name' => $data['name'],
                'club_id' => $clubId,
            ]);

            if (! ClubUser::where('user_id', $request->user()->id)->exists()) {
                ClubUser::create([
                    'club_id' => $clubId,
                    'user_id' => $request->user()->id,
                ]);
            }

            return $clubId;
        });

        return response()->json(['id' => $clubId], 201);
    }

    public function update(Request $request, int $club): JsonResponse
    {
        $record = Club::where('id', $club)->first(['id', 'logo']);
        abort_unless($record !== null, 404);
        abort_unless(ClubAccess::allows($request->user(), $club), 403);

        $data = $this->validatedClub($request, $club);
        $logo = Logo::store($request, 'clubs');

        Club::where('id', $club)->update([
            'name' => $data['name'],
            'logo' => $logo ?? $record->logo,
            'club_type' => $data['club_type'],
            'location' => $data['location'],
            'active' => $data['active'],
        ]);

        if ($logo !== null) {
            Logo::delete($record->logo);
        }

        return response()->json(null, 204);
    }

    public function attachUser(Request $request, int $club): JsonResponse
    {
        abort_unless(Club::where('id', $club)->exists(), 404);
        abort_unless(ClubAccess::allows($request->user(), $club), 403);

        $data = $request->validate([
            'user_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::unique('club_user', 'user_id'),
            ],
        ], [
            'user_id.unique' => 'That player is already associated with a club.',
        ]);

        ClubUser::create([
            'club_id' => $club,
            'user_id' => $data['user_id'],
        ]);

        return response()->json(null, 204);
    }

    public function assignAdmin(Request $request, int $club, int $user): JsonResponse
    {
        abort_unless(Club::where('id', $club)->exists(), 404);
        abort_unless($request->user()?->is_admin, 403);

        if (! ClubUser::where('club_id', $club)->where('user_id', $user)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'Choose a player from this club.']);
        }

        UserRole::firstOrCreate([
            'role_id' => Role::CLUB_ADMIN,
            'club_id' => $club,
            'user_id' => $user,
        ]);

        return response()->json(null, 204);
    }

    public function removeAdmin(Request $request, int $club, int $user): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $removed = UserRole::where('role_id', Role::CLUB_ADMIN)->where('club_id', $club)->where('user_id', $user)->delete();
        abort_unless($removed > 0, 404);

        return response()->json(null, 204);
    }

    public function detachUser(Request $request, int $club, int $user): JsonResponse
    {
        abort_unless(Club::where('id', $club)->exists(), 404);
        abort_unless(ClubAccess::allows($request->user(), $club), 403);

        DB::transaction(function () use ($club, $user) {
            $removed = ClubUser::where('club_id', $club)
                ->where('user_id', $user)
                ->delete();

            abort_unless($removed > 0, 404);

            UserRole::where('role_id', Role::CLUB_ADMIN)->where('club_id', $club)->where('user_id', $user)->delete();
            // Or their next club couldn't sign them up. Events that have started keep who played for whom.
            EventRoster::where('user_id', $user)
                ->whereIn('team_id', Team::where('club_id', $club)->select('id'))
                ->whereIn('event_id', Event::whereDate('date_start', '>', today())->select('id'))
                ->delete();
        });

        return response()->json(null, 204);
    }

    public function teams(int $club): JsonResponse
    {
        $record = Club::where('id', $club)->first(['id', 'name', 'logo', 'club_type', 'location', 'active']);

        abort_if($record === null, 404);

        $teams = Team::where('club_id', $club)
            ->orderBy('name')
            ->get(['id', 'name', 'shorthand_name', 'club_id'])
            ->map(fn ($team) => [
                'id' => (int) $team->id,
                'name' => $team->name,
                'shorthand_name' => $team->shorthand_name,
                'club_id' => (int) $team->club_id,
            ])
            ->values();

        $user = request()->user();
        $canEdit = ClubAccess::allows($user, (int) $record->id);
        $siteAdmin = (bool) $user?->is_admin;

        $members = ClubUser::join('users', 'users.id', '=', 'club_user.user_id')
            ->where('club_user.club_id', $record->id)
            ->orderBy('users.name')
            ->get(['users.id', 'users.name'])
            ->map(fn ($member) => [
                'id' => (int) $member->id,
                'name' => $member->name,
            ])
            ->values();

        $taken = ClubUser::pluck('user_id');
        $available = User::orderBy('name');

        if ($taken->isNotEmpty()) {
            $available->whereNotIn('id', $taken);
        }

        $users = $canEdit
            ? $available
                // No emails: club admins only need names to pick a player.
                ->get(['id', 'name'])
                ->map(fn ($person) => [
                    'id' => (int) $person->id,
                    'name' => $person->name,
                ])
                ->values()
            : [];

        return response()->json([
            'club' => [
                'id' => (int) $record->id,
                'name' => $record->name,
                'logo' => Logo::url($record->logo),
                'club_type' => (int) $record->club_type,
                'location' => $record->location,
                'active' => (bool) $record->active,
                'admin_ids' => UserRole::where('role_id', Role::CLUB_ADMIN)->where('club_id', $record->id)->pluck('user_id')->map(fn ($id) => (int) $id)->values(),
            ],
            'locations' => UkPlaces::all(),
            'teams' => $teams,
            'canEdit' => $canEdit,
            'canAssignAdmin' => $siteAdmin,
            'members' => $members,
            'users' => $users,
        ]);
    }

    /**
     * @return array{name: string, club_type: int, location: string, active: bool, admin_id: int|null}
     */
    private function validatedClub(Request $request, ?int $club = null): array
    {
        $rules = [
            'name' => [
                'required',
                'string',
                'between:5,255',
                $club === null
                    ? Rule::unique('clubs', 'name')
                    : Rule::unique('clubs', 'name')->ignore($club),
            ],
            'club_type' => ['required', 'integer', Rule::in([1, 2])],
            'location' => ['required', 'string', Rule::in(UkPlaces::all())],
            'active' => ['required', 'boolean'],
            'logo' => Logo::rules(),
        ];

        if ($request->user()?->is_admin) {
            $rules['admin_id'] = ['nullable', 'integer', 'exists:users,id'];
        }

        $data = $request->validate($rules);

        return [
            'name' => $data['name'],
            'club_type' => (int) $data['club_type'],
            'location' => $data['location'],
            'active' => (bool) $data['active'],
            'admin_id' => isset($data['admin_id']) ? (int) $data['admin_id'] : null,
        ];
    }

    /**
     * @return Collection<int, array{id: int, name: string, email: string|null}>
     */
    private function adminChoices()
    {
        return User::orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn ($person) => [
                'id' => (int) $person->id,
                'name' => $person->name,
                'email' => $person->email,
            ])
            ->values();
    }
}
