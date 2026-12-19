<?php

namespace Tests\Feature;

use App\Models\User;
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

        $this->patch('/settings/profile', ['name' => 'Samira', 'email' => 'new@example.com'])->assertSessionHasNoErrors();
        $this->assertSame('new@example.com', $this->user->fresh()->email);
        $this->assertNull($this->user->fresh()->email_verified_at);
    }

    public function test_another_users_email_is_refused(): void
    {
        User::factory()->create(['email' => 'alex@example.com']);

        $this->patch('/settings/profile', ['name' => 'Sam', 'email' => 'alex@example.com'])->assertSessionHasErrors('email');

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

    public function test_deleting_the_account_needs_the_password(): void
    {
        $this->delete('/settings/profile', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertModelExists($this->user);

        $this->delete('/settings/profile', ['password' => 'password'])->assertRedirect('/');
        $this->assertModelMissing($this->user);
        $this->assertGuest();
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
