<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_visitor_registers_and_is_signed_in_without_any_role(): void
    {
        $details = ['name' => 'Sam', 'email' => 'sam@example.com', 'password' => 'password', 'password_confirmation' => 'password'];

        // An extra field can't make them an admin.
        $this->post('/register', $details + ['is_admin' => true])->assertSessionHasNoErrors()->assertRedirect('/dashboard');

        $user = User::firstWhere('email', 'sam@example.com');
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->is_admin);
        $this->assertTrue(Hash::check('password', $user->password));
    }

    public function test_registration_refuses_a_used_email_and_an_unconfirmed_password(): void
    {
        User::factory()->create(['email' => 'sam@example.com']);

        $this->post('/register', ['name' => 'Sam', 'email' => 'sam@example.com', 'password' => 'password', 'password_confirmation' => 'different'])
            ->assertSessionHasErrors(['email', 'password']);

        $this->assertGuest();
        $this->assertSame(1, User::count());
    }

    public function test_a_user_signs_in_and_out(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);

        $this->post('/logout');
        $this->assertGuest();
    }

    public function test_sign_in_is_limited_to_five_tries_a_minute(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $_) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_two_factor_users_need_their_second_step(): void
    {
        $user = User::factory()->withTwoFactor()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();

        $this->post('/two-factor-challenge', ['recovery_code' => 'wrong']);
        $this->assertGuest();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-1'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_forgotten_password_is_reset_from_the_emailed_link(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
        $token = Notification::sent($user, ResetPassword::class)->sole()->token;
        $reset = fn (string $token) => $this->post('/reset-password', [
            'token' => $token, 'email' => $user->email, 'password' => 'new-password', 'password_confirmation' => 'new-password',
        ]);

        $reset('made-up')->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));

        $reset($token)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    /** Covers routes added later too: every API write must refuse a signed-out visitor. */
    public function test_guests_cannot_call_any_api_write(): void
    {
        $writes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && ! in_array('GET', $route->methods(), true));

        $this->assertNotEmpty($writes);

        foreach ($writes as $route) {
            $method = $route->methods()[0];
            $uri = preg_replace('/\{\w+\}/', '1', $route->uri());

            $this->assertSame(401, $this->json($method, $uri)->status(), "{$method} {$uri} is open to guests");
        }
    }
}
