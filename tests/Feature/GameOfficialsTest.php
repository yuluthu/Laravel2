<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\GameOfficial;
use App\Models\RefereeTest;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRefereeTest;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GameOfficialsTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = 1;

    private const SCOREKEEPER = 5;

    private User $admin;

    private User $ref;

    private Event $event;

    private Team $home;

    private Team $away;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withRole()->create();
        $this->ref = User::factory()->create(['name' => 'Rae Ref']);
        $this->event = Event::forceCreate(['name' => 'Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $this->home = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $this->away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
        $this->game = $this->makeGame($this->home, $this->away, '2026-12-12 10:00:00');
    }

    private function makeGame(Team $a, Team $b, string $start, ?Event $event = null): Game
    {
        return Game::forceCreate([
            'event_id' => (string) ($event ?? $this->event)->id,
            'team_a_id' => $a->id,
            'team_b_id' => $b->id,
            'start_time' => Carbon::parse($start),
        ]);
    }

    private function url(?Game $game = null, string $rest = ''): string
    {
        return '/api/events/'.$this->event->id.'/games/'.($game ?? $this->game)->id.'/officials'.$rest;
    }

    private function assign(User $as, User $user, int $position, int $slot = 1, ?Game $game = null)
    {
        return $this->actingAs($as)->putJson($this->url($game, "/{$position}/{$slot}"), ['user_id' => $user->id]);
    }

    private function pass(User $user, int $test): void
    {
        UserRefereeTest::create(['user_id' => $user->id, 'referee_test_id' => $test]);
    }

    public function test_everyone_sees_officials_but_only_event_admins_change_them(): void
    {
        // Seeded directly, so the read below is a signed-out guest's.
        GameOfficial::create(['game_id' => $this->game->id, 'user_id' => $this->ref->id, 'position' => self::HEAD, 'slot' => 1]);

        $this->getJson($this->url())
            ->assertJson(['canEdit' => false, 'choices' => []])
            ->assertJsonPath('officials.0.name', 'Rae Ref')
            ->assertJsonCount(6, 'positions');

        $player = User::factory()->create();
        $this->assign($player, $player, self::SCOREKEEPER)->assertForbidden();

        $eventAdmin = User::factory()->create();
        UserRole::create(['user_id' => $eventAdmin->id, 'role_id' => Role::EVENT_ADMIN, 'event_id' => $this->event->id]);
        $this->assign($eventAdmin, $player, self::SCOREKEEPER)->assertNoContent();
        $this->actingAs($eventAdmin)->deleteJson($this->url(null, '/'.self::SCOREKEEPER.'/1'))->assertNoContent();
    }

    public function test_a_position_needs_its_test_and_a_slot_that_exists(): void
    {
        $this->assign($this->admin, $this->ref, self::HEAD)
            ->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', "Rae Ref hasn't passed the Head referee test.");

        // Scorekeepers need no test; there are only two of them.
        $this->assign($this->admin, $this->ref, self::SCOREKEEPER, 2)->assertNoContent();
        $this->assign($this->admin, $this->ref, self::SCOREKEEPER, 3)->assertNotFound();
        $this->assign($this->admin, $this->ref, 99)->assertNotFound();
    }

    public function test_players_in_the_game_and_people_already_officiating_it_are_refused(): void
    {
        EventRoster::forceCreate(['event_id' => $this->event->id, 'team_id' => $this->away->id, 'user_id' => $this->ref->id]);
        $this->assign($this->admin, $this->ref, self::SCOREKEEPER)->assertUnprocessable();
        $this->actingAs($this->admin)->getJson($this->url())->assertJsonMissing(['name' => 'Rae Ref']);

        $other = User::factory()->create();
        $this->assign($this->admin, $other, self::SCOREKEEPER, 1)->assertNoContent();
        $this->assign($this->admin, $other, self::SCOREKEEPER, 2)
            ->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', "{$other->name} is already officiating this game.");
    }

    public function test_double_bookings_within_fifty_minutes_are_flagged_not_blocked(): void
    {
        $player = User::factory()->create();
        $third = Team::forceCreate(['name' => 'Third', 'club_id' => 0]);
        $fourth = Team::forceCreate(['name' => 'Fourth', 'club_id' => 0]);

        // Another event's game 50 minutes later: Rae officiates it, the player plays in it.
        $otherEvent = Event::forceCreate(['name' => 'Other', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $clash = $this->makeGame($third, $fourth, '2026-12-12 10:50:00', $otherEvent);
        GameOfficial::create(['game_id' => $clash->id, 'user_id' => $this->ref->id, 'position' => self::SCOREKEEPER, 'slot' => 1]);
        EventRoster::forceCreate(['event_id' => $otherEvent->id, 'team_id' => $third->id, 'user_id' => $player->id]);

        // 51 minutes earlier is far enough away.
        $clear = $this->makeGame($third, $fourth, '2026-12-12 09:09:00');
        GameOfficial::create(['game_id' => $clear->id, 'user_id' => $player->id, 'position' => self::SCOREKEEPER, 'slot' => 1]);

        $this->assign($this->admin, $this->ref, self::SCOREKEEPER, 1)->assertNoContent();
        $this->assign($this->admin, $player, self::SCOREKEEPER, 2)->assertNoContent();

        $officials = collect($this->getJson($this->url())->json('officials'))->keyBy('id');
        $this->assertSame(['Conflict: officiating Third v Fourth at 10:50'], $officials[$this->ref->id]['warnings']);
        $this->assertSame(['Conflict: playing for Third at 10:50'], $officials[$player->id]['warnings']);
    }

    public function test_changes_after_scheduling_are_flagged(): void
    {
        $this->pass($this->ref, RefereeTest::HEAD_REFEREE);
        $this->assign($this->admin, $this->ref, self::HEAD)->assertNoContent();

        UserRefereeTest::where('user_id', $this->ref->id)->delete();
        EventRoster::forceCreate(['event_id' => $this->event->id, 'team_id' => $this->home->id, 'user_id' => $this->ref->id]);

        $this->getJson($this->url())->assertJsonPath('officials.0.warnings', [
            "Now on Home's roster for this game",
            "Hasn't passed the Head referee test",
        ]);
    }

    public function test_choices_put_people_officiating_at_this_event_first(): void
    {
        $alice = User::factory()->create(['name' => 'Alice']);
        $zoe = User::factory()->create(['name' => 'Zoe']);
        $this->pass($zoe, RefereeTest::FLAG_REFEREE);
        $later = $this->makeGame($this->away, $this->home, '2026-12-12 15:00:00');
        GameOfficial::create(['game_id' => $later->id, 'user_id' => $zoe->id, 'position' => self::SCOREKEEPER, 'slot' => 1]);

        // Zoe plays for another team at this event, from a club.
        $club = Club::forceCreate(['name' => 'Zoe club', 'club_type' => 1, 'active' => true]);
        $third = Team::forceCreate(['name' => 'Third', 'club_id' => $club->id]);
        EventRoster::forceCreate(['event_id' => $this->event->id, 'team_id' => $third->id, 'user_id' => $zoe->id]);
        ClubUser::create(['club_id' => $club->id, 'user_id' => $zoe->id]);

        $choices = $this->actingAs($this->admin)->getJson($this->url())->json('choices');

        $this->assertSame([
            'id' => $zoe->id,
            'name' => 'Zoe',
            'team' => 'Third',
            'club' => 'Zoe club',
            'conflict_club' => null,
            'tests' => [RefereeTest::FLAG_REFEREE],
            'officiating_here' => true,
            'warnings' => [],
        ], $choices[0]);
        // Everyone else follows, still in name order; the other users here have random names.
        $rest = array_slice($choices, 1);
        $this->assertContains($alice->id, array_column($rest, 'id'));
        $this->assertNotContains(true, array_column($rest, 'officiating_here'));
        $names = array_column($rest, 'name');
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
    }

    public function test_members_of_a_playing_club_are_flagged_as_a_possible_conflict(): void
    {
        $club = Club::forceCreate(['name' => 'Home club', 'club_type' => 1, 'active' => true]);
        $this->home->update(['club_id' => $club->id]);
        ClubUser::create(['club_id' => $club->id, 'user_id' => $this->ref->id]);

        $choices = collect($this->actingAs($this->admin)->getJson($this->url())->json('choices'))->keyBy('id');

        $this->assertSame('Home club', $choices[$this->ref->id]['conflict_club']);
        $this->assertNull($choices[$this->admin->id]['conflict_club']);
        // Only a warning: they can still be scheduled, and stay flagged once they are.
        $this->assign($this->admin, $this->ref, self::SCOREKEEPER)->assertNoContent();
        $this->getJson($this->url())->assertJsonPath('officials.0.conflict_club', 'Home club');
    }

    public function test_event_admins_see_everyone_who_could_officiate(): void
    {
        $this->pass($this->ref, RefereeTest::FLAG_REFEREE);
        $this->pass($this->ref, RefereeTest::HEAD_REFEREE);
        EventRoster::forceCreate(['event_id' => $this->event->id, 'team_id' => $this->home->id, 'user_id' => $this->ref->id]);
        $later = $this->makeGame($this->away, $this->home, '2026-12-12 15:00:00');
        GameOfficial::create(['game_id' => $later->id, 'user_id' => $this->ref->id, 'position' => self::HEAD, 'slot' => 1]);
        $url = "/api/events/{$this->event->id}/officials";

        $this->actingAs($this->ref)->getJson($url)->assertForbidden();

        $people = collect($this->actingAs($this->admin)->getJson($url)->assertJsonCount(3, 'tests')->json('people'))->keyBy('id');
        $this->assertSame([
            'id' => $this->ref->id,
            'name' => 'Rae Ref',
            'team' => 'Home',
            'club' => null,
            'tests' => [RefereeTest::HEAD_REFEREE, RefereeTest::FLAG_REFEREE],
            'scheduled' => 1,
        ], $people[$this->ref->id]);
        $this->assertSame(0, $people[$this->admin->id]['scheduled']);
    }

    public function test_users_set_their_own_referee_tests(): void
    {
        $profile = ['name' => $this->ref->name, 'email' => $this->ref->email];
        $this->actingAs($this->ref)->patch('/settings/profile', $profile + ['tests' => [RefereeTest::HEAD_REFEREE, RefereeTest::FLAG_REFEREE]])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/settings/profile');
        $this->get('/settings/profile')->assertInertia(fn ($page) => $page
            ->where('refereeTests.0', ['id' => RefereeTest::HEAD_REFEREE, 'name' => 'Head referee', 'passed' => true])
            ->where('refereeTests.1.passed', false));
        $this->assertEqualsCanonicalizing(
            [RefereeTest::HEAD_REFEREE, RefereeTest::FLAG_REFEREE],
            UserRefereeTest::where('user_id', $this->ref->id)->pluck('referee_test_id')->all(),
        );

        $this->actingAs($this->ref)->patch('/settings/profile', $profile)->assertRedirect('/settings/profile');
        $this->assertFalse(UserRefereeTest::where('user_id', $this->ref->id)->exists());

        $this->patch('/settings/profile', $profile + ['tests' => [99]])->assertSessionHasErrors('tests.0');
    }
}
