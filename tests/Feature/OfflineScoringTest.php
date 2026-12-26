<?php

namespace Tests\Feature;

use App\Events\GameUpdated;
use App\Models\Event;
use App\Models\Game;
use App\Models\GameChange;
use App\Models\GameEvent;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\GameNeedsAttention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Tests\TestCase;

class OfflineScoringTest extends TestCase
{
    use RefreshDatabase;

    private const MINUTE = 60_000;

    private User $sam;

    private User $eventAdmin;

    private User $siteAdmin;

    private Event $event;

    private Team $home;

    private Team $away;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->sam = User::factory()->create(['name' => 'Sam']);
        $this->siteAdmin = User::factory()->withRole()->create();
        $this->eventAdmin = User::factory()->create();
        $this->event = Event::forceCreate(['name' => 'Test event', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        UserRole::create(['user_id' => $this->eventAdmin->id, 'role_id' => Role::EVENT_ADMIN, 'event_id' => $this->event->id]);
        $this->home = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $this->away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
        $this->game = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()]);
        $this->actingAs($this->sam)->postJson($this->url('/timekeeper'), ['code' => $this->game->timekeeper_code])->assertNoContent();
    }

    private function url(string $rest = ''): string
    {
        return "/api/events/{$this->event->id}/games/{$this->game->id}{$rest}";
    }

    /** The id a device gives an event: its time in microseconds. */
    private function deviceId(int $number): int
    {
        return 1_790_000_000_000_000 + $number;
    }

    private function record(User $user, array $changes = [])
    {
        return $this->actingAs($user)->postJson($this->url('/events'), $changes + ['type' => 'goal', 'team_id' => $this->home->id, 'minute' => 5, 'second' => 0]);
    }

    private function load(?User $user = null): array
    {
        return $this->actingAs($user ?? $this->sam)->getJson($this->url())->assertOk()->json();
    }

    /** @return array<int, string> */
    private function flags(): array
    {
        return $this->load($this->siteAdmin)['attention'];
    }

    public function test_a_goal_sent_twice_counts_once(): void
    {
        $goal = ['client_id' => $this->deviceId(1)];

        $this->record($this->sam, $goal)->assertCreated()->assertJsonPath('id', $this->deviceId(1));
        $this->record($this->sam, $goal + ['seen' => 0])->assertSuccessful()->assertJsonPath('id', $this->deviceId(1));

        $this->assertCount(1, $this->load()['gameEvents']);
    }

    public function test_an_event_is_edited_released_and_removed_by_the_devices_id(): void
    {
        $id = $this->deviceId(1);
        $this->record($this->sam, ['type' => 'card', 'card' => 'yellow', 'client_id' => $id])->assertCreated();

        $this->actingAs($this->sam)->patchJson($this->url("/events/{$id}"), ['shirt_number' => 9, 'player_name' => 'Kim'])
            ->assertOk()->assertJson(['id' => $id, 'shirt_number' => 9, 'player_name' => 'Kim']);
        $this->postJson($this->url("/events/{$id}/release"), ['released_second' => 42])->assertNoContent();
        $this->assertSame(42, $this->load()['gameEvents'][0]['released_second']);
        $this->deleteJson($this->url("/events/{$id}"))->assertNoContent();
        $this->assertSame([], $this->load()['gameEvents']);
    }

    public function test_a_late_goal_keeps_the_times_the_device_gave_it(): void
    {
        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'run_second' => 300, 'ago' => 10 * self::MINUTE, 'seen' => 99])->assertCreated();

        $goal = $this->load()['gameEvents'][0];
        $this->assertSame(300, $goal['run_second']);
        $this->assertSame(now()->subMinutes(10)->toIso8601String(), $goal['recorded_at']);
    }

    public function test_a_late_clock_counts_from_when_it_was_pressed(): void
    {
        $this->actingAs($this->sam)->putJson($this->url('/clock'), ['elapsed' => 0, 'run' => 0, 'running' => true, 'ago' => 7 * self::MINUTE, 'seen' => 99])->assertNoContent();

        $this->assertSame(['elapsed' => 7 * self::MINUTE, 'running' => true, 'run' => 7 * self::MINUTE], $this->load()['game']['clock']);
        $this->assertSame(now()->subMinutes(7)->toDateTimeString(), (string) $this->game->fresh()->started_at);
    }

    public function test_a_clock_started_and_paused_offline_still_starts_the_game(): void
    {
        $this->actingAs($this->sam)->putJson($this->url('/clock'), ['elapsed' => 5 * self::MINUTE, 'run' => 5 * self::MINUTE, 'running' => false, 'ago' => self::MINUTE, 'seen' => 99])->assertNoContent();

        $this->assertSame(now()->subMinutes(6)->toDateTimeString(), (string) $this->game->fresh()->started_at);
    }

    public function test_a_drop_in_signal_with_nothing_to_check_flags_nothing(): void
    {
        $seen = $this->load()['lastChange'];
        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'ago' => self::MINUTE, 'seen' => $seen])->assertCreated();
        $this->record($this->sam, ['client_id' => $this->deviceId(2), 'ago' => self::MINUTE, 'seen' => $seen])->assertCreated();

        $this->assertSame([], $this->flags());
        $this->assertSame(0, $this->eventAdmin->notifications()->count());
    }

    public function test_both_scorers_goals_count_and_the_events_admins_are_told_once(): void
    {
        $seen = $this->load()['lastChange'];
        $this->record($this->siteAdmin)->assertCreated();

        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'ago' => self::MINUTE, 'seen' => $seen])->assertCreated();
        $this->record($this->sam, ['client_id' => $this->deviceId(2), 'ago' => self::MINUTE, 'seen' => $seen])->assertCreated();

        $this->assertCount(3, $this->load()['gameEvents']);
        $this->assertCount(1, $this->flags());
        $this->assertStringContainsString('Sam scored offline while someone else changed this game', $this->flags()[0]);
        $this->assertSame(1, $this->eventAdmin->notifications()->count());
        // They run the site, not this event, and it has an admin of its own.
        $this->assertSame(0, $this->siteAdmin->notifications()->count());
    }

    public function test_site_admins_are_told_when_the_event_has_no_admins(): void
    {
        UserRole::where('role_id', Role::EVENT_ADMIN)->delete();
        $seen = $this->load()['lastChange'];
        $this->record($this->siteAdmin)->assertCreated();
        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'seen' => $seen])->assertCreated();

        $this->assertSame(1, $this->siteAdmin->notifications()->count());
    }

    /** Someone finishes the game at 25:00 while Sam's device, which last saw the returned change, is offline. */
    private function finishWhileSamIsOffline(): int
    {
        $this->putJson($this->url('/clock'), ['elapsed' => 0, 'run' => 0, 'running' => true])->assertNoContent();
        $seen = $this->load()['lastChange'];
        $this->record($this->siteAdmin, ['type' => 'flag_catch', 'minute' => 25])->assertCreated();
        $this->putJson($this->url('/clock'), ['elapsed' => 25 * self::MINUTE, 'run' => 25 * self::MINUTE, 'running' => false])->assertNoContent();

        return $seen;
    }

    public function test_changes_from_a_device_that_missed_the_end_are_held_for_the_admins(): void
    {
        $late = ['seen' => $this->finishWhileSamIsOffline(), 'playing' => true];
        $finished = $this->load();

        $this->record($this->sam, $late + ['client_id' => $this->deviceId(1), 'run_second' => 600, 'ago' => self::MINUTE])->assertAccepted();
        // The rest of what it made offline belongs with it, whatever the device thought by then.
        $this->patchJson($this->url('/events/'.$this->deviceId(1)), ['shirt_number' => 9, 'seen' => $late['seen'], 'playing' => false])->assertAccepted();
        $this->putJson($this->url('/clock'), $late + ['elapsed' => 10 * self::MINUTE, 'run' => 10 * self::MINUTE, 'running' => true])->assertAccepted();

        $sam = $this->load();
        $this->assertSame([$finished['game'], $finished['gameEvents'], $finished['lastChange']], [$sam['game'], $sam['gameEvents'], $sam['lastChange']]);
        $this->assertNull($sam['held']);
        $this->assertTrue($sam['sentToAdmins']);

        $this->app['auth']->forgetGuards();
        $guest = $this->getJson($this->url())->json();
        $this->assertNull($guest['held']);
        $this->assertFalse($guest['sentToAdmins']);

        $held = $this->load($this->eventAdmin)['held'];
        $this->assertSame(['record', 'edit', 'clock'], array_column($held, 'kind'));
        $this->assertSame([$this->deviceId(1), self::MINUTE], [$held[0]['client_id'], $held[0]['ago']]);
        $this->assertSame([$this->deviceId(1), 9], [$held[1]['id'], $held[1]['shirt_number']]);
        $this->assertSame(10 * self::MINUTE, $held[2]['elapsed']);
        $this->assertCount(1, $this->flags());
        $this->assertStringContainsString('Reopen the game', $this->flags()[0]);
        $this->assertSame(1, $this->eventAdmin->notifications()->count());
    }

    public function test_a_late_clock_from_the_same_account_does_not_restart_a_finished_game(): void
    {
        $seen = $this->finishWhileSamIsOffline();

        $this->actingAs($this->siteAdmin)->putJson($this->url('/clock'), ['elapsed' => 0, 'run' => 0, 'running' => true, 'ago' => self::MINUTE, 'seen' => $seen, 'playing' => true])->assertAccepted();

        $this->assertSame(['elapsed' => 25 * self::MINUTE, 'running' => false, 'run' => 25 * self::MINUTE], $this->load()['game']['clock']);
    }

    public function test_a_device_that_finishes_the_game_itself_has_nothing_held(): void
    {
        $catch = ['type' => 'flag_catch', 'minute' => 25, 'client_id' => $this->deviceId(1), 'seen' => 99, 'playing' => true];
        $this->record($this->sam, $catch)->assertCreated();

        // Sent again because its reply was lost, then the pause and the credit that follow the catch.
        $this->record($this->sam, $catch)->assertCreated();
        $this->putJson($this->url('/clock'), ['elapsed' => 25 * self::MINUTE, 'run' => 25 * self::MINUTE, 'running' => false, 'seen' => 99, 'playing' => false])->assertNoContent();
        $this->patchJson($this->url('/events/'.$this->deviceId(1)), ['shirt_number' => 9, 'seen' => 99, 'playing' => false])->assertOk();

        $this->assertFalse($this->load()['sentToAdmins']);
        $this->assertSame([], $this->load($this->siteAdmin)['held']);
        $this->assertSame([], $this->flags());
    }

    public function test_an_admin_can_use_the_held_changes(): void
    {
        $late = ['seen' => $this->finishWhileSamIsOffline(), 'playing' => true, 'client_id' => $this->deviceId(1)];
        $this->record($this->sam, $late)->assertAccepted();

        // Checked, but the original is kept: they can still be reopened.
        $this->actingAs($this->eventAdmin)->deleteJson($this->url('/attention'))->assertNoContent();
        $this->assertCount(1, $this->load($this->eventAdmin)['held']);

        // The admin's page sends them as its own, trusted like any change made offline.
        $this->record($this->eventAdmin, ['client_id' => $this->deviceId(1), 'seen' => $this->load($this->eventAdmin)['lastChange']])->assertCreated();
        $used = ['used' => $this->load($this->eventAdmin)['held'][0]['held_id']];
        // One more arrives before the admin's page says it's done: they haven't seen it, so it stays.
        $this->record($this->sam, ['client_id' => $this->deviceId(2)] + $late)->assertAccepted();
        $this->actingAs($this->sam)->deleteJson($this->url('/attention'), $used)->assertForbidden();
        $this->actingAs($this->eventAdmin)->deleteJson($this->url('/attention'), $used)->assertNoContent();

        $this->assertContains($this->deviceId(1), array_column($this->load()['gameEvents'], 'id'));
        $this->assertSame([$this->deviceId(2)], array_column($this->load($this->eventAdmin)['held'], 'client_id'));
    }

    public function test_deleting_a_game_takes_everything_about_it_with_it(): void
    {
        $other = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()]);
        $this->actingAs($this->siteAdmin)->postJson("/api/events/{$this->event->id}/games/{$other->id}/events", ['type' => 'goal', 'team_id' => $this->home->id, 'minute' => 5, 'second' => 0])->assertCreated();
        $this->eventAdmin->notify(new GameNeedsAttention($this->event->id, $other->id, 'Home v Away', 'Check it.'));
        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'seen' => $this->finishWhileSamIsOffline(), 'playing' => true])->assertAccepted();
        // Only a game with no result can be deleted, so take back the catch that finished it.
        GameEvent::where('game_id', $this->game->id)->update(['reverted' => 1]);
        $this->game->forceFill(['finished_at' => null])->save();

        $this->actingAs($this->siteAdmin)->deleteJson($this->url())->assertNoContent();

        foreach (['game_events', 'game_changes'] as $table) {
            $this->assertSame([$other->id], DB::table($table)->distinct()->pluck('game_id')->all(), $table);
        }
        $this->assertDatabaseEmpty('held_changes');
        $this->assertSame([$other->id], $this->eventAdmin->notifications()->get()->pluck('data.game_id')->all());
    }

    public function test_an_offline_flag_catch_replaces_the_other_one(): void
    {
        $seen = $this->load()['lastChange'];
        $this->record($this->siteAdmin, ['type' => 'flag_catch', 'minute' => 25, 'team_id' => $this->away->id])->assertCreated();

        $this->record($this->sam, ['type' => 'flag_catch', 'minute' => 24, 'client_id' => $this->deviceId(1), 'seen' => $seen])->assertCreated();

        $this->assertSame([$this->deviceId(1)], array_column($this->load()['gameEvents'], 'id'));
    }

    public function test_an_offline_edit_wins_over_someone_elses_removal(): void
    {
        $id = $this->deviceId(1);
        $this->record($this->sam, ['client_id' => $id])->assertCreated();
        $seen = $this->load()['lastChange'];
        $this->actingAs($this->siteAdmin)->deleteJson($this->url("/events/{$id}"))->assertNoContent();

        $this->actingAs($this->sam)->patchJson($this->url("/events/{$id}"), ['shirt_number' => 9])->assertNotFound();
        $this->patchJson($this->url("/events/{$id}"), ['shirt_number' => 9, 'seen' => $seen])->assertOk();

        $this->assertSame(9, $this->load()['gameEvents'][0]['shirt_number']);
        $this->assertCount(1, $this->flags());
    }

    public function test_an_offline_credit_survives_the_player_leaving_the_roster(): void
    {
        $id = $this->deviceId(1);
        $this->record($this->sam, ['client_id' => $id])->assertCreated();

        $this->patchJson($this->url("/events/{$id}"), ['player_id' => $this->eventAdmin->id, 'shirt_number' => 9, 'player_name' => 'Kim', 'seen' => 99])
            ->assertOk()->assertJson(['player_id' => null, 'shirt_number' => 9, 'player_name' => 'Kim']);
    }

    public function test_goals_before_the_catch_count_in_the_target_whatever_order_they_arrive(): void
    {
        $this->record($this->sam, ['type' => 'flag_catch', 'minute' => 25, 'run_second' => 1500, 'client_id' => $this->deviceId(5)])->assertCreated();
        // Home leads only by its catch, until four earlier away goals arrive.
        foreach (range(1, 4) as $number) {
            $this->record($this->sam, ['team_id' => $this->away->id, 'run_second' => 60 * $number, 'client_id' => $this->deviceId($number), 'seen' => 99])->assertCreated();
        }

        $game = $this->load();
        $this->assertFalse($game['game']['finished']);
        $this->assertSame(7, $game['targetScore']);
    }

    public function test_the_two_hour_limit_goes_by_when_the_change_was_made(): void
    {
        $this->putJson($this->url('/clock'), ['elapsed' => 0, 'running' => true])->assertNoContent();
        $this->travel(5)->hours();

        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'ago' => 4 * 60 * self::MINUTE, 'seen' => 99])->assertCreated();
        $this->assertStringContainsString('more than 2 hours after', $this->flags()[0]);

        $this->record($this->sam, ['client_id' => $this->deviceId(2), 'ago' => self::MINUTE, 'seen' => 99])->assertForbidden();
    }

    public function test_changes_refused_from_a_former_timekeeper_are_flagged(): void
    {
        $this->actingAs($this->siteAdmin)->deleteJson($this->url('/timekeeper'))->assertNoContent();
        $changes = GameChange::count();
        Events::fake([GameUpdated::class]);

        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'seen' => 99])->assertForbidden();
        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'seen' => 99])->assertForbidden();

        // Open pages are told of the new flag, once.
        Events::assertDispatchedTimes(GameUpdated::class, 1);
        $this->assertSame($changes, GameChange::count());
        $this->assertStringContainsString('not accepted', $this->flags()[0]);
        $this->assertSame(1, $this->eventAdmin->notifications()->count());
    }

    public function test_someone_who_never_ran_the_game_cannot_flag_it(): void
    {
        $this->record(User::factory()->create(), ['client_id' => $this->deviceId(1), 'seen' => 0])->assertForbidden();

        $this->assertSame([], $this->flags());
    }

    public function test_only_admins_see_a_flag_and_mark_it_as_checked(): void
    {
        $seen = $this->load()['lastChange'];
        $this->record($this->siteAdmin)->assertCreated();
        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'seen' => $seen])->assertCreated();

        $this->assertNull($this->load($this->sam)['attention']);
        $this->getJson("/api/events/{$this->event->id}")->assertJsonMissingPath('games.0.needs_attention');
        $this->deleteJson($this->url('/attention'))->assertForbidden();

        $this->actingAs($this->eventAdmin)->getJson("/api/events/{$this->event->id}")->assertJsonPath('games.0.needs_attention', true);
        $this->deleteJson($this->url('/attention'))->assertNoContent();

        $this->assertSame([], $this->flags());
        $this->assertSame(0, $this->eventAdmin->unreadNotifications()->count());
    }

    public function test_notifications_belong_to_their_user_and_can_be_read(): void
    {
        $this->getJson('/api/notifications')->assertOk();
        $seen = $this->load()['lastChange'];
        $this->record($this->siteAdmin)->assertCreated();
        $this->record($this->sam, ['client_id' => $this->deviceId(1), 'seen' => $seen])->assertCreated();

        $this->actingAs($this->sam)->getJson('/api/notifications')->assertOk()->assertExactJson([]);
        $this->actingAs($this->eventAdmin)->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('0.title', 'Home v Away')
            ->assertJsonPath('0.url', "/events/{$this->event->id}/games/{$this->game->id}")
            ->assertJsonPath('0.read', false);

        // Pages use the web guard; the API calls above leave Sanctum's as the default, which a real request wouldn't.
        $this->withoutVite()->actingAs($this->eventAdmin, 'web')->get('/notifications')->assertInertia(fn ($page) => $page->component('notifications')->where('unreadNotifications', 1));
        $this->postJson('/api/notifications/read')->assertNoContent();
        $this->getJson('/api/notifications')->assertJsonPath('0.read', true);
        $this->actingAs($this->eventAdmin, 'web')->get('/notifications')->assertInertia(fn ($page) => $page->where('unreadNotifications', 0));
    }

    public function test_guests_have_no_notifications(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->get('/notifications')->assertRedirect('/login');
    }
}
