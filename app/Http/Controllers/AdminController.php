<?php

namespace App\Http\Controllers;

use App\Models\Club;
use App\Models\Event;
use App\Models\Game;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $users = $this->users();

        $adminNames = UserRole::join('users', 'users.id', '=', 'user_roles.user_id')
            ->where('user_roles.role_id', Role::CLUB_ADMIN)
            ->orderBy('users.name')
            ->get(['user_roles.club_id', 'users.name'])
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
        ]);

        if ($user->email) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return response()->json($this->person((int) $user->id), 201);
    }

    /** Sets a user's site-wide roles. Club admins are set on the club's own page. */
    public function updateRoles(Request $request, int $user): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        abort_unless(User::where('id', $user)->exists(), 404);

        $data = $request->validate([
            'is_admin' => ['required', 'boolean'],
            'is_event_admin' => ['required', 'boolean'],
        ]);

        // Stops the last way back in: a site admin cannot take the role off themselves.
        if ($user === (int) $request->user()->id && ! $data['is_admin']) {
            throw ValidationException::withMessages(['is_admin' => 'You cannot remove your own site admin role.']);
        }

        foreach ([Role::SITE_ADMIN => $data['is_admin'], Role::EVENT_ADMIN => $data['is_event_admin']] as $role => $on) {
            // No club or event: the role covers everything.
            $scope = ['user_id' => $user, 'role_id' => $role, 'club_id' => null, 'event_id' => null];
            $on ? UserRole::firstOrCreate($scope) : UserRole::where($scope)->delete();
        }

        return response()->json($this->person($user));
    }

    private function users(?int $id = null): Collection
    {
        $query = User::leftJoin('club_user', 'club_user.user_id', '=', 'users.id')
            ->leftJoin('clubs', 'clubs.id', '=', 'club_user.club_id')
            ->orderBy('users.name');

        $globalRoles = UserRole::whereNull('club_id')->whereNull('event_id');

        if ($id !== null) {
            $query->where('users.id', $id);
            $globalRoles->where('user_id', $id);
        }

        $globalRoles = $globalRoles->get(['user_id', 'role_id'])->groupBy('user_id');
        $holds = fn ($user, int $role) => ($globalRoles[$user->id] ?? collect())->contains('role_id', $role);

        return $query
            ->get(['users.id', 'users.name', 'users.email', 'clubs.name as club_name'])
            ->map(fn ($user) => [
                'id' => (int) $user->id,
                'name' => $user->name,
                // Anyone can sign up under any name, so admins need it to tell people apart.
                'email' => $user->email,
                'is_admin' => $holds($user, Role::SITE_ADMIN),
                'is_event_admin' => $holds($user, Role::EVENT_ADMIN),
                'club_name' => $user->club_name,
            ])
            ->values();
    }

    private function person(int $id): array
    {
        return $this->users($id)->first();
    }
}
