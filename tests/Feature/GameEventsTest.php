<?php

namespace Tests\Feature;

use App\Events\GameUpdated;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as Events;
use Tests\TestCase;

class GameEventsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $player;

    private Event $event;

    private Team $team;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withRole()->create();
        $this->player = User::factory()->create(['name' => 'Rostered Player']);
        $this->event = Event::forceCreate(['name' => 'Test event', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $this->team = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
        $this->game = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $this->team->id, 'team_b_id' => $away->id, 'start_time' => now()]);
        EventTeam::create(['event_id' => $this->event->id, 'team_id' => $this->team->id, 'active' => 1]);
        EventRoster::create(['event_id' => $this->event->id, 'team_id' => $this->team->id, 'user_id' => $this->player->id, 'shirt_number' => 7]);
    }

    private function goal(): GameEvent
    {
        return GameEvent::create(['game_id' => $this->game->id, 'team_id' => $this->team->id, 'type_id' => GameEvent::GOAL, 'reverted' => 0]);
    }

    private function url(GameEvent $gameEvent): string
    {
        return "/api/events/{$this->event->id}/games/{$this->game->id}/events/{$gameEvent->id}";
    }

    public function test_each_team_gets_the_events_timeouts_a_game(): void
    {
        Events::fake();
        $timeout = fn (int $team) => $this->actingAs($this->admin)->postJson(
            "/api/events/{$this->event->id}/games/{$this->game->id}/events",
            ['type' => 'timeout', 'team_id' => $team, 'minute' => 5, 'second' => 0],
        );

        // One each by default.
        $first = $timeout($this->team->id)->assertCreated();
        $timeout($this->team->id)->assertUnprocessable()->assertJsonPath('errors.type.0', 'That team has no timeouts left.');
        $timeout((int) $this->game->team_b_id)->assertCreated();

        // A timeout removed as a mistake gives the team it back.
        $this->actingAs($this->admin)->deleteJson($this->url(GameEvent::find($first->json('id'))))->assertNoContent();
        $timeout($this->team->id)->assertCreated();

        // An event that allows more.
        $this->event->update(['timeouts' => 3]);
        $this->getJson("/api/events/{$this->event->id}/games/{$this->game->id}")->assertJsonPath('event.timeouts', 3);
        $timeout($this->team->id)->assertCreated();
        $timeout($this->team->id)->assertCreated();
        $timeout($this->team->id)->assertUnprocessable();
    }

    public function test_stats_give_each_player_the_team_they_played_for(): void
    {
        GameEvent::create(['game_id' => $this->game->id, 'team_id' => $this->team->id, 'player_id' => $this->player->id, 'type_id' => GameEvent::GOAL, 'reverted' => 0]);

        $this->actingAs($this->admin)->getJson("/api/events/{$this->event->id}/stats")
            ->assertOk()
            ->assertJsonPath('players.0.name', 'Rostered Player')
            ->assertJsonPath('players.0.team_name', 'Home');
    }

    public function test_a_roster_shirt_number_credits_that_player(): void
    {
        $goal = $this->goal();

        $this->actingAs($this->admin)
            ->patchJson($this->url($goal), ['player_id' => null, 'shirt_number' => 7, 'player_name' => 'Ignored'])
            ->assertOk()
            ->assertJson(['player_id' => $this->player->id, 'player_name' => 'Rostered Player', 'shirt_number' => 7]);
    }

    public function test_an_unknown_shirt_number_keeps_the_typed_name(): void
    {
        $goal = $this->goal();

        $this->actingAs($this->admin)
            ->patchJson($this->url($goal), ['player_id' => null, 'shirt_number' => 12, 'player_name' => 'Guest Player'])
            ->assertOk()
            ->assertJson(['player_id' => null, 'player_name' => 'Guest Player', 'shirt_number' => 12]);
    }

    public function test_a_reason_is_kept_on_cards_only(): void
    {
        $card = GameEvent::create(['game_id' => $this->game->id, 'team_id' => $this->team->id, 'type_id' => GameEvent::YELLOW_CARD, 'reason' => null, 'reverted' => 0]);
        $goal = $this->goal();

        $this->actingAs($this->admin)
            ->patchJson($this->url($card), ['reason' => 'Dangerous tackle'])
            ->assertOk()
            ->assertJson(['reason' => 'Dangerous tackle']);

        $this->actingAs($this->admin)
            ->patchJson($this->url($goal), ['reason' => 'Not a card'])
            ->assertOk()
            ->assertJson(['reason' => null]);
    }

    public function test_nudging_the_clock_leaves_run_time_alone(): void
    {
        $this->freezeTime();
        $clock = "/api/events/{$this->event->id}/games/{$this->game->id}/clock";
        $this->actingAs($this->admin);

        $this->putJson($clock, ['elapsed' => 0, 'running' => true])->assertNoContent();
        $this->travel(30)->seconds();
        // Wind the game clock back to 0:00 while it runs.
        $this->putJson($clock, ['elapsed' => 0, 'running' => true])->assertNoContent();

        $game = $this->game->fresh();
        $this->assertSame(0, (int) $game->clock_elapsed);
        $this->assertSame(30000, (int) $game->clock_run_ms);
    }

    public function test_releasing_a_card_stamps_the_run_time_once(): void
    {
        $card = GameEvent::create(['game_id' => $this->game->id, 'team_id' => $this->team->id, 'type_id' => GameEvent::BLUE_CARD, 'reverted' => 0]);
        $release = $this->url($card).'/release';
        $this->game->forceFill(['clock_run_ms' => 45000])->save();

        $this->actingAs($this->admin)->postJson($release)->assertNoContent();
        $this->game->forceFill(['clock_run_ms' => 50000])->save();
        $this->actingAs($this->admin)->postJson($release)->assertNoContent();

        $this->assertSame(45, (int) $card->fresh()->released_second);
    }

    public function test_only_cards_can_be_released(): void
    {
        $this->actingAs($this->admin)
            ->postJson($this->url($this->goal()).'/release')
            ->assertNotFound();
    }

    public function test_a_player_from_another_team_is_refused(): void
    {
        $goal = $this->goal();
        $stranger = User::factory()->create();

        $this->actingAs($this->admin)
            ->patchJson($this->url($goal), ['player_id' => $stranger->id])
            ->assertStatus(422);
    }

    public function test_only_admins_can_edit_game_events(): void
    {
        $goal = $this->goal();

        $this->actingAs($this->player)
            ->patchJson($this->url($goal), ['shirt_number' => 7])
            ->assertForbidden();
    }

    public function test_editing_or_releasing_tells_other_screens(): void
    {
        Events::fake([GameUpdated::class]);
        $card = GameEvent::create(['game_id' => $this->game->id, 'team_id' => $this->team->id, 'type_id' => GameEvent::YELLOW_CARD, 'reverted' => 0]);
        $this->actingAs($this->admin);

        $this->patchJson($this->url($card), ['reason' => 'Late tackle'])->assertOk();
        $this->postJson($this->url($card).'/release')->assertNoContent();

        Events::assertDispatchedTimes(GameUpdated::class, 2);
    }

    public function test_a_flag_catch_sets_the_target_and_the_game_ends_on_it(): void
    {
        $this->actingAs($this->admin);
        $home = $this->team->id;
        $away = (int) $this->game->team_b_id;
        $record = fn (int $team, string $type) => $this->postJson(
            "/api/events/{$this->event->id}/games/{$this->game->id}/events",
            ['type' => $type, 'team_id' => $team, 'player_id' => '', 'minute' => 25, 'second' => 0],
        )->assertCreated()->json('id');
        $game = fn () => $this->getJson("/api/events/{$this->event->id}/games/{$this->game->id}")->json();

        // Away leads 3-0; the catch levels it at 3-3, so play goes on to 3 more than away had: 6.
        foreach (range(1, 3) as $_) {
            $record($away, 'goal');
        }
        $record($home, 'flag_catch');
        $this->assertSame(6, $game()['targetScore']);
        $this->assertFalse($game()['game']['finished']);

        $record($home, 'goal');
        $record($home, 'goal');
        $this->assertFalse($game()['game']['finished']);
        $last = $record($home, 'goal');
        $this->assertTrue($game()['game']['finished']);

        // Removing the goal that reached the target reopens the game.
        $this->deleteJson("/api/events/{$this->event->id}/games/{$this->game->id}/events/{$last}")->assertNoContent();
        $this->assertFalse($game()['game']['finished']);
    }

    public function test_a_flag_catch_that_puts_the_catcher_ahead_ends_the_game(): void
    {
        $this->actingAs($this->admin)
            ->postJson("/api/events/{$this->event->id}/games/{$this->game->id}/events", ['type' => 'flag_catch', 'team_id' => $this->team->id, 'player_id' => '', 'minute' => 25, 'second' => 0])
            ->assertCreated();

        $this->assertNotNull($this->game->fresh()->finished_at);
    }

    public function test_an_event_can_be_recorded_without_a_player_field(): void
    {
        $this->actingAs($this->admin)
            ->postJson("/api/events/{$this->event->id}/games/{$this->game->id}/events", ['type' => 'goal', 'team_id' => $this->team->id, 'minute' => 5, 'second' => 0])
            ->assertCreated();

        $this->assertNull(GameEvent::where('game_id', $this->game->id)->value('player_id'));
    }

    public function test_the_flag_is_caught_once_and_a_finished_game_takes_no_events(): void
    {
        $this->actingAs($this->admin);
        $away = (int) $this->game->team_b_id;
        $post = fn (int $team, string $type) => $this->postJson(
            "/api/events/{$this->event->id}/games/{$this->game->id}/events",
            ['type' => $type, 'team_id' => $team, 'player_id' => '', 'minute' => 25, 'second' => 0],
        );

        // Away leads 3-0, so home's catch sets a target instead of ending the game.
        foreach (range(1, 3) as $_) {
            $post($away, 'goal')->assertCreated();
        }
        $post($this->team->id, 'flag_catch')->assertCreated();
        $post($away, 'flag_catch')->assertStatus(422)->assertJsonPath('errors.type.0', 'The flag has already been caught.');

        $this->game->forceFill(['finished_at' => now()])->save();
        $post($away, 'goal')->assertStatus(422)->assertJsonPath('errors.type.0', 'That game has finished.');
        $this->assertSame(4, GameEvent::where('game_id', $this->game->id)->count());
    }

    public function test_a_shirt_number_is_unique_within_a_team_roster(): void
    {
        $teammate = User::factory()->create();
        EventRoster::create(['event_id' => $this->event->id, 'team_id' => $this->team->id, 'user_id' => $teammate->id]);

        $this->actingAs($this->admin)
            ->patchJson("/api/events/{$this->event->id}/teams/{$this->team->id}/roster/{$teammate->id}", ['shirt_number' => 7])
            ->assertStatus(422)
            ->assertJsonValidationErrors('shirt_number');
    }
}
