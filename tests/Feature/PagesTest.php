<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    #[DataProvider('publicPages')]
    public function test_guests_can_open_public_pages(string $url, string $component, array $props = []): void
    {
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component($component)->whereAll($props));
    }

    public static function publicPages(): array
    {
        return [
            'home' => ['/', 'welcome', ['canRegister' => true, 'board.fixtures' => []]],
            'clubs' => ['/clubs', 'clubs/index'],
            'club' => ['/clubs/3/teams', 'clubs/teams', ['clubId' => 3]],
            'events' => ['/events', 'events/index'],
            'event' => ['/events/4', 'events/show', ['eventId' => 4]],
            'game' => ['/events/4/games/5', 'events/game', ['eventId' => 4, 'gameId' => 5]],
            'stream' => ['/events/4/games/5/stream', 'events/game', ['eventId' => 4, 'gameId' => 5, 'watching' => true]],
            'login' => ['/login', 'auth/login'],
            'register' => ['/register', 'auth/register'],
            'forgot password' => ['/forgot-password', 'auth/forgot-password'],
            'reset password' => ['/reset-password/abc?email=sam@example.com', 'auth/reset-password', ['token' => 'abc', 'email' => 'sam@example.com']],
        ];
    }

    #[DataProvider('privatePages')]
    public function test_private_pages_need_a_signed_in_user(string $url, string $component): void
    {
        $this->get($url)->assertRedirect('/login');

        $this->actingAs(User::factory()->create())->get($url)->assertOk()->assertInertia(fn ($page) => $page->component($component));
    }

    public static function privatePages(): array
    {
        return [
            ['/dashboard', 'dashboard'],
            ['/notifications', 'notifications'],
            ['/settings/profile', 'settings/profile'],
            ['/settings/appearance', 'settings/appearance'],
            ['/settings/account', 'settings/account'],
        ];
    }

    public function test_the_admin_page_is_for_site_admins(): void
    {
        $this->get('/admin')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
        $this->actingAs(User::factory()->withRole()->create())->get('/admin')
            ->assertInertia(fn ($page) => $page->component('admin/index')->where('auth.user.is_admin', true));
    }

    public function test_the_signed_in_users_secrets_stay_on_the_server(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->has('auth.user.name')
            ->missing('auth.user.password')
            ->missing('auth.user.remember_token')
            ->missing('auth.user.two_factor_secret')
            ->missing('auth.user.two_factor_recovery_codes'));
    }

    public function test_old_tournament_links_redirect_to_events(): void
    {
        $this->get('/tournaments')->assertMovedPermanently()->assertRedirect('/events');
        $this->get('/tournaments/4/games/5')->assertMovedPermanently()->assertRedirect('/events/4/games/5');
    }

    public function test_the_home_page_still_opens_when_the_board_cannot_be_read(): void
    {
        Exceptions::fake();
        Schema::rename('teams', 'teams_gone');

        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page->where('board.fixtures', []));

        Exceptions::assertReportedCount(1);
    }
}
