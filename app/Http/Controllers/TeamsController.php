<?php

namespace App\Http\Controllers;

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
            : DB::table('clubs')->where('admin_id', $user->id)->pluck('id');

        $clubs = DB::table('clubs')->orderBy('name');
        $teams = DB::table('teams')->orderBy('name');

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
                ->get(['id', 'name', 'club_id'])
                ->map(fn ($team) => [
                    'id' => (int) $team->id,
                    'name' => $team->name,
                    'club_id' => (int) $team->club_id,
                ])
                ->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'between:5,255', 'unique:teams,name'],
            'club_id' => ['required', 'integer', 'exists:clubs,id'],
        ]);

        abort_unless(ClubAccess::allows($request->user(), (int) $data['club_id']), 403);

        $id = DB::table('teams')->insertGetId([
            'name' => $data['name'],
            'club_id' => $data['club_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $id,
            'name' => $data['name'],
            'club_id' => (int) $data['club_id'],
        ], 201);
    }

    public function update(Request $request, int $team): JsonResponse
    {
        $existing = DB::table('teams')->where('id', $team)->first(['club_id']);
        abort_unless($existing !== null, 404);
        abort_unless(ClubAccess::allows($request->user(), (int) $existing->club_id), 403);

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'between:5,255',
                Rule::unique('teams', 'name')->ignore($team),
            ],
            'club_id' => ['required', 'integer', 'exists:clubs,id'],
        ]);

        abort_unless(ClubAccess::allows($request->user(), (int) $data['club_id']), 403);

        DB::table('teams')->where('id', $team)->update([
            'name' => $data['name'],
            'club_id' => $data['club_id'],
            'updated_at' => now(),
        ]);

        return response()->json(null, 204);
    }

    public function destroy(Request $request, int $team): JsonResponse
    {
        $existing = DB::table('teams')->where('id', $team)->first(['club_id']);
        abort_unless($existing !== null, 404);
        abort_unless(ClubAccess::allows($request->user(), (int) $existing->club_id), 403);

        $inUse = DB::table('games')
            ->where('team_a_id', $team)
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
            DB::table('tournament_rosters')->where('team_id', $team)->delete();
            DB::table('tournament_teams')->where('team_id', $team)->delete();
            DB::table('teams')->where('id', $team)->delete();
        });

        return response()->json(null, 204);
    }
}
