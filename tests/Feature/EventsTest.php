<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EventsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $player;

    private Club $club;

    private Event $event;

    private Team $home;

    private Team $away;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withRole()->create();
        $this->player = User::factory()->create(['name' => 'Pat Player']);
        $this->club = Club::forceCreate(['name' => 'Home club', 'club_type' => 1, 'active' => true]);
        ClubUser::create(['club_id' => $this->club->id, 'user_id' => $this->player->id]);
        $this->event = Event::forceCreate(['name' => 'Spring cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $this->home = Team::forceCreate(['name' => 'Home', 'club_id' => $this->club->id]);
        $this->away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
    }

    private function signUp(Team ...$teams): void
    {
        foreach ($teams as $team) {
            EventTeam::create(['event_id' => $this->event->id, 'team_id' => $team->id, 'active' => 1]);
        }
    }

    private function roster(Team $team, string $rest = ''): string
    {
        return "/api/events/{$this->event->id}/teams/{$team->id}/roster{$rest}";
    }

    public function test_events_are_listed_newest_first(): void
    {
        $later = Event::forceCreate(['name' => 'Summer cup', 'event_type' => 2, 'date_start' => now()->addMonth(), 'date_end' => now()->addMonth()]);

        $this->getJson('/api/events')
            ->assertOk()
            ->assertJson(['canCreate' => false])
            ->assertJsonPath('events.*.id', [$later->id, $this->event->id])
            ->assertJsonPath('events.1.date_start', now()->toDateString());
        $this->actingAs($this->admin)->getJson('/api/events')->assertJson(['canCreate' => true]);
        $this->getJson('/api/events/999')->assertNotFound();
        $this->getJson('/api/events/999/stats')->assertNotFound();
    }

    public function test_bad_event_details_are_refused(): void
    {
        $this->actingAs($this->admin);
        $details = ['name' => 'Autumn cup', 'event_type' => 1, 'date_start' => '2026-10-02', 'date_end' => '2026-10-02'];

        foreach (['name' => 'Spring cup', 'event_type' => 4, 'date_end' => '2026-10-01'] as $field => $value) {
            $this->postJson('/api/events', [$field => $value] + $details)->assertJsonValidationErrors($field);
        }

        // One day long is fine.
        $this->postJson('/api/events', $details)->assertCreated()->assertJson($details);
    }

    public function test_the_event_logo_is_replaced_by_its_admins_only(): void
    {
        Storage::fake('public');
        $url = "/api/events/{$this->event->id}";
        $save = fn (array $logo = []) => $this->patchJson($url, $logo + [
            'name' => 'Spring cup', 'event_type' => 1, 'date_start' => now()->toDateString(), 'date_end' => now()->toDateString(), 'pitches' => 1, 'timeouts' => 1,
        ]);
        $file = fn (string $name = 'logo.png', string $type = 'image/png', int $kilobytes = 10) => ['logo' => UploadedFile::fake()->create($name, $kilobytes, $type)];

        $this->actingAs($this->player);
        $save($file())->assertForbidden();
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->actingAs($this->admin);
        $save($file())->assertNoContent();
        $first = $this->event->fresh()->logo;
        $save($file())->assertNoContent();
        $second = $this->event->fresh()->logo;
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
        $this->getJson($url)->assertJsonPath('event.logo', '/storage/'.$second);

        $save($file('logo.svg', 'image/svg+xml'))->assertJsonValidationErrors('logo');
        $save($file(kilobytes: 2049))->assertJsonValidationErrors('logo');
        // Saving without a file keeps the logo.
        $save()->assertNoContent();
        $this->assertSame($second, $this->event->fresh()->logo);
        Storage::disk('public')->assertExists($second);
    }

    public function test_an_events_page_takes_no_more_queries_with_more_teams(): void
    {
        $queries = 0;
        $roleQueries = 0;
        DB::listen(function ($query) use (&$queries, &$roleQueries) {
            $queries++;
            $roleQueries += (int) str_contains($query->sql, 'user_roles');
        });
        $count = function () use (&$queries) {
            $queries = 0;
            $this->getJson("/api/events/{$this->event->id}")->assertOk();

            return $queries;
        };
        $this->signUp($this->home, $this->away);

        $asGuest = $count();
        $this->assertSame(0, $roleQueries);
        // A fresh copy each time, as is_admin is remembered on the user.
        $asMember = function () use ($count) {
            $this->actingAs($this->player->fresh());

            return $count();
        };
        $withTwoTeams = $asMember();

        foreach (range(1, 10) as $i) {
            $club = Club::forceCreate(['name' => "Club {$i}", 'club_type' => 1, 'active' => true]);
            $this->signUp(Team::forceCreate(['name' => "Team {$i}", 'club_id' => $club->id]));
        }

        $this->assertSame($withTwoTeams, $asMember());
        $this->app['auth']->forgetGuards();
        $this->assertSame($asGuest, $count());
    }

    public function test_teams_sign_up_once_and_only_until_the_event_starts(): void
    {
        $url = "/api/events/{$this->event->id}/teams";
        $page = "/api/events/{$this->event->id}";

        $this->actingAs($this->player)->postJson($url, ['team_id' => $this->home->id])->assertForbidden();

        $this->actingAs($this->admin)->getJson($page)->assertJsonPath('availableTeams.*.name', ['Away', 'Home']);
        $this->postJson($url, ['team_id' => $this->home->id])
            ->assertCreated()
            ->assertExactJson(['id' => $this->home->id, 'name' => 'Home', 'club_name' => 'Home club', 'active' => true]);
        $this->postJson($url, ['team_id' => $this->home->id])->assertJsonValidationErrors('team_id');
        $this->getJson($page)
            ->assertJsonPath('teams.*.name', ['Home'])
            ->assertJsonPath('availableTeams.*.name', ['Away']);

        $this->event->forceFill(['date_start' => now()->subDay()])->save();
        $this->postJson($url, ['team_id' => $this->away->id])->assertJsonPath('errors.team_id.0', 'That event has already started.');
        // Started but not over: games can still be added, teams can't.
        $this->getJson($page)
            ->assertJson(['canAddTeams' => false, 'canAddGames' => true])
            ->assertJsonPath('availableTeams', []);
    }

    public function test_a_roster_takes_the_clubs_own_players_once_per_event(): void
    {
        $seconds = Team::forceCreate(['name' => 'Seconds', 'club_id' => $this->club->id]);
        $this->signUp($this->home, $seconds);
        $this->actingAs($this->admin);

        $this->postJson($this->roster($this->away), ['user_id' => $this->player->id])->assertNotFound(); // not signed up
        $this->postJson($this->roster($this->home), ['user_id' => $this->admin->id])
            ->assertJsonPath('errors.user_id.0', 'Choose a player from that club.');
        $this->postJson($this->roster($this->home), ['user_id' => $this->player->id, 'shirt_number' => 100])
            ->assertJsonValidationErrors('shirt_number');

        $this->getJson("/api/events/{$this->event->id}")->assertJsonPath('rosters.0.available.*.id', [$this->player->id]);
        $this->postJson($this->roster($this->home), ['user_id' => $this->player->id, 'shirt_number' => 0])
            ->assertCreated()
            ->assertJsonPath('0.players', [['id' => $this->player->id, 'name' => 'Pat Player', 'shirt_number' => 0]])
            ->assertJsonPath('0.available', [])
            ->assertJsonPath('1.available', []);
        $this->postJson($this->roster($seconds), ['user_id' => $this->player->id])
            ->assertJsonPath('errors.user_id.0', 'That player is already on a roster for this event.');
    }

    public function test_a_shirt_number_is_changed_cleared_and_the_player_removed(): void
    {
        $this->signUp($this->home);
        EventRoster::create(['event_id' => $this->event->id, 'team_id' => $this->home->id, 'user_id' => $this->player->id, 'shirt_number' => 7]);
        $entry = $this->roster($this->home, "/{$this->player->id}");

        $this->actingAs($this->player);
        $this->patchJson($entry, ['shirt_number' => 8])->assertForbidden();
        $this->deleteJson($entry)->assertForbidden();

        $this->actingAs($this->admin);
        // Saving the same number again doesn't clash with themselves.
        $this->patchJson($entry, ['shirt_number' => 7])->assertOk();
        $this->patchJson($entry, ['shirt_number' => 8])->assertJsonPath('0.players.0.shirt_number', 8);
        $this->patchJson($entry, ['shirt_number' => null])->assertJsonPath('0.players.0.shirt_number', null);

        $this->deleteJson($entry)->assertOk()->assertJsonPath('0.players', []);
        $this->deleteJson($entry)->assertNotFound();
        $this->patchJson($entry, ['shirt_number' => 8])->assertNotFound();
    }

    public function test_stats_add_up_goals_flag_catches_and_cards_but_not_removed_ones(): void
    {
        $this->signUp($this->home, $this->away);
        $game = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()]);
        $elsewhere = Game::forceCreate(['event_id' => '999', 'team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()]);
        $keeper = User::factory()->create(['name' => 'Ash Keeper']);
        $record = fn (Team $team, int $type, ?User $player = null, array $changes = []) => GameEvent::create($changes + [
            'game_id' => $game->id, 'team_id' => $team->id, 'type_id' => $type, 'player_id' => $player?->id, 'reverted' => 0,
        ]);

        $record($this->home, GameEvent::GOAL, $this->player);
        $record($this->home, GameEvent::GOAL, $this->player);
        $record($this->home, GameEvent::GOAL); // nobody credited: counts for the team only
        $record($this->home, GameEvent::GOAL, $this->player, ['reverted' => 1]);
        $record($this->home, GameEvent::GOAL, $this->player, ['game_id' => $elsewhere->id]);
        $record($this->home, GameEvent::BLUE_CARD, $this->player);
        $record($this->away, GameEvent::FLAG_CATCH, $keeper);
        $record($this->away, GameEvent::GOAL, $keeper);
        $record($this->away, GameEvent::YELLOW_CARD, $keeper);
        $record($this->away, GameEvent::RED_CARD, $keeper);

        $this->getJson("/api/events/{$this->event->id}/stats")
            ->assertOk()
            ->assertJsonPath('teams', [
                ['id' => $this->away->id, 'name' => 'Away', 'club_logo' => null, 'scored' => 4, 'conceded' => 3],
                ['id' => $this->home->id, 'name' => 'Home', 'club_logo' => null, 'scored' => 3, 'conceded' => 4],
            ])
            ->assertJsonPath('players', [
                ['id' => $this->player->id, 'name' => 'Pat Player', 'team_name' => 'Home', 'club_logo' => null, 'goals' => 2, 'yellow_cards' => 0, 'red_cards' => 0, 'blue_cards' => 1],
                ['id' => $keeper->id, 'name' => 'Ash Keeper', 'team_name' => 'Away', 'club_logo' => null, 'goals' => 1, 'yellow_cards' => 1, 'red_cards' => 1, 'blue_cards' => 0],
            ]);
    }
}
