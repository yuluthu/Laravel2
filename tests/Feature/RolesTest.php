<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubAdmin;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sam;

    private Club $club;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->sam = User::factory()->create();
        $this->club = Club::forceCreate(['name' => 'Test club', 'club_type' => 1, 'active' => true]);
    }

    private function setRoles(User $as, User $user, array $roles)
    {
        return $this->actingAs($as)->putJson("/api/admin/users/{$user->id}/roles", $roles + [
            'is_admin' => false,
            'is_tournament_admin' => false,
            'club_ids' => [],
        ]);
    }

    public function test_only_site_admins_can_set_roles(): void
    {
        $this->setRoles($this->sam, $this->sam, ['is_admin' => true])->assertForbidden();
        $this->assertFalse($this->sam->fresh()->is_admin);
    }

    public function test_site_admin_gives_and_takes_roles(): void
    {
        $this->setRoles($this->admin, $this->sam, ['is_tournament_admin' => true, 'club_ids' => [$this->club->id]])
            ->assertOk()
            ->assertJson([
                'is_admin' => false,
                'is_tournament_admin' => true,
                'admin_clubs' => [['id' => $this->club->id, 'name' => 'Test club']],
            ]);

        $this->setRoles($this->admin, $this->sam, [])
            ->assertOk()
            ->assertJson(['is_tournament_admin' => false, 'admin_clubs' => []]);
        $this->assertFalse(ClubAdmin::where('user_id', $this->sam->id)->exists());
    }

    public function test_site_admin_cannot_remove_their_own_site_admin(): void
    {
        $this->setRoles($this->admin, $this->admin, ['is_admin' => false])->assertUnprocessable();
        $this->assertTrue($this->admin->fresh()->is_admin);
    }

    public function test_a_club_can_have_several_admins(): void
    {
        $alex = User::factory()->create();
        $this->setRoles($this->admin, $this->sam, ['club_ids' => [$this->club->id]])->assertOk();
        $this->setRoles($this->admin, $alex, ['club_ids' => [$this->club->id]])->assertOk();

        foreach ([$this->sam, $alex] as $user) {
            $this->actingAs($user)->getJson("/api/clubs/{$this->club->id}")->assertJson(['canEdit' => true]);
        }

        $this->actingAs($this->admin)->getJson("/api/clubs/{$this->club->id}")
            ->assertJsonPath('club.admin_ids', [$this->sam->id, $alex->id]);
    }

    public function test_tournament_admin_runs_events_but_not_clubs(): void
    {
        $event = ['name' => 'Spring cup', 'event_type' => 1, 'date_start' => now()->toDateString(), 'date_end' => now()->toDateString()];

        $this->actingAs($this->sam)->postJson('/api/events', $event)->assertForbidden();

        $this->sam->update(['is_tournament_admin' => true]);

        $this->actingAs($this->sam)->postJson('/api/events', $event)->assertCreated();
        $this->actingAs($this->sam)->getJson('/api/events/'.Event::first()->id)->assertJson(['canEdit' => true]);
        $this->actingAs($this->sam)->getJson("/api/clubs/{$this->club->id}")->assertJson(['canEdit' => false]);
    }
}
