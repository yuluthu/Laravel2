<?php

namespace App\Http\Controllers;

use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\Team;
use App\Support\ClubAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TeamsController extends Controller
{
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
            throw ValidationException::withMessages(['delete' => 'That team is already in a fixture, so it stays on the books.']);
        }

        DB::transaction(function () use ($team) {
            EventRoster::where('team_id', $team)->delete();
            EventTeam::where('team_id', $team)->delete();
            Team::where('id', $team)->delete();
        });

        return response()->json(null, 204);
    }
}
