<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create(['name' => 'Sam', 'email' => 'sam@example.com']);
        $this->actingAs($this->user);
    }

    public function test_only_a_new_email_needs_verifying_again(): void
    {
        $this->patch('/settings/profile', ['name' => 'Samira', 'email' => 'sam@example.com'])->assertSessionHasNoErrors();
        $this->assertSame('Samira', $this->user->fresh()->name);
        $this->assertNotNull($this->user->fresh()->email_verified_at);

        $this->patch('/settings/profile', ['name' => 'Samira', 'email' => 'new@example.com', 'current_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('new@example.com', $this->user->fresh()->email);
        $this->assertNull($this->user->fresh()->email_verified_at);
    }

    public function test_a_new_email_needs_the_current_password(): void
    {
        $change = fn (array $password) => $this->patch('/settings/profile', ['name' => 'Samira', 'email' => 'new@example.com'] + $password);

        $change([])->assertSessionHasErrors('current_password');

        foreach (range(1, 5) as $_) {
            $change(['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        }
        // So nobody can guess it here.
        $change(['current_password' => 'password'])->assertTooManyRequests();

        $this->assertSame(['Sam', 'sam@example.com'], [$this->user->fresh()->name, $this->user->fresh()->email]);
    }

    public function test_another_users_email_is_refused(): void
    {
        User::factory()->create(['email' => 'alex@example.com']);

        $this->patch('/settings/profile', ['name' => 'Sam', 'email' => 'alex@example.com', 'current_password' => 'password'])->assertSessionHasErrors('email');

        $this->assertSame('sam@example.com', $this->user->fresh()->email);
    }

    public function test_changing_the_password_needs_the_current_one(): void
    {
        $change = fn (string $current) => $this->put('/settings/password', [
            'current_password' => $current, 'password' => 'new-password', 'password_confirmation' => 'new-password',
        ]);

        $change('wrong')->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('password', $this->user->fresh()->password));

        $change('password')->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('new-password', $this->user->fresh()->password));
    }

    public function test_changing_the_password_keeps_you_signed_in(): void
    {
        // Each request looks the user up from the session again, as a real one does.
        $fresh = fn () => $this->app['auth']->forgetGuards();
        $load = fn () => $this->getJson('/api/notifications', ['Referer' => config('app.url')]);

        $fresh();
        $this->post('/login', ['email' => 'sam@example.com', 'password' => 'password'])->assertRedirect();
        $fresh();
        $load()->assertOk();
        $fresh();
        $this->put('/settings/password', [
            'current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();
        $fresh();
        $load()->assertOk();
    }

    public function test_deleting_the_account_needs_the_password(): void
    {
        $this->delete('/settings/profile', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertModelExists($this->user);

        $this->delete('/settings/profile', ['password' => 'password'])->assertRedirect('/');
        $this->assertModelMissing($this->user);
        $this->assertGuest();
    }

    public function test_deleting_the_account_frees_its_shirt_number_and_its_games(): void
    {
        $roster = EventRoster::forceCreate(['event_id' => 1, 'team_id' => 1, 'user_id' => $this->user->id, 'shirt_number' => 7]);
        $others = EventRoster::forceCreate(['event_id' => 1, 'team_id' => 1, 'user_id' => $this->user->id + 1, 'shirt_number' => 8]);
        $game = Game::forceCreate(['event_id' => '1', 'team_a_id' => 1, 'team_b_id' => 2, 'start_time' => now(), 'timekeeper_id' => $this->user->id]);

        $this->delete('/settings/profile', ['password' => 'password'])->assertRedirect('/');

        $this->assertModelMissing($roster);
        $this->assertModelExists($others);
        $this->assertNull($game->fresh()->timekeeper_id);
    }

    public function test_the_only_site_admin_cannot_delete_their_account(): void
    {
        $role = UserRole::create(['user_id' => $this->user->id, 'role_id' => Role::SITE_ADMIN]);
        // An admin of something smaller does not count as another site admin.
        User::factory()->withRole(Role::EVENT_ADMIN)->create();
        $roster = EventRoster::forceCreate(['event_id' => 1, 'team_id' => 1, 'user_id' => $this->user->id, 'shirt_number' => 7]);
        $game = Game::forceCreate(['event_id' => '1', 'team_a_id' => 1, 'team_b_id' => 2, 'start_time' => now(), 'timekeeper_id' => $this->user->id]);
        $message = 'You are the only site admin. Make someone else a site admin first.';

        $this->delete('/settings/profile', ['password' => 'wrong'])
            ->assertSessionHasErrors(['password' => __('validation.current_password')]);

        $this->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors(['password' => $message]);

        $this->assertModelExists($this->user);
        $this->assertModelExists($role);
        $this->assertModelExists($roster);
        $this->assertSame($this->user->id, (int) $game->fresh()->timekeeper_id);
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_the_only_site_admin_is_refused_even_with_the_role_twice(): void
    {
        foreach ([1, 2] as $copy) {
            UserRole::create(['user_id' => $this->user->id, 'role_id' => Role::SITE_ADMIN]);
        }

        $this->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors('password');

        $this->assertModelExists($this->user);
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_a_site_admin_can_delete_their_account_when_there_is_another(): void
    {
        UserRole::create(['user_id' => $this->user->id, 'role_id' => Role::SITE_ADMIN]);
        User::factory()->withRole()->create();

        $this->delete('/settings/profile', ['password' => 'password'])->assertSessionHasNoErrors()->assertRedirect('/');

        $this->assertModelMissing($this->user);
        $this->assertGuest();
    }

    public function test_event_and_club_admins_can_delete_their_accounts(): void
    {
        $club = Club::forceCreate(['name' => 'Home club', 'club_type' => 1, 'active' => true]);

        foreach ([['role_id' => Role::EVENT_ADMIN], ['role_id' => Role::CLUB_ADMIN, 'club_id' => $club->id]] as $role) {
            $user = User::factory()->create();
            UserRole::create(['user_id' => $user->id] + $role);

            $this->actingAs($user)->delete('/settings/profile', ['password' => 'password'])->assertSessionHasNoErrors()->assertRedirect('/');

            $this->assertModelMissing($user);
        }
    }

    public function test_the_security_page_asks_for_the_password_first(): void
    {
        $this->get('/settings/security')->assertRedirect('/user/confirm-password');

        $this->post('/user/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->get('/settings/security')->assertInertia(fn ($page) => $page
            ->component('settings/security')
            ->where('canManageTwoFactor', true)
            ->where('twoFactorEnabled', false));
    }
}
