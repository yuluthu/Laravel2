<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use App\Support\UkPlaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClubsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $clubAdmin;

    private User $player;

    private Club $club;

    private Club $other;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->admin = User::factory()->withRole()->create();
        $this->clubAdmin = User::factory()->create();
        $this->player = User::factory()->create();
        $this->club = Club::forceCreate(['name' => 'Home club', 'club_type' => 1, 'active' => true]);
        $this->other = Club::forceCreate(['name' => 'Other club', 'club_type' => 2, 'active' => false]);
        UserRole::create(['user_id' => $this->clubAdmin->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $this->club->id]);
    }

    private function details(array $changes = []): array
    {
        return $changes + ['name' => 'Bristol Bears', 'club_type' => 1, 'location' => UkPlaces::all()[0], 'active' => true];
    }

    private function logo(string $name = 'logo.png', string $type = 'image/png', int $kilobytes = 10): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, $type);
    }

    public function test_everyone_sees_the_clubs_but_only_site_admins_get_the_people_list(): void
    {
        Team::forceCreate(['name' => 'Firsts', 'club_id' => $this->club->id]);
        ClubUser::create(['club_id' => $this->club->id, 'user_id' => $this->player->id]);

        $this->getJson('/api/clubs')
            ->assertOk()
            ->assertJson(['canAssignAdmin' => false])
            ->assertJsonPath('adminChoices', [])
            ->assertJsonPath('clubs', [
                ['id' => $this->club->id, 'name' => 'Home club', 'logo' => null, 'club_type' => 1, 'active' => true, 'teams_count' => 1, 'players_count' => 1],
                ['id' => $this->other->id, 'name' => 'Other club', 'logo' => null, 'club_type' => 2, 'active' => false, 'teams_count' => 0, 'players_count' => 0],
            ]);

        $this->actingAs($this->admin)->getJson('/api/clubs')->assertJson(['canAssignAdmin' => true])->assertJsonCount(3, 'adminChoices')
            // Tells people with the same name apart.
            ->assertJsonFragment(['id' => $this->player->id, 'name' => $this->player->name, 'email' => $this->player->email]);
    }

    public function test_a_new_club_comes_with_a_team_its_admin_and_its_creator_as_a_member(): void
    {
        $id = $this->actingAs($this->admin)
            ->postJson('/api/clubs', $this->details(['admin_id' => $this->player->id, 'logo' => $this->logo()]))
            ->assertCreated()
            ->json('id');

        Storage::disk('public')->assertExists(Club::find($id)->logo);
        $this->assertSame('Bristol Bears', Team::where('club_id', $id)->sole()->name);
        $this->assertTrue($this->player->hasRole(Role::CLUB_ADMIN, $id));
        $this->assertEqualsCanonicalizing([$this->admin->id, $this->player->id], ClubUser::where('club_id', $id)->pluck('user_id')->all());

        // A person belongs to one club, so making a second leaves them where they are.
        $second = $this->postJson('/api/clubs', $this->details(['name' => 'Second club']))->assertCreated()->json('id');
        $this->assertFalse(ClubUser::where('club_id', $second)->exists());
    }

    public function test_an_admin_who_is_already_in_a_club_is_refused_and_nothing_is_left_behind(): void
    {
        ClubUser::create(['club_id' => $this->other->id, 'user_id' => $this->player->id]);

        $this->actingAs($this->admin)
            ->postJson('/api/clubs', $this->details(['admin_id' => $this->player->id, 'logo' => $this->logo()]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.admin_id.0', 'That player is already associated with a club.');

        $this->assertSame(2, Club::count());
        $this->assertSame(0, Team::count());
        $this->assertFalse(UserRole::where('user_id', $this->player->id)->exists());
        $this->assertSame($this->other->id, (int) ClubUser::sole()->club_id);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_creator_who_makes_themselves_club_admin_is_a_member_once(): void
    {
        $id = $this->actingAs($this->admin)
            ->postJson('/api/clubs', $this->details(['admin_id' => $this->admin->id]))
            ->assertCreated()
            ->json('id');

        $this->assertSame($this->admin->id, (int) ClubUser::where('club_id', $id)->sole()->user_id);
        $this->assertTrue(UserRole::where(['role_id' => Role::CLUB_ADMIN, 'club_id' => $id, 'user_id' => $this->admin->id])->exists());
    }

    public function test_only_site_admins_create_clubs(): void
    {
        $this->actingAs($this->clubAdmin)->postJson('/api/clubs', $this->details())->assertForbidden();
        $this->assertSame(2, Club::count());
    }

    public function test_bad_club_details_are_refused(): void
    {
        Team::forceCreate(['name' => 'Taken team', 'club_id' => $this->other->id]);
        $this->actingAs($this->admin);
        $bad = [
            'name' => ['Home club', 'Four', 'Taken team'],
            'club_type' => [3],
            'location' => ['Atlantis'],
            'logo' => [$this->logo('logo.svg', 'image/svg+xml'), $this->logo(kilobytes: 2049)],
            'admin_id' => [999],
        ];

        foreach ($bad as $field => $values) {
            foreach ($values as $value) {
                $this->postJson('/api/clubs', $this->details([$field => $value]))->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }

        $this->assertSame(2, Club::count());
    }

    public function test_a_club_admin_edits_only_their_own_club(): void
    {
        $this->actingAs($this->clubAdmin);

        $this->patchJson("/api/clubs/{$this->club->id}", $this->details(['active' => false]))->assertNoContent();
        $this->assertSame('Bristol Bears', $this->club->fresh()->name);
        $this->assertFalse((bool) $this->club->fresh()->active);

        // Keeping its own name isn't a clash.
        $this->patchJson("/api/clubs/{$this->club->id}", $this->details())->assertNoContent();
        $this->patchJson("/api/clubs/{$this->club->id}", $this->details(['name' => 'Other club']))->assertJsonValidationErrors('name');

        $this->patchJson("/api/clubs/{$this->other->id}", $this->details())->assertForbidden();
        $this->patchJson('/api/clubs/999', $this->details())->assertNotFound();
    }

    public function test_a_new_logo_replaces_the_old_file_and_no_logo_keeps_it(): void
    {
        $this->actingAs($this->clubAdmin);
        // Files go as a POST with this header, as the page's api() helper sends them.
        $upload = fn () => $this->postJson(
            "/api/clubs/{$this->club->id}",
            $this->details(['logo' => $this->logo()]),
            ['X-HTTP-METHOD-OVERRIDE' => 'PATCH'],
        )->assertNoContent();

        $upload();
        $first = $this->club->fresh()->logo;
        Storage::disk('public')->assertExists($first);

        $this->patchJson("/api/clubs/{$this->club->id}", $this->details())->assertNoContent();
        $this->assertSame($first, $this->club->fresh()->logo);

        $upload();
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($this->club->fresh()->logo);
    }

    public function test_a_failed_save_keeps_the_old_logo_file(): void
    {
        $old = $this->logo()->store('clubs', 'public');
        $this->club->forceFill(['logo' => $old])->save();
        DB::beforeExecuting(function (string $query) {
            throw_if(str_starts_with($query, 'update "clubs"'), 'The database is down.');
        });

        $this->actingAs($this->clubAdmin)->postJson(
            "/api/clubs/{$this->club->id}",
            $this->details(['logo' => $this->logo()]),
            ['X-HTTP-METHOD-OVERRIDE' => 'PATCH'],
        )->assertServerError();

        $this->assertSame($old, $this->club->fresh()->logo);
        Storage::disk('public')->assertExists($old);
    }

    public function test_a_club_admin_adds_and_removes_their_members(): void
    {
        $this->actingAs($this->clubAdmin);
        $add = fn (Club $club) => $this->postJson("/api/clubs/{$club->id}/users", ['user_id' => $this->player->id]);
        $member = "users/{$this->player->id}";

        $add($this->other)->assertForbidden();
        $add($this->club)->assertNoContent();
        $add($this->club)->assertJsonPath('errors.user_id.0', 'That player is already associated with a club.');

        $this->deleteJson("/api/clubs/{$this->other->id}/{$member}")->assertForbidden();
        $this->deleteJson("/api/clubs/{$this->club->id}/{$member}")->assertNoContent();
        $this->deleteJson("/api/clubs/{$this->club->id}/{$member}")->assertNotFound();
        $this->assertFalse(ClubUser::where('user_id', $this->player->id)->exists());
    }

    public function test_leaving_a_club_ends_its_rosters_for_events_still_to_come(): void
    {
        $mine = Team::forceCreate(['name' => 'Home firsts', 'club_id' => $this->club->id]);
        $theirs = Team::forceCreate(['name' => 'Other firsts', 'club_id' => $this->other->id]);
        ClubUser::create(['club_id' => $this->club->id, 'user_id' => $this->player->id]);
        $roster = function (string $event, int $days, Team $team, User $player) {
            $date = today()->addDays($days);
            $id = Event::forceCreate(['name' => $event, 'event_type' => 1, 'date_start' => $date, 'date_end' => $date])->id;

            return EventRoster::create(['event_id' => $id, 'team_id' => $team->id, 'user_id' => $player->id])->id;
        };
        $roster('Tomorrow', 1, $mine, $this->player);
        $kept = [
            // Already played, or being played: its results are about that team.
            $roster('Yesterday', -1, $mine, $this->player),
            $roster('Today', 0, $mine, $this->player),
            $roster('Another club', 2, $theirs, $this->player),
            $roster('Another player', 3, $mine, $this->clubAdmin),
        ];

        $this->actingAs($this->clubAdmin)->deleteJson("/api/clubs/{$this->club->id}/users/{$this->player->id}")->assertNoContent();

        $this->assertSame($kept, EventRoster::orderBy('id')->pluck('id')->all());
    }

    public function test_only_members_can_be_made_club_admin_and_leaving_the_club_ends_it(): void
    {
        $url = "/api/clubs/{$this->club->id}/users/{$this->player->id}";
        $this->actingAs($this->admin);

        $this->postJson("{$url}/admin")->assertJsonPath('errors.user_id.0', 'Choose a player from this club.');

        ClubUser::create(['club_id' => $this->club->id, 'user_id' => $this->player->id]);
        $this->postJson("{$url}/admin")->assertNoContent();
        $this->assertTrue($this->player->hasRole(Role::CLUB_ADMIN, $this->club->id));

        $this->deleteJson($url)->assertNoContent();
        $this->assertFalse($this->player->hasRole(Role::CLUB_ADMIN, $this->club->id));
    }

    public function test_club_admins_cannot_choose_club_admins(): void
    {
        ClubUser::create(['club_id' => $this->club->id, 'user_id' => $this->player->id]);
        $url = "/api/clubs/{$this->club->id}/users";

        $this->actingAs($this->clubAdmin);
        $this->postJson("{$url}/{$this->player->id}/admin")->assertForbidden();
        $this->deleteJson("{$url}/{$this->clubAdmin->id}/admin")->assertForbidden();

        $this->actingAs($this->admin);
        $this->deleteJson("{$url}/{$this->clubAdmin->id}/admin")->assertNoContent();
        $this->deleteJson("{$url}/{$this->clubAdmin->id}/admin")->assertNotFound();
        $this->assertFalse($this->clubAdmin->hasRole(Role::CLUB_ADMIN, $this->club->id));
    }

    public function test_the_club_page_hides_the_player_picker_from_visitors(): void
    {
        $this->getJson("/api/clubs/{$this->club->id}")
            ->assertOk()
            ->assertJson(['canEdit' => false, 'canAssignAdmin' => false])
            ->assertJsonPath('users', []);
        $this->getJson('/api/clubs/999')->assertNotFound();
    }
}
