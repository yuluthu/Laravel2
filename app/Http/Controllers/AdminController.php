<?php

namespace App\Http\Controllers;

use App\Models\Club;
use App\Models\ClubAdmin;
use App\Models\Event;
use App\Models\Game;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $users = $this->users();

        $adminNames = ClubAdmin::join('users', 'users.id', '=', 'club_admins.user_id')
            ->orderBy('users.name')
            ->get(['club_admins.club_id', 'users.name'])
            ->groupBy('club_id');

        $clubs = Club::orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($club) => [
                'id' => (int) $club->id,
                'name' => $club->name,
                'admin_names' => ($adminNames[$club->id] ?? collect())->pluck('name')->values(),
            ])
            ->values();

        $events = Event::orderByDesc('date_start')
            ->orderBy('name')
            ->get(['id', 'name', 'date_start', 'date_end'])
            ->map(fn ($event) => [
                'id' => (int) $event->id,
                'name' => $event->name,
                'date_start' => substr((string) $event->date_start, 0, 10),
                'date_end' => substr((string) $event->date_end, 0, 10),
            ])
            ->values();

        return response()->json([
            'counts' => [
                'users' => User::count(),
                'clubs' => Club::count(),
                'teams' => Team::count(),
                'events' => Event::count(),
                'games' => Game::count(),
            ],
            'users' => $users,
            'clubs' => $clubs,
            'events' => $events,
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

    /** Sets every role a user holds in one go: site admin, tournament admin, and the clubs they run. */
    public function updateRoles(Request $request, int $user): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(User::where('id', $user)->exists(), 404);

        $data = $request->validate([
            'is_admin' => ['required', 'boolean'],
            'is_tournament_admin' => ['required', 'boolean'],
            'club_ids' => ['present', 'array'],
            'club_ids.*' => ['integer', 'distinct', 'exists:clubs,id'],
        ]);

        // Stops the last way back in: a site admin cannot take the role off themselves.
        if ($user === (int) $request->user()->id && ! $data['is_admin']) {
            return response()->json([
                'errors' => [
                    'is_admin' => ['You cannot remove your own site admin role.'],
                ],
            ], 422);
        }

        DB::transaction(function () use ($user, $data) {
            User::where('id', $user)->update([
                'is_admin' => $data['is_admin'],
                'is_tournament_admin' => $data['is_tournament_admin'],
            ]);

            ClubAdmin::where('user_id', $user)->whereNotIn('club_id', $data['club_ids'])->delete();

            foreach ($data['club_ids'] as $clubId) {
                ClubAdmin::firstOrCreate(['club_id' => $clubId, 'user_id' => $user]);
            }
        });

        return response()->json($this->person($user));
    }

    private function users(?int $id = null): Collection
    {
        $query = User::leftJoin('club_user', 'club_user.user_id', '=', 'users.id')
            ->leftJoin('clubs', 'clubs.id', '=', 'club_user.club_id')
            ->orderBy('users.name');

        $adminClubs = ClubAdmin::join('clubs', 'clubs.id', '=', 'club_admins.club_id')
            ->orderBy('clubs.name');

        if ($id !== null) {
            $query->where('users.id', $id);
            $adminClubs->where('club_admins.user_id', $id);
        }

        $adminClubs = $adminClubs
            ->get(['club_admins.user_id', 'clubs.id', 'clubs.name'])
            ->groupBy('user_id');

        return $query
            ->get(['users.id', 'users.name', 'users.is_admin', 'users.is_tournament_admin', 'clubs.name as club_name'])
            ->map(fn ($user) => [
                'id' => (int) $user->id,
                'name' => $user->name,
                'is_admin' => (bool) $user->is_admin,
                'is_tournament_admin' => (bool) $user->is_tournament_admin,
                'club_name' => $user->club_name,
                'admin_clubs' => ($adminClubs[$user->id] ?? collect())
                    ->map(fn ($club) => ['id' => (int) $club->id, 'name' => $club->name])
                    ->values(),
            ])
            ->values();
    }

    private function person(int $id): array
    {
        return $this->users($id)->first();
    }
}
