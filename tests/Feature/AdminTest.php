<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withRole()->create(['name' => 'Ada Admin', 'email' => 'ada@example.com']);
    }

    public function test_only_site_admins_see_the_overview_or_add_people(): void
    {
        // Runs every event, but not the site.
        $this->actingAs(User::factory()->withRole(Role::EVENT_ADMIN)->create());

        $this->getJson('/api/admin')->assertForbidden();
        $this->postJson('/api/admin/users', ['name' => 'New Person'])->assertForbidden();
        $this->assertSame(2, User::count());
    }

    public function test_the_overview_lists_people_with_their_roles_and_clubs(): void
    {
        $club = Club::forceCreate(['name' => 'Home club', 'club_type' => 1, 'active' => true]);
        $sam = User::factory()->create(['name' => 'Sam', 'email' => 'sam@example.com']);
        ClubUser::create(['club_id' => $club->id, 'user_id' => $sam->id]);
        UserRole::create(['user_id' => $sam->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $club->id]);

        $this->actingAs($this->admin)->getJson('/api/admin')
            ->assertOk()
            ->assertJsonPath('counts', ['users' => 2, 'clubs' => 1, 'teams' => 0, 'events' => 0, 'games' => 0])
            ->assertJsonPath('users', [
                ['id' => $this->admin->id, 'name' => 'Ada Admin', 'email' => 'ada@example.com', 'is_admin' => true, 'is_event_admin' => false, 'club_name' => null],
                ['id' => $sam->id, 'name' => 'Sam', 'email' => 'sam@example.com', 'is_admin' => false, 'is_event_admin' => false, 'club_name' => 'Home club'],
            ])
            ->assertJsonPath('clubs', [['id' => $club->id, 'name' => 'Home club', 'admin_names' => ['Sam']]]);
    }

    public function test_people_are_added_with_or_without_an_email(): void
    {
        $this->actingAs($this->admin);

        $this->postJson('/api/admin/users', ['name' => 'With Email', 'email' => ' new@example.com '])
            ->assertCreated()
            ->assertJson(['name' => 'With Email', 'is_admin' => false, 'is_event_admin' => false, 'club_name' => null]);
        $this->assertNotNull(User::firstWhere('email', 'new@example.com')->email_verified_at);

        // Two people without one don't clash.
        foreach (['First Player', 'Second Player'] as $name) {
            $this->postJson('/api/admin/users', ['name' => $name, 'email' => ''])->assertCreated();
            $this->assertNull(User::firstWhere('name', $name)->email);
        }

        $this->postJson('/api/admin/users', ['name' => 'Again', 'email' => 'new@example.com'])->assertJsonValidationErrors('email');
        $this->postJson('/api/admin/users', ['email' => 'nameless@example.com'])->assertJsonValidationErrors('name');
    }

    public function test_roles_of_an_unknown_user_are_not_found(): void
    {
        $this->actingAs($this->admin)
            ->putJson('/api/admin/users/999/roles', ['is_admin' => true, 'is_event_admin' => false])
            ->assertNotFound();
    }
}
