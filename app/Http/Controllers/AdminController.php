<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $users = $this->users();

        $clubs = DB::table('clubs')
            ->leftJoin('users', 'users.id', '=', 'clubs.admin_id')
            ->orderBy('clubs.name')
            ->get(['clubs.id', 'clubs.name', 'users.name as admin_name'])
            ->map(fn ($club) => [
                'id' => (int) $club->id,
                'name' => $club->name,
                'admin_name' => $club->admin_name,
            ])
            ->values();

        $tournaments = DB::table('tournaments')
            ->orderByDesc('date_start')
            ->orderBy('name')
            ->get(['id', 'name', 'date_start', 'date_end'])
            ->map(fn ($tournament) => [
                'id' => (int) $tournament->id,
                'name' => $tournament->name,
                'date_start' => substr((string) $tournament->date_start, 0, 10),
                'date_end' => substr((string) $tournament->date_end, 0, 10),
            ])
            ->values();

        return response()->json([
            'counts' => [
                'users' => DB::table('users')->count(),
                'clubs' => DB::table('clubs')->count(),
                'teams' => DB::table('teams')->count(),
                'tournaments' => DB::table('tournaments')->count(),
                'games' => DB::table('games')->count(),
            ],
            'users' => $users,
            'clubs' => $clubs,
            'tournaments' => $tournaments,
        ]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $request->merge([
            'email' => $request->filled('email') ? trim((string) $request->input('email')) : null,
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255', Rule::unique(User::class)],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Str::password(32),
            'is_admin' => false,
        ]);

        if ($user->email) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return response()->json($this->person((int) $user->id), 201);
    }

    public function makeAdmin(Request $request, int $user): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(DB::table('users')->where('id', $user)->exists(), 404);

        DB::table('users')->where('id', $user)->update([
            'is_admin' => true,
            'updated_at' => now(),
        ]);

        return response()->json($this->person($user));
    }

    private function users(): Collection
    {
        return DB::table('users')
            ->leftJoin('club_user', 'club_user.user_id', '=', 'users.id')
            ->leftJoin('clubs', 'clubs.id', '=', 'club_user.club_id')
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.is_admin', 'clubs.name as club_name'])
            ->map(fn ($user) => $this->formatUser($user))
            ->values();
    }

    private function person(int $id): array
    {
        $user = DB::table('users')
            ->leftJoin('club_user', 'club_user.user_id', '=', 'users.id')
            ->leftJoin('clubs', 'clubs.id', '=', 'club_user.club_id')
            ->where('users.id', $id)
            ->first(['users.id', 'users.name', 'users.is_admin', 'clubs.name as club_name']);

        return $this->formatUser($user);
    }

    private function formatUser(object $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => $user->name,
            'is_admin' => (bool) $user->is_admin,
            'club_name' => $user->club_name,
        ];
    }
}
