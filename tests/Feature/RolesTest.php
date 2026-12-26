<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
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

        $this->admin = User::factory()->withRole()->create();
        $this->sam = User::factory()->create();
        $this->club = Club::forceCreate(['name' => 'Test club', 'club_type' => 1, 'active' => true]);
    }

    private function setRoles(User $as, User $user, array $roles)
    {
        return $this->actingAs($as)->putJson("/api/admin/users/{$user->id}/roles", $roles + [
            'is_admin' => false,
            'is_event_admin' => false,
        ]);
    }

    public function test_only_site_admins_can_set_roles(): void
    {
        $this->setRoles($this->sam, $this->sam, ['is_admin' => true])->assertForbidden();
        $this->assertFalse($this->sam->hasRole(Role::SITE_ADMIN));
    }

    public function test_site_admin_gives_and_takes_roles(): void
    {
        $this->setRoles($this->admin, $this->sam, ['is_event_admin' => true])
            ->assertOk()
            ->assertJson(['is_admin' => false, 'is_event_admin' => true]);

        $this->setRoles($this->admin, $this->sam, [])
            ->assertOk()
            ->assertJson(['is_event_admin' => false]);
    }

    public function test_saving_site_roles_leaves_club_admins_alone(): void
    {
        UserRole::create(['user_id' => $this->sam->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $this->club->id]);

        $this->setRoles($this->admin, $this->sam, ['is_event_admin' => true])->assertOk();

        $this->assertTrue($this->sam->hasRole(Role::CLUB_ADMIN, $this->club->id));
    }

    public function test_site_admin_cannot_remove_their_own_site_admin(): void
    {
        $this->setRoles($this->admin, $this->admin, ['is_admin' => false])->assertUnprocessable();
        $this->assertTrue($this->admin->hasRole(Role::SITE_ADMIN));
    }

    public function test_a_club_can_have_several_admins(): void
    {
        $alex = User::factory()->create();

        foreach ([$this->sam, $alex] as $user) {
            ClubUser::create(['club_id' => $this->club->id, 'user_id' => $user->id]);
            $this->actingAs($this->admin)->postJson("/api/clubs/{$this->club->id}/users/{$user->id}/admin")->assertNoContent();
        }

        foreach ([$this->sam, $alex] as $user) {
            $this->actingAs($user)->getJson("/api/clubs/{$this->club->id}")->assertJson(['canEdit' => true]);
        }

        $this->actingAs($this->admin)->getJson("/api/clubs/{$this->club->id}")
            ->assertJsonPath('club.admin_ids', [$this->sam->id, $alex->id]);
    }

    public function test_tournament_admin_runs_events_but_not_clubs(): void
    {
        $event = ['name' => 'Spring cup', 'event_type' => 1, 'date_start' => now()->toDateString(), 'date_end' => now()->toDateString(), 'timeouts' => 1];

        $this->actingAs($this->sam)->postJson('/api/events', $event)->assertForbidden();

        UserRole::create(['user_id' => $this->sam->id, 'role_id' => Role::EVENT_ADMIN]);

        $this->actingAs($this->sam)->postJson('/api/events', $event)->assertCreated();
        $this->actingAs($this->sam)->getJson('/api/events/'.Event::first()->id)->assertJson(['canEdit' => true]);
        $this->actingAs($this->sam)->getJson("/api/clubs/{$this->club->id}")->assertJson(['canEdit' => false]);
    }

    public function test_an_event_admin_runs_only_their_event(): void
    {
        $details = ['name' => 'Renamed', 'event_type' => 1, 'date_start' => now()->toDateString(), 'date_end' => now()->toDateString(), 'pitches' => 1, 'timeouts' => 1];
        $mine = Event::forceCreate(['name' => 'Mine'] + $details);
        $other = Event::forceCreate(['name' => 'Other'] + $details);

        $this->actingAs($this->admin)->postJson("/api/events/{$mine->id}/admins", ['user_id' => $this->sam->id])->assertNoContent();

        $this->actingAs($this->sam)->getJson("/api/events/{$mine->id}")->assertJson(['canEdit' => true, 'canAssignAdmins' => false, 'adminChoices' => []])
            ->assertJsonPath('admins.0.id', $this->sam->id);
        $this->actingAs($this->sam)->patchJson("/api/events/{$mine->id}", $details)->assertNoContent();

        $this->actingAs($this->sam)->getJson("/api/events/{$other->id}")->assertJson(['canEdit' => false]);
        $this->actingAs($this->sam)->patchJson("/api/events/{$other->id}", $details)->assertForbidden();
        $this->actingAs($this->sam)->postJson('/api/events', $details)->assertForbidden();
        $this->actingAs($this->sam)->postJson("/api/events/{$mine->id}/admins", ['user_id' => $this->admin->id])->assertForbidden();

        $this->actingAs($this->admin)->getJson("/api/events/{$mine->id}")
            ->assertJsonPath('admins', [['id' => $this->sam->id, 'name' => $this->sam->name, 'team' => null, 'global_role' => null]]);
        $this->actingAs($this->admin)->deleteJson("/api/events/{$mine->id}/admins/{$this->sam->id}")->assertNoContent();
        $this->assertFalse($this->sam->hasRole(Role::EVENT_ADMIN, eventId: $mine->id));
        $this->actingAs($this->sam)->patchJson("/api/events/{$mine->id}", $details)->assertForbidden();
    }

    public function test_a_global_event_admin_can_add_event_admins(): void
    {
        $event = Event::forceCreate(['name' => 'Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $alex = User::factory()->create();
        UserRole::create(['user_id' => $this->sam->id, 'role_id' => Role::EVENT_ADMIN]);

        $this->actingAs($this->sam)->postJson("/api/events/{$event->id}/admins", ['user_id' => $alex->id])->assertNoContent();
        $this->actingAs($alex)->getJson("/api/events/{$event->id}")->assertJson(['canEdit' => true]);

        // A global event admin who is also added to the event is flagged as global on its staff list.
        $this->actingAs($this->admin)->postJson("/api/events/{$event->id}/admins", ['user_id' => $this->sam->id])->assertNoContent();
        $admins = collect($this->actingAs($this->admin)->getJson("/api/events/{$event->id}")->json('admins'))->keyBy('id');
        $this->assertSame('Global event admin', $admins[$this->sam->id]['global_role']);
        $this->assertNull($admins[$alex->id]['global_role']);

        // A site admin is labelled as such, even if they're also a global event admin.
        UserRole::create(['user_id' => $this->sam->id, 'role_id' => Role::SITE_ADMIN]);
        $this->actingAs($this->admin)->getJson("/api/events/{$event->id}")
            ->assertJsonFragment(['id' => $this->sam->id, 'global_role' => 'Site admin']);
    }

    public function test_admin_choices_suggest_roster_players_then_past_event_admins(): void
    {
        $details = ['event_type' => 1, 'date_start' => now(), 'date_end' => now()];
        $event = Event::forceCreate(['name' => 'Cup'] + $details);
        $earlier = Event::forceCreate(['name' => 'Earlier cup'] + $details);
        $team = Team::forceCreate(['name' => 'Team', 'club_id' => $this->club->id]);

        // Names chosen so plain alphabetical order would put the suggestions last.
        $player = User::factory()->create(['name' => 'Zed Player']);
        $pastAdmin = User::factory()->create(['name' => 'Yan Past']);
        User::factory()->create(['name' => 'Abe Nobody']);
        EventRoster::forceCreate(['event_id' => $event->id, 'team_id' => $team->id, 'user_id' => $player->id]);
        ClubUser::create(['club_id' => $this->club->id, 'user_id' => $player->id]);
        UserRole::create(['user_id' => $pastAdmin->id, 'role_id' => Role::EVENT_ADMIN, 'event_id' => $earlier->id]);
        $this->actingAs($this->admin)->postJson("/api/events/{$event->id}/admins", ['user_id' => $player->id])->assertNoContent();
        $this->actingAs($this->admin)->getJson("/api/events/{$event->id}")
            ->assertJsonPath('admins', [['id' => $player->id, 'name' => 'Zed Player', 'team' => 'Team', 'global_role' => null]]);
        $this->actingAs($this->admin)->deleteJson("/api/events/{$event->id}/admins/{$player->id}")->assertNoContent();

        $choices = $this->actingAs($this->admin)->getJson("/api/events/{$event->id}")->json('adminChoices');

        $this->assertSame(['id' => $player->id, 'name' => 'Zed Player', 'email' => $player->email, 'team' => 'Team', 'club' => 'Test club', 'past_admin' => false, 'global_role' => null], $choices[0]);
        $this->assertSame(['id' => $pastAdmin->id, 'name' => 'Yan Past', 'email' => $pastAdmin->email, 'team' => null, 'club' => null, 'past_admin' => true, 'global_role' => null], $choices[1]);
        $this->assertFalse($choices[2]['past_admin']);

        UserRole::create(['user_id' => $pastAdmin->id, 'role_id' => Role::EVENT_ADMIN]);
        $this->actingAs($this->admin)->getJson("/api/events/{$event->id}")->assertJsonPath('adminChoices.1.global_role', 'Global event admin');

        // Emails are for site admins only.
        $this->actingAs($pastAdmin)->getJson("/api/events/{$event->id}")
            ->assertJsonPath('adminChoices.0.name', 'Zed Player')
            ->assertJsonPath('adminChoices.0.email', null);
    }

    public function test_only_site_and_club_admins_edit_rosters(): void
    {
        $event = Event::forceCreate(['name' => 'Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $team = Team::forceCreate(['name' => 'Team', 'club_id' => $this->club->id]);
        EventTeam::forceCreate(['event_id' => $event->id, 'team_id' => $team->id, 'active' => 1]);
        $player = User::factory()->create();
        ClubUser::create(['club_id' => $this->club->id, 'user_id' => $player->id]);
        $url = "/api/events/{$event->id}/teams/{$team->id}/roster";

        $globalEventAdmin = User::factory()->withRole(Role::EVENT_ADMIN)->create();
        $thisEventAdmin = User::factory()->create();
        UserRole::create(['user_id' => $thisEventAdmin->id, 'role_id' => Role::EVENT_ADMIN, 'event_id' => $event->id]);

        foreach ([$globalEventAdmin, $thisEventAdmin] as $user) {
            $this->actingAs($user)->getJson("/api/events/{$event->id}")->assertJsonPath('rosters.0.canManage', false);
            $this->actingAs($user)->postJson($url, ['user_id' => $player->id])->assertForbidden();
        }

        UserRole::create(['user_id' => $this->sam->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $this->club->id]);
        $this->actingAs($this->sam)->getJson("/api/events/{$event->id}")->assertJsonPath('rosters.0.canManage', true);
        $this->actingAs($this->sam)->postJson($url, ['user_id' => $player->id])->assertCreated();

        $this->actingAs($this->admin)->deleteJson("{$url}/{$player->id}")->assertSuccessful();
    }

    public function test_the_event_page_offers_exactly_the_rosters_each_person_can_edit(): void
    {
        $event = Event::forceCreate(['name' => 'Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $otherClub = Club::forceCreate(['name' => 'Other club', 'club_type' => 1, 'active' => true]);
        $teams = [];

        foreach (['A own' => $this->club->id, 'B other' => $otherClub->id, 'C no club' => 0] as $name => $clubId) {
            $teams[] = $team = Team::forceCreate(['name' => $name, 'club_id' => $clubId]);
            EventTeam::create(['event_id' => $event->id, 'team_id' => $team->id, 'active' => 1]);
        }

        $clubAdmin = User::factory()->create();
        UserRole::create(['user_id' => $clubAdmin->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $this->club->id]);
        // Club admin of no club in particular, or for one event only, is not a role anyone has: it must open nothing.
        $oddRoles = User::factory()->create();
        UserRole::create(['user_id' => $oddRoles->id, 'role_id' => Role::CLUB_ADMIN]);
        UserRole::create(['user_id' => $oddRoles->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $this->club->id, 'event_id' => $event->id]);
        $eventAdmin = User::factory()->withRole(Role::EVENT_ADMIN)->create();
        $member = User::factory()->create();
        ClubUser::create(['club_id' => $this->club->id, 'user_id' => $member->id]);

        $this->getJson("/api/events/{$event->id}")->assertJsonPath('rosters.*.canManage', [false, false, false]);

        foreach ([
            [$this->admin, [true, true, true]],
            [$clubAdmin, [true, false, false]],
            [$oddRoles, [false, false, false]],
            [$eventAdmin, [false, false, false]],
            [$member, [false, false, false]],
        ] as [$user, $expected]) {
            $this->actingAs($user)->getJson("/api/events/{$event->id}")->assertJsonPath('rosters.*.canManage', $expected);

            // The page and the roster endpoints check separately, so hold them to the same answer: allowed gets as far as "not on it".
            foreach ($teams as $i => $team) {
                $this->deleteJson("/api/events/{$event->id}/teams/{$team->id}/roster/{$member->id}")->assertStatus($expected[$i] ? 404 : 403);
            }
        }
    }
}
