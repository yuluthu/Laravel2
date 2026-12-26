<?php

namespace Tests\Feature;

use App\Events\GameUpdated;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\GameChange;
use App\Models\GameEvent;
use App\Models\Team;
use App\Models\User;
use App\Support\GameClock;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

class GamesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $player;

    private Event $event;

    private Team $home;

    private Team $away;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withRole()->create();
        $this->player = User::factory()->create(['name' => 'Pat Player']);
        $this->event = Event::forceCreate(['name' => 'Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()->addDay()]);
        $this->home = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $this->away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
        foreach ([$this->home, $this->away] as $team) {
            EventTeam::create(['event_id' => $this->event->id, 'team_id' => $team->id, 'active' => 1]);
        }
        EventRoster::create(['event_id' => $this->event->id, 'team_id' => $this->home->id, 'user_id' => $this->player->id, 'shirt_number' => 7]);
        $this->game = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()]);
    }

    private function url(string $rest = ''): string
    {
        return "/api/events/{$this->event->id}/games/{$this->game->id}{$rest}";
    }

    private function fixture(array $changes = []): array
    {
        return $changes + ['team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()->addDay()->format('Y-m-d').'T10:00', 'pitch' => 1];
    }

    private function record(array $changes = [])
    {
        return $this->postJson($this->url('/events'), $changes + ['type' => 'goal', 'team_id' => $this->home->id, 'minute' => 5, 'second' => 30]);
    }

    private function clock(int $elapsed, bool $running)
    {
        return $this->putJson($this->url('/clock'), ['elapsed' => $elapsed, 'running' => $running]);
    }

    public function test_only_event_admins_add_edit_and_delete_games(): void
    {
        $this->actingAs($this->player);

        $this->postJson("/api/events/{$this->event->id}/games", $this->fixture())->assertForbidden();
        $this->patchJson($this->url(), $this->fixture())->assertForbidden();
        $this->deleteJson($this->url())->assertForbidden();
        $this->assertModelExists($this->game);
    }

    public function test_a_game_is_between_two_different_signed_up_teams(): void
    {
        $this->actingAs($this->admin);
        $add = fn (array $changes = []) => $this->postJson("/api/events/{$this->event->id}/games", $this->fixture($changes));
        $stranger = Team::forceCreate(['name' => 'Stranger', 'club_id' => 0]);

        $add(['team_b_id' => $this->home->id])->assertJsonValidationErrors(['team_a_id', 'team_b_id']);
        $add(['team_b_id' => $stranger->id])->assertJsonValidationErrors('team_b_id');
        $add()->assertCreated()
            ->assertJsonPath('team_a.name', 'Home')
            ->assertJsonPath('team_b.name', 'Away')
            ->assertJsonPath('start_time', $this->fixture()['start_time'])
            ->assertJson(['started' => false, 'finished' => false, 'team_a_score' => 0, 'team_b_score' => 0]);
        $this->postJson('/api/events/999/games', $this->fixture())->assertNotFound();
    }

    public function test_an_event_that_has_ended_takes_no_new_games(): void
    {
        $this->event->forceFill(['date_start' => now()->subDays(2), 'date_end' => now()->subDay()])->save();

        $this->actingAs($this->admin)->postJson("/api/events/{$this->event->id}/games", $this->fixture())
            ->assertUnprocessable()
            ->assertJsonPath('errors.start_time.0', 'That event has already ended.');
    }

    public function test_a_game_is_fixed_once_its_clock_has_started(): void
    {
        $this->actingAs($this->admin);
        $swapped = $this->fixture(['team_a_id' => $this->away->id, 'team_b_id' => $this->home->id]);

        $this->patchJson($this->url(), $swapped)->assertOk()->assertJsonPath('team_a.name', 'Away');

        $this->clock(0, true)->assertNoContent();
        $started = $this->game->fresh()->started_at;
        $this->assertNotNull($started);
        $this->patchJson($this->url(), $this->fixture())
            ->assertUnprocessable()
            ->assertJsonPath('errors.start_time.0', 'This game has started, so it can no longer be edited.');

        // Pausing and starting again keeps the first start time.
        $this->travel(10)->minutes();
        $this->clock(600000, false)->assertNoContent();
        $this->clock(600000, true)->assertNoContent();
        $this->assertEquals($started, $this->game->fresh()->started_at);
    }

    public function test_a_game_is_fixed_once_anything_is_recorded(): void
    {
        $this->actingAs($this->admin);
        $refused = function () {
            $this->patchJson($this->url(), $this->fixture(['team_a_id' => $this->away->id, 'team_b_id' => $this->home->id]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.start_time.0', 'This game has started, so it can no longer be edited.');
            $this->assertSame($this->home->id, (int) $this->game->fresh()->team_a_id);
        };

        // A goal without the clock ever starting, until it is taken back.
        $goal = $this->record()->assertCreated()->json('id');
        $refused();
        $this->deleteJson($this->url("/events/{$goal}"))->assertNoContent();

        $this->game->forceFill(['finished_at' => now()])->save();
        $refused();

        $this->game->forceFill(['finished_at' => null])->save();
        $this->patchJson($this->url(), $this->fixture())->assertOk();
    }

    public function test_an_admin_deletes_a_game(): void
    {
        $this->actingAs($this->admin)->deleteJson($this->url())->assertNoContent();
        $this->assertModelMissing($this->game);
        $this->deleteJson($this->url())->assertNotFound();
    }

    public function test_a_game_started_by_mistake_can_be_deleted_once_its_clock_is_stopped(): void
    {
        $this->actingAs($this->admin);
        $this->clock(0, true)->assertNoContent();

        $this->deleteJson($this->url())
            ->assertUnprocessable()
            ->assertJsonPath('errors.game.0', "This game's clock is running. Stop it before removing the game.");
        $this->assertModelExists($this->game);

        $this->clock(5000, false)->assertNoContent();
        $this->assertNotNull($this->game->fresh()->started_at);
        $this->deleteJson($this->url())->assertNoContent();
        $this->assertModelMissing($this->game);
    }

    public function test_a_game_with_a_result_cannot_be_deleted(): void
    {
        $this->actingAs($this->admin);
        $refused = function () {
            $this->deleteJson($this->url())
                ->assertUnprocessable()
                ->assertJsonPath('errors.game.0', 'This game has started, so it can no longer be removed.');
            $this->assertModelExists($this->game);
        };

        // A goal without the clock ever starting, until it is taken back.
        $goal = $this->record()->assertCreated()->json('id');
        $refused();
        $this->assertSame(1, GameEvent::where('reverted', 0)->count());
        $this->deleteJson($this->url("/events/{$goal}"))->assertNoContent();

        $this->game->forceFill(['finished_at' => now()])->save();
        $refused();
        $this->assertSame(1, GameEvent::count());

        $this->game->forceFill(['finished_at' => null])->save();
        $this->deleteJson($this->url())->assertNoContent();
        $this->assertModelMissing($this->game);
        $this->assertSame(0, GameEvent::count());
    }

    /** Runs $change once, right after the first query that starts like this: another request getting in between. */
    private function meanwhile(string $query, Closure $change): void
    {
        DB::listen(function ($ran) use ($query, &$change) {
            if ($change !== null && str_starts_with($ran->sql, $query)) {
                [$now, $change] = [$change, null];
                $now();
            }
        });
    }

    public function test_a_goal_sent_as_the_teams_are_swapped_is_refused(): void
    {
        $this->actingAs($this->admin);
        $other = Team::forceCreate(['name' => 'Other', 'club_id' => 0]);

        foreach ([[], ['seen' => 99]] as $offline) {
            $this->game->forceFill(['team_a_id' => $this->home->id])->save();
            $this->meanwhile('select "id", "team_a_id"', fn () => Game::whereKey($this->game->id)->update(['team_a_id' => $other->id]));

            $this->record($offline)->assertJsonPath('errors.team_id.0', 'The selected team id is invalid.');
            $this->assertSame(0, GameEvent::count());
        }

        // The same message as a team that was never in it.
        $this->record()->assertJsonPath('errors.team_id.0', 'The selected team id is invalid.');
    }

    public function test_a_change_sent_as_its_game_is_deleted_leaves_nothing_behind(): void
    {
        $card = fn () => GameEvent::create(['game_id' => $this->game->id, 'team_id' => $this->home->id, 'type_id' => GameEvent::YELLOW_CARD, 'reverted' => 0])->id;
        $sends = [
            'goal' => ['select "id", "team_a_id"', fn () => $this->record()],
            'offline goal' => ['select "id", "team_a_id"', fn () => $this->record(['seen' => 99])],
            'clock' => ['update "games"', fn () => $this->clock(0, true)],
            'claim' => ['update "games"', fn () => $this->postJson($this->url('/timekeeper'), ['code' => $this->game->timekeeper_code])],
            'unlock' => ['update "games"', fn () => $this->deleteJson($this->url('/timekeeper'))],
            'edit' => ['update "game_events"', fn () => $this->patchJson($this->url('/events/'.$card()), ['shirt_number' => 7])],
            'release' => ['select "game_events"."id"', fn () => $this->postJson($this->url('/events/'.$card().'/release'))],
            'removal' => ['update "game_events"', fn () => $this->deleteJson($this->url('/events/'.$card()))],
        ];
        $this->actingAs($this->admin);

        foreach ($sends as $name => [$query, $send]) {
            $this->game = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()]);
            $this->meanwhile($query, function () {
                foreach ([Game::where('id', $this->game->id), GameEvent::where('game_id', $this->game->id), GameChange::where('game_id', $this->game->id)] as $rows) {
                    $rows->delete();
                }
            });

            // Unlocking had already worked by then.
            $this->assertSame($name === 'unlock' ? 204 : 404, $send()->status(), $name);
            $this->assertSame([0, 0], [GameEvent::count(), GameChange::count()], $name);
        }
    }

    public function test_a_game_is_only_reachable_through_its_own_event(): void
    {
        $other = Event::forceCreate(['name' => 'Other', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $goal = GameEvent::create(['game_id' => $this->game->id, 'team_id' => $this->home->id, 'type_id' => GameEvent::GOAL, 'reverted' => 0]);
        $url = "/api/events/{$other->id}/games/{$this->game->id}";
        $this->actingAs($this->admin);

        $this->getJson($url)->assertNotFound();
        $this->getJson("{$url}/officials")->assertNotFound();
        $this->patchJson($url, $this->fixture())->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->putJson("{$url}/clock", ['elapsed' => 0, 'running' => true])->assertNotFound();
        $this->postJson("{$url}/events", ['type' => 'goal', 'team_id' => $this->home->id, 'minute' => 1, 'second' => 0])->assertNotFound();
        $this->patchJson("{$url}/events/{$goal->id}", ['shirt_number' => 7])->assertNotFound();
        $this->deleteJson("{$url}/events/{$goal->id}")->assertNotFound();
        $this->postJson("{$url}/timekeeper", ['code' => $this->game->timekeeper_code])->assertNotFound();
        $this->deleteJson("{$url}/timekeeper")->assertNotFound();

        $this->assertNull($this->game->fresh()->started_at);
        $this->assertNull($this->game->fresh()->timekeeper_id);
        $this->assertSame(0, (int) $goal->fresh()->reverted);
    }

    public function test_the_clock_counts_while_running_and_stops_at_its_limit(): void
    {
        $this->freezeTime();
        $this->actingAs($this->admin);
        $shown = fn () => $this->getJson($this->url())->json('game.clock');

        $this->clock(60000, true)->assertNoContent();
        $this->travel(5)->seconds();
        $this->assertSame(['elapsed' => 65000, 'running' => true, 'run' => 5000], $shown());

        $this->clock(65000, false)->assertNoContent();
        $this->travel(5)->seconds();
        $this->assertSame(['elapsed' => 65000, 'running' => false, 'run' => 5000], $shown());

        $this->clock(GameClock::MAX_MS, true)->assertNoContent();
        $this->travel(5)->seconds();
        $this->assertSame(GameClock::MAX_MS, $shown()['elapsed']);

        $this->clock(GameClock::MAX_MS + 1, true)->assertJsonValidationErrors('elapsed');
        $this->clock(-1, true)->assertJsonValidationErrors('elapsed');
    }

    public function test_a_clock_save_that_arrives_late_brings_the_run_time_it_missed(): void
    {
        $this->freezeTime();
        $this->actingAs($this->admin);
        $save = fn (int $run) => $this->putJson($this->url('/clock'), ['elapsed' => 90000, 'running' => true, 'run' => $run]);

        $save(90000)->assertNoContent();
        $this->getJson($this->url())->assertJsonPath('game.clock', ['elapsed' => 90000, 'running' => true, 'run' => 90000]);

        $save(-1)->assertJsonValidationErrors('run');
        $save(PHP_INT_MAX)->assertJsonValidationErrors('run');
    }

    public function test_a_goal_is_credited_to_the_rostered_player_at_that_run_time(): void
    {
        $this->game->forceFill(['clock_run_ms' => 330500])->save();

        $this->actingAs($this->admin);
        $this->record(['player_id' => $this->player->id])->assertCreated()->assertJson([
            'type' => 'goal', 'card' => null, 'team_name' => 'Home', 'player_name' => 'Pat Player', 'shirt_number' => 7,
            'minute' => 5, 'second' => 30, 'run_second' => 330,
        ]);

        $this->getJson("/api/events/{$this->event->id}")->assertJsonPath('games.0.team_a_score', 1)->assertJsonPath('games.0.team_b_score', 0);
    }

    public function test_bad_game_events_are_refused(): void
    {
        $outsider = Team::forceCreate(['name' => 'Outsider', 'club_id' => 0]);
        $this->actingAs($this->admin);

        $this->record(['type' => 'penalty'])->assertJsonValidationErrors('type');
        $this->record(['team_id' => $outsider->id])->assertJsonValidationErrors('team_id');
        $this->record(['type' => 'card'])->assertJsonValidationErrors('card');
        $this->record(['type' => 'card', 'card' => 'green'])->assertJsonValidationErrors('card');
        $this->record(['second' => 60])->assertJsonValidationErrors('second');
        // On home's roster, not away's.
        $this->record(['team_id' => $this->away->id, 'player_id' => $this->player->id])->assertJsonPath('errors.player_id.0', 'Choose a player from that team.');
        $this->record(['type' => 'flag_catch', 'minute' => 19, 'second' => 59])->assertJsonPath('errors.type.0', 'The flag can only be caught after 20 minutes.');
        $this->assertSame(0, GameEvent::count());

        $this->record(['type' => 'flag_catch', 'minute' => 20, 'second' => 0])->assertCreated();
    }

    public function test_each_card_keeps_its_colour(): void
    {
        $this->actingAs($this->admin);

        foreach (['yellow', 'red', 'blue'] as $card) {
            $this->record(['type' => 'card', 'card' => $card])->assertCreated()->assertJson(['type' => 'card', 'card' => $card]);
        }
    }

    public function test_a_timeout_belongs_to_the_team_not_a_player(): void
    {
        $this->actingAs($this->admin);
        $id = $this->record(['type' => 'timeout', 'player_id' => $this->player->id])
            ->assertCreated()
            ->assertJsonPath('player_id', null)
            ->json('id');

        $this->patchJson($this->url("/events/{$id}"), ['player_id' => $this->player->id])
            ->assertJsonPath('errors.player_id.0', 'A timeout is not credited to a player.');
    }

    public function test_a_removed_event_leaves_the_list_and_cannot_be_touched_again(): void
    {
        $this->actingAs($this->admin);
        $id = $this->record()->json('id');

        $this->deleteJson($this->url("/events/{$id}"))->assertNoContent();

        $this->getJson($this->url())->assertJsonPath('gameEvents', []);
        $this->deleteJson($this->url("/events/{$id}"))->assertNotFound();
        $this->patchJson($this->url("/events/{$id}"), ['shirt_number' => 7])->assertNotFound();
    }

    public function test_people_without_the_code_cannot_record_or_remove_events(): void
    {
        $goal = GameEvent::create(['game_id' => $this->game->id, 'team_id' => $this->home->id, 'type_id' => GameEvent::GOAL, 'reverted' => 0]);
        $this->actingAs($this->player);

        $this->record()->assertForbidden();
        $this->deleteJson($this->url("/events/{$goal->id}"))->assertForbidden();
        $this->getJson($this->url())->assertJson(['canEdit' => false])->assertJsonPath('players', []);
        $this->assertSame(1, GameEvent::where('reverted', 0)->count());
    }

    public function test_a_goal_sends_the_new_score_to_the_event_and_the_board(): void
    {
        Events::fake([GameUpdated::class]);
        $this->actingAs($this->admin);

        $this->record(['team_id' => $this->away->id])->assertCreated();

        $update = Events::dispatched(GameUpdated::class)->sole()[0];
        $this->assertSame(["events.{$this->event->id}", 'board'], array_map(fn ($channel) => $channel->name, $update->broadcastOn()));
        $this->assertSame([
            'game_id' => $this->game->id,
            'started' => false,
            'finished' => false,
            'clock' => ['elapsed' => 0, 'running' => false, 'run' => 0],
            'team_a_score' => 0,
            'team_b_score' => 1,
            'flag_catch_team_id' => null,
        ], $update->broadcastWith());
    }

    public function test_a_save_survives_the_live_update_server_being_down(): void
    {
        Exceptions::fake();
        Broadcast::extend('down', fn () => throw new RuntimeException('Reverb is down'));
        config(['broadcasting.default' => 'down', 'broadcasting.connections.down' => ['driver' => 'down']]);
        $this->actingAs($this->admin);

        $this->record()->assertCreated();

        $this->assertSame(1, GameEvent::count());
        // The send was really tried and failed.
        Exceptions::assertReported(RuntimeException::class);
    }
}
