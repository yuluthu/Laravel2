<?php

namespace App\Http\Controllers;

use App\Models\Club;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\Role;
use App\Models\Team;
use App\Models\UserRole;
use App\Support\ClubAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TeamsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 401);

        $clubIds = $user->is_admin
            ? null
            : UserRole::where('role_id', Role::CLUB_ADMIN)->where('user_id', $user->id)->pluck('club_id');

        $clubs = Club::orderBy('name');
        $teams = Team::orderBy('name');

        if ($clubIds !== null) {
            $clubs->whereIn('id', $clubIds);
            $teams->whereIn('club_id', $clubIds);
        }

        return response()->json([
            'clubs' => $clubs
                ->get(['id', 'name'])
                ->map(fn ($club) => [
                    'id' => (int) $club->id,
                    'name' => $club->name,
                ])
                ->values(),
            'teams' => $teams
                ->get(['id', 'name', 'shorthand_name', 'club_id'])
                ->map(fn ($team) => [
                    'id' => (int) $team->id,
                    'name' => $team->name,
                    'shorthand_name' => $team->shorthand_name,
                    'club_id' => (int) $team->club_id,
                ])
                ->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'between:5,255', 'unique:teams,name'],
            'shorthand_name' => ['nullable', 'string', 'max:20'],
            'club_id' => ['required', 'integer', 'exists:clubs,id'],
        ]);

        abort_unless(ClubAccess::allows($request->user(), (int) $data['club_id']), 403);

        $id = Team::create([
            'name' => $data['name'],
            'shorthand_name' => $data['shorthand_name'] ?? null,
            'club_id' => $data['club_id'],
        ])->id;

        return response()->json([
            'id' => $id,
            'name' => $data['name'],
            'shorthand_name' => $data['shorthand_name'] ?? null,
            'club_id' => (int) $data['club_id'],
        ], 201);
    }

    public function update(Request $request, int $team): JsonResponse
    {
        $existing = Team::where('id', $team)->first(['club_id']);
        abort_unless($existing !== null, 404);
        abort_unless(ClubAccess::allows($request->user(), (int) $existing->club_id), 403);

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'between:5,255',
                Rule::unique('teams', 'name')->ignore($team),
            ],
            'shorthand_name' => ['nullable', 'string', 'max:20'],
            'club_id' => ['required', 'integer', 'exists:clubs,id'],
        ]);

        abort_unless(ClubAccess::allows($request->user(), (int) $data['club_id']), 403);

        Team::where('id', $team)->update([
            'name' => $data['name'],
            // ConvertEmptyStringsToNull turns a cleared field into null.
            'shorthand_name' => $data['shorthand_name'] ?? null,
            'club_id' => $data['club_id'],
        ]);

        return response()->json(null, 204);
    }

    public function destroy(Request $request, int $team): JsonResponse
    {
        $existing = Team::where('id', $team)->first(['club_id']);
        abort_unless($existing !== null, 404);
        abort_unless(ClubAccess::allows($request->user(), (int) $existing->club_id), 403);

        $inUse = Game::where('team_a_id', $team)
            ->orWhere('team_b_id', $team)
            ->exists();

        if ($inUse) {
            return response()->json([
                'errors' => [
                    'delete' => ['That team is already in a fixture, so it stays on the books.'],
                ],
            ], 422);
        }

        DB::transaction(function () use ($team) {
            EventRoster::where('team_id', $team)->delete();
            EventTeam::where('team_id', $team)->delete();
            Team::where('id', $team)->delete();
        });

        return response()->json(null, 204);
    }
}
