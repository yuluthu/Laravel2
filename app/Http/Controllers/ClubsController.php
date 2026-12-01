<?php

namespace App\Http\Controllers;

use App\Support\ClubAccess;
use App\Support\Logo;
use App\Support\UkPlaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ClubsController extends Controller
{
    public function index(): JsonResponse
    {
        $clubs = DB::table('clubs')
            ->leftJoin('teams', 'teams.club_id', '=', 'clubs.id')
            ->select([
                'clubs.id',
                'clubs.name',
                'clubs.logo',
                'clubs.club_type',
                'clubs.active',
            ])
            ->selectRaw('count(teams.id) as teams_count')
            ->groupBy('clubs.id', 'clubs.name', 'clubs.logo', 'clubs.club_type', 'clubs.active')
            ->orderBy('clubs.name')
            ->get()
            ->map(fn ($club) => [
                'id' => (int) $club->id,
                'name' => $club->name,
                'logo' => Logo::url($club->logo),
                'club_type' => (int) $club->club_type,
                'active' => (bool) $club->active,
                'teams_count' => (int) $club->teams_count,
            ])
            ->values();

        return response()->json([
            'clubs' => $clubs,
            'locations' => UkPlaces::all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatedClub($request);

        $clubId = DB::table('clubs')->insertGetId([
            'name' => $data['name'],
            'logo' => Logo::store($request, 'clubs'),
            'club_type' => $data['club_type'],
            'location' => $data['location'],
            'active' => $data['active'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('club_user')->insert([
            'club_id' => $clubId,
            'user_id' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $clubId], 201);
    }

    public function update(Request $request, int $club): JsonResponse
    {
        $record = DB::table('clubs')->where('id', $club)->first(['id', 'logo']);
        abort_unless($record !== null, 404);
        abort_unless(ClubAccess::allows($request->user(), $club), 403);

        $data = $this->validatedClub($request, $club);

        DB::table('clubs')->where('id', $club)->update([
            'name' => $data['name'],
            'logo' => Logo::replace($request, 'clubs', $record->logo),
            'club_type' => $data['club_type'],
            'location' => $data['location'],
            'active' => $data['active'],
            'updated_at' => now(),
        ]);

        return response()->json(null, 204);
    }

    public function attachUser(Request $request, int $club): JsonResponse
    {
        abort_unless(DB::table('clubs')->where('id', $club)->exists(), 404);
        abort_unless(ClubAccess::allows($request->user(), $club), 403);

        $data = $request->validate([
            'user_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::unique('club_user', 'user_id')->where('club_id', $club),
            ],
        ]);

        DB::table('club_user')->insert([
            'club_id' => $club,
            'user_id' => $data['user_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(null, 204);
    }

    public function detachUser(Request $request, int $club, int $user): JsonResponse
    {
        abort_unless(DB::table('clubs')->where('id', $club)->exists(), 404);
        abort_unless(ClubAccess::allows($request->user(), $club), 403);

        $removed = DB::table('club_user')
            ->where('club_id', $club)
            ->where('user_id', $user)
            ->delete();

        abort_unless($removed > 0, 404);

        return response()->json(null, 204);
    }

    public function teams(int $club): JsonResponse
    {
        $record = DB::table('clubs')->where('id', $club)->first(['id', 'name', 'logo', 'club_type', 'location', 'active']);

        if ($record === null) {
            throw new NotFoundHttpException();
        }

        $teams = DB::table('teams')
            ->where('club_id', $club)
            ->orderBy('name')
            ->get(['id', 'name', 'club_id'])
            ->map(fn ($team) => [
                'id' => (int) $team->id,
                'name' => $team->name,
                'club_id' => (int) $team->club_id,
            ])
            ->values();

        $user = request()->user();
        $canEdit = ClubAccess::allows($user, (int) $record->id);

        $members = DB::table('club_user')
            ->join('users', 'users.id', '=', 'club_user.user_id')
            ->where('club_user.club_id', $record->id)
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.email'])
            ->map(fn ($member) => [
                'id' => (int) $member->id,
                'name' => $member->name,
                'email' => $member->email,
            ])
            ->values();

        $users = $canEdit
            ? DB::table('users')
                ->whereNotIn('id', $members->pluck('id'))
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(fn ($person) => [
                    'id' => (int) $person->id,
                    'name' => $person->name,
                    'email' => $person->email,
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
            ],
            'locations' => UkPlaces::all(),
            'teams' => $teams,
            'canEdit' => $canEdit,
            'members' => $members->map(fn ($member) => [
                'id' => $member['id'],
                'name' => $member['name'],
                'email' => $canEdit ? $member['email'] : null,
            ])->values(),
            'users' => $users,
        ]);
    }

    /**
     * @return array{name: string, club_type: int, location: string, active: bool}
     */
    private function validatedClub(Request $request, ?int $club = null): array
    {
        $data = $request->validate([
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
        ]);

        return [
            'name' => $data['name'],
            'club_type' => (int) $data['club_type'],
            'location' => $data['location'],
            'active' => (bool) $data['active'],
        ];
    }
}
