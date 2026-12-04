<?php

namespace App\Http\Controllers;

use App\Models\Club;
use App\Models\Event;
use App\Models\Game;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $users = $this->users();

        $clubs = Club::leftJoin('users', 'users.id', '=', 'clubs.admin_id')
            ->orderBy('clubs.name')
            ->get(['clubs.id', 'clubs.name', 'users.name as admin_name'])
            ->map(fn ($club) => [
                'id' => (int) $club->id,
                'name' => $club->name,
                'admin_name' => $club->admin_name,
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

    public function makeAdmin(Request $request, int $user): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(User::where('id', $user)->exists(), 404);

        User::where('id', $user)->update([
            'is_admin' => true,
        ]);

        return response()->json($this->person($user));
    }

    private function users(): Collection
    {
        return User::leftJoin('club_user', 'club_user.user_id', '=', 'users.id')
            ->leftJoin('clubs', 'clubs.id', '=', 'club_user.club_id')
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.is_admin', 'clubs.name as club_name'])
            ->map(fn ($user) => $this->formatUser($user))
            ->values();
    }

    private function person(int $id): array
    {
        $user = User::leftJoin('club_user', 'club_user.user_id', '=', 'users.id')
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
