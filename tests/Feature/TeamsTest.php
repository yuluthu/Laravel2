<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamsTest extends TestCase
{
    use RefreshDatabase;

    private User $clubAdmin;

    private Club $club;

    private Club $other;

    private Team $mine;

    private Team $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clubAdmin = User::factory()->create();
        $this->club = Club::forceCreate(['name' => 'Home club', 'club_type' => 1, 'active' => true]);
        $this->other = Club::forceCreate(['name' => 'Other club', 'club_type' => 1, 'active' => true]);
        $this->mine = Team::forceCreate(['name' => 'Home firsts', 'club_id' => $this->club->id]);
        $this->theirs = Team::forceCreate(['name' => 'Other firsts', 'club_id' => $this->other->id]);
        UserRole::create(['user_id' => $this->clubAdmin->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $this->club->id]);
    }

    public function test_the_list_holds_only_clubs_the_user_runs(): void
    {
        $this->getJson('/api/teams')->assertUnauthorized();

        $this->actingAs(User::factory()->create())->getJson('/api/teams')->assertExactJson(['clubs' => [], 'teams' => []]);
        $this->actingAs($this->clubAdmin)->getJson('/api/teams')
            ->assertJsonPath('clubs.*.id', [$this->club->id])
            ->assertJsonPath('teams.*.id', [$this->mine->id]);
        $this->actingAs(User::factory()->withRole()->create())->getJson('/api/teams')
            ->assertJsonPath('teams.*.id', [$this->mine->id, $this->theirs->id]);
    }

    public function test_a_club_admin_creates_teams_for_their_own_club_only(): void
    {
        $this->actingAs($this->clubAdmin);
        $create = fn (string $name, Club $club) => $this->postJson('/api/teams', ['name' => $name, 'club_id' => $club->id]);

        $create('Home seconds', $this->club)->assertCreated()->assertJson(['name' => 'Home seconds', 'shorthand_name' => null, 'club_id' => $this->club->id]);
        $create('Sneaky team', $this->other)->assertForbidden();
        $create('Other firsts', $this->club)->assertJsonValidationErrors('name');

        $this->assertSame(3, Team::count());
    }

    public function test_a_team_cannot_be_moved_to_or_taken_from_a_club_the_user_does_not_run(): void
    {
        $this->actingAs($this->clubAdmin);
        $move = fn (Team $team, Club $club) => $this->patchJson("/api/teams/{$team->id}", ['name' => 'New name', 'club_id' => $club->id]);

        $move($this->mine, $this->other)->assertForbidden();
        $move($this->theirs, $this->club)->assertForbidden();
        $this->patchJson('/api/teams/999', ['name' => 'New name', 'club_id' => $this->club->id])->assertNotFound();
        $this->assertSame('Home firsts', $this->mine->fresh()->name);
        $this->assertSame('Other firsts', $this->theirs->fresh()->name);

        $move($this->mine, $this->club)->assertNoContent();
        $this->assertSame('New name', $this->mine->fresh()->name);
    }

    public function test_deleting_a_team_takes_it_off_events_and_rosters(): void
    {
        foreach ([$this->mine, $this->theirs] as $team) {
            EventTeam::create(['event_id' => 1, 'team_id' => $team->id, 'active' => 1]);
            EventRoster::create(['event_id' => 1, 'team_id' => $team->id, 'user_id' => User::factory()->create()->id]);
        }
        $this->actingAs($this->clubAdmin);

        $this->deleteJson("/api/teams/{$this->theirs->id}")->assertForbidden();
        $this->deleteJson("/api/teams/{$this->mine->id}")->assertNoContent();
        $this->deleteJson("/api/teams/{$this->mine->id}")->assertNotFound();

        // The other club's rows are untouched.
        $this->assertEquals([$this->theirs->id], Team::pluck('id')->all());
        $this->assertEquals([$this->theirs->id], EventTeam::pluck('team_id')->all());
        $this->assertEquals([$this->theirs->id], EventRoster::pluck('team_id')->all());
    }

    public function test_a_team_with_a_fixture_on_either_side_cannot_be_deleted(): void
    {
        $this->actingAs(User::factory()->withRole()->create());
        Game::forceCreate(['event_id' => '1', 'team_a_id' => $this->theirs->id, 'team_b_id' => $this->mine->id, 'start_time' => now()]);

        foreach ([$this->mine, $this->theirs] as $team) {
            $this->deleteJson("/api/teams/{$team->id}")->assertUnprocessable()->assertJsonValidationErrors('delete');
            $this->assertModelExists($team);
        }
    }
}
