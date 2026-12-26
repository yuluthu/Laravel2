<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\RefereeTest;
use App\Models\Role;
use App\Models\UserRefereeTest;
use App\Models\UserRole;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'refereeTests' => $this->refereeTests($request->user()->id),
        ]);
    }

    /** Every referee test, with whether this user has passed it. */
    private function refereeTests(int $user): Collection
    {
        $passed = UserRefereeTest::where('user_id', $user)->pluck('referee_test_id')->map(fn ($id) => (int) $id);

        return RefereeTest::orderBy('id')->get(['id', 'name'])->map(fn ($test) => [
            'id' => (int) $test->id,
            'name' => $test->name,
            'passed' => $passed->contains((int) $test->id),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->safe()->except(['tests', 'current_password']));

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $tests = $request->validated('tests') ?? [];
        $user = $request->user()->id;

        DB::transaction(function () use ($request, $user, $tests) {
            $request->user()->save();

            UserRefereeTest::where('user_id', $user)->whereNotIn('referee_test_id', $tests)->delete();

            foreach ($tests as $test) {
                UserRefereeTest::firstOrCreate(['user_id' => $user, 'referee_test_id' => $test]);
            }
        });

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        $otherSiteAdmins = UserRole::where(['role_id' => Role::SITE_ADMIN, 'club_id' => null, 'event_id' => null])
            ->where('user_id', '!=', $user->id);

        // Deleting the last site admin would leave nobody able to make another.
        if ($user->is_admin && $otherSiteAdmins->doesntExist()) {
            throw ValidationException::withMessages(['password' => 'You are the only site admin. Make someone else a site admin first.']);
        }

        Auth::logout();

        DB::transaction(function () use ($user) {
            // Frees their shirt numbers, and lets someone else take over a game they were keeping.
            EventRoster::where('user_id', $user->id)->delete();
            Game::where('timekeeper_id', $user->id)->update(['timekeeper_id' => null]);
            $user->delete();
        });

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
