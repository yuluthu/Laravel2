<?php

namespace App\Http\Controllers;

use App\Support\Logo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TournamentsController extends Controller
{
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
            'availableTeams' => $availableTeams,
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
                    'team_id' => ['That tournament has already started.'],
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

    private function canAddTeams(mixed $dateStart, Request $request): bool
    {
        return (bool) $request->user()?->is_admin && $this->hasNotStarted($dateStart);
    }

    private function hasNotStarted(mixed $dateStart): bool
    {
        return Carbon::parse(substr((string) $dateStart, 0, 10))
            ->startOfDay()
            ->greaterThanOrEqualTo(now()->startOfDay());
    }
}
