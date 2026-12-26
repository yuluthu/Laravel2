<?php

namespace Tests\Feature;

use App\Events\GameUpdated;
use App\Models\Event;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Tests\TestCase;

/** Changes that arrive from a device that didn't know the game had finished. */
class HeldChangesTest extends TestCase
{
    use RefreshDatabase;

    private const MINUTE = 60_000;

    private User $sam;

    private User $admin;

    private Event $event;

    private Team $home;

    private Team $away;

    private Game $game;

    /** The last game change Sam's device knew of when it lost its connection. */
    private int $seen;

    /** A card for Away from before then, by the id Sam's device gave it. */
    private int $card;

    /** The admin's flag catch, which finished the game at 25:00. */
    private int $catch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->sam = User::factory()->create(['name' => 'Sam']);
        $this->admin = User::factory()->create();
        $this->event = Event::forceCreate(['name' => 'Test event', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        UserRole::create(['user_id' => $this->admin->id, 'role_id' => Role::EVENT_ADMIN, 'event_id' => $this->event->id]);
        $this->home = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $this->away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);

        foreach ([$this->home, $this->away] as $team) {
            EventTeam::forceCreate(['event_id' => $this->event->id, 'team_id' => $team->id]);
        }

        $this->game = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()]);
        $this->actingAs($this->sam)->postJson($this->url('/timekeeper'), ['code' => $this->game->timekeeper_code])->assertNoContent();
        $this->putJson($this->url('/clock'), ['elapsed' => 0, 'run' => 0, 'running' => true])->assertNoContent();
        $this->card = $this->deviceId(1);
        $this->record($this->sam, ['type' => 'card', 'card' => 'yellow', 'team_id' => $this->away->id, 'client_id' => $this->card])->assertCreated();
        $this->seen = $this->load($this->sam)['lastChange'];

        $this->catch = $this->record($this->admin, ['type' => 'flag_catch', 'minute' => 25, 'run_second' => 1500])->assertCreated()->json('id');
        $this->putJson($this->url('/clock'), ['elapsed' => 25 * self::MINUTE, 'run' => 25 * self::MINUTE, 'running' => false])->assertNoContent();
    }

    private function url(string $rest = ''): string
    {
        return "/api/events/{$this->event->id}/games/{$this->game->id}{$rest}";
    }

    private function deviceId(int $number): int
    {
        return 1_790_000_000_000_000 + $number;
    }

    private function record(User $user, array $changes = [])
    {
        return $this->actingAs($user)->postJson($this->url('/events'), $changes + ['type' => 'goal', 'team_id' => $this->home->id, 'minute' => 5, 'second' => 0]);
    }

    /** What every change made in Sam's spell offline carries. */
    private function offline(array $changes = []): array
    {
        return $changes + ['seen' => $this->seen, 'playing' => true];
    }

    private function load(User $user): array
    {
        return $this->actingAs($user)->getJson($this->url())->assertOk()->json();
    }

    /** @return array<int, array<string, mixed>> */
    private function held(): array
    {
        return $this->load($this->admin)['held'];
    }

    public function test_every_kind_of_change_is_held_as_it_was_sent_and_changes_nothing(): void
    {
        $before = $this->load($this->sam);

        $this->record($this->sam, $this->offline(['type' => 'card', 'card' => 'red', 'team_id' => $this->home->id, 'minute' => 7, 'second' => 8, 'run_second' => 428, 'client_id' => $this->deviceId(2), 'ago' => 4 * self::MINUTE]))->assertAccepted();
        $this->patchJson($this->url("/events/{$this->card}"), $this->offline(['shirt_number' => 9, 'player_name' => 'Kim', 'reason' => 'Late', 'ago' => 3 * self::MINUTE]))->assertAccepted();
        $this->postJson($this->url("/events/{$this->card}/release"), $this->offline(['released_second' => 500, 'ago' => 2 * self::MINUTE]))->assertAccepted();
        $this->deleteJson($this->url("/events/{$this->card}"), $this->offline(['ago' => self::MINUTE]))->assertAccepted();
        $this->putJson($this->url('/clock'), $this->offline(['elapsed' => 9 * self::MINUTE, 'run' => 8 * self::MINUTE, 'running' => true]))->assertAccepted();

        $after = $this->load($this->sam);
        $this->assertSame([$before['game'], $before['gameEvents'], $before['targetScore']], [$after['game'], $after['gameEvents'], $after['targetScore']]);

        $held = array_map(function (array $change) {
            unset($change['held_id']);

            return $change;
        }, $this->held());
        // resources/js/lib/scoring.ts reads these names: see Held there.
        $this->assertEquals([
            ['kind' => 'record', 'type' => 'card', 'card' => 'red', 'team_id' => $this->home->id, 'player_id' => null, 'minute' => 7, 'second' => 8, 'run_second' => 428, 'client_id' => $this->deviceId(2), 'ago' => 4 * self::MINUTE],
            ['kind' => 'edit', 'id' => $this->card, 'shirt_number' => 9, 'player_name' => 'Kim', 'reason' => 'Late', 'ago' => 3 * self::MINUTE],
            ['kind' => 'release', 'id' => $this->card, 'released_second' => 500, 'ago' => 2 * self::MINUTE],
            ['kind' => 'remove', 'id' => $this->card, 'ago' => self::MINUTE],
            ['kind' => 'clock', 'elapsed' => 9 * self::MINUTE, 'run' => 8 * self::MINUTE, 'running' => true, 'ago' => 0],
        ], $held);
    }

    public function test_the_event_page_and_the_stats_do_not_count_held_goals(): void
    {
        $event = fn () => $this->actingAs($this->sam)->getJson("/api/events/{$this->event->id}")->json('games');
        $stats = fn () => $this->getJson("/api/events/{$this->event->id}/stats")->assertOk()->json();
        $before = [$event(), $stats()];
        $this->assertTrue($before[0][0]['finished']);

        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();

        $this->assertSame($before, [$event(), $stats()]);
    }

    public function test_open_pages_are_told_of_a_held_change_without_it_counting_as_a_game_change(): void
    {
        $before = $this->load($this->admin)['lastChange'];
        Events::fake([GameUpdated::class]);

        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();

        Events::assertDispatchedTimes(GameUpdated::class, 1);
        $this->assertSame($before, $this->load($this->admin)['lastChange']);
    }

    public function test_nothing_is_held_for_a_game_deleted_as_the_change_arrives(): void
    {
        // Asked twice whether it has finished: the second time is just before the change is put aside.
        $asked = 0;
        DB::listen(function ($query) use (&$asked) {
            if (str_contains($query->sql, '"finished_at" is not null') && ++$asked === 2) {
                Game::whereKey($this->game->id)->delete();
            }
        });

        $this->putJson($this->url('/clock'), $this->offline(['elapsed' => 0, 'running' => true]))->assertNotFound();

        $this->assertDatabaseEmpty('held_changes');
    }

    public function test_marking_as_checked_clears_only_the_reasons_that_were_showing(): void
    {
        $this->actingAs($this->sam)->patchJson($this->url("/events/{$this->card}"), ['shirt_number' => 9, 'seen' => $this->seen, 'playing' => false])->assertOk();
        $showing = $this->load($this->admin)['attention'];
        $this->assertCount(1, $showing);
        // Arrives after the admin's page was loaded.
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();
        $unread = fn () => $this->admin->unreadNotifications()->get()->pluck('data.text')->all();
        $missed = array_values(array_diff($this->load($this->admin)['attention'], $showing));
        $this->assertCount(1, $missed);

        $this->deleteJson($this->url('/attention'), ['reasons' => 'all'])->assertJsonValidationErrors('reasons');
        $this->deleteJson($this->url('/attention'), ['reasons' => [1]])->assertJsonValidationErrors('reasons.0');
        $this->deleteJson($this->url('/attention'), ['reasons' => []])->assertNoContent();
        $this->assertCount(2, $this->load($this->admin)['attention']);
        $this->assertCount(2, $unread());

        // "Use this version for everyone" says what was showing too.
        $this->deleteJson($this->url('/attention'), ['reasons' => $showing, 'used' => $this->held()[0]['held_id']])->assertNoContent();
        $this->assertSame($missed, $this->load($this->admin)['attention']);
        $this->assertSame($missed, $unread());
        $this->assertSame([], $this->held());

        $this->deleteJson($this->url('/attention'), ['reasons' => $missed])->assertNoContent();
        $this->assertNull($this->game->fresh()->attention);
        $this->assertSame([], $unread());
    }

    public function test_a_change_that_makes_no_sense_is_refused_not_held(): void
    {
        $this->record($this->sam, $this->offline(['team_id' => 999]))->assertUnprocessable();
        $this->record($this->sam, $this->offline(['type' => 'flag_catch', 'minute' => 5]))->assertUnprocessable();
        $this->patchJson($this->url("/events/{$this->card}"), $this->offline(['shirt_number' => 100]))->assertUnprocessable();
        $this->putJson($this->url('/clock'), $this->offline(['elapsed' => -1, 'running' => true]))->assertUnprocessable();

        $this->assertSame([], $this->held());
        $this->assertSame([], $this->load($this->admin)['attention']);
    }

    public function test_someone_who_cannot_score_the_game_has_nothing_held(): void
    {
        $stranger = User::factory()->create();

        $this->record($stranger, $this->offline(['client_id' => $this->deviceId(2)]))->assertForbidden();

        $this->assertSame([], $this->held());
        $this->assertFalse($this->load($stranger)['sentToAdmins']);
    }

    public function test_a_change_made_knowing_the_game_had_finished_still_counts(): void
    {
        // Sam's device has loaded the finished game, then loses its connection again.
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();
        $now = $this->load($this->sam)['lastChange'];
        $this->assertGreaterThan($this->seen, $now);

        $this->patchJson($this->url("/events/{$this->card}"), ['shirt_number' => 9, 'seen' => $now, 'playing' => false])->assertOk();

        $this->assertSame(9, collect($this->load($this->sam)['gameEvents'])->firstWhere('id', $this->card)['shirt_number']);
        $this->assertCount(1, $this->held());
    }

    public function test_the_rest_of_the_spell_is_held_even_if_the_game_goes_on_again(): void
    {
        $goal = $this->deviceId(2);
        $this->record($this->sam, $this->offline(['client_id' => $goal]))->assertAccepted();
        $this->actingAs($this->admin)->deleteJson($this->url("/events/{$this->catch}"))->assertNoContent();
        $this->assertFalse($this->load($this->sam)['game']['finished']);

        // Its goal isn't in the game, so there would be nothing to credit.
        $this->patchJson($this->url("/events/{$goal}"), $this->offline(['shirt_number' => 9]))->assertAccepted();

        $this->assertSame(['record', 'edit'], array_column($this->held(), 'kind'));
    }

    public function test_once_used_the_rest_of_the_spell_goes_into_the_game(): void
    {
        $goal = $this->deviceId(2);
        $this->record($this->sam, $this->offline(['client_id' => $goal]))->assertAccepted();
        $this->record($this->admin, ['client_id' => $goal, 'seen' => $this->load($this->admin)['lastChange']])->assertCreated();
        $this->deleteJson($this->url('/attention'), ['used' => $this->held()[0]['held_id']])->assertNoContent();

        $this->actingAs($this->sam)->patchJson($this->url("/events/{$goal}"), $this->offline(['shirt_number' => 9, 'playing' => false]))->assertOk();

        $this->assertSame(9, collect($this->load($this->sam)['gameEvents'])->firstWhere('id', $goal)['shirt_number']);
        $this->assertSame([], $this->held());
    }

    public function test_using_a_held_flag_catch_replaces_the_one_that_finished_the_game(): void
    {
        $caught = ['type' => 'flag_catch', 'team_id' => $this->away->id, 'minute' => 24, 'run_second' => 1440, 'client_id' => $this->deviceId(2)];
        $this->record($this->sam, $this->offline($caught))->assertAccepted();
        $this->assertSame($this->home->id, $this->load($this->sam)['game']['flag_catch_team_id']);

        $this->record($this->admin, ['seen' => $this->load($this->admin)['lastChange']] + $caught)->assertCreated();

        // The event page's copy of the game carries the score.
        $game = $this->getJson("/api/events/{$this->event->id}")->json('games.0');
        $this->assertSame([0, 3, true, $this->away->id], [$game['team_a_score'], $game['team_b_score'], $game['finished'], $game['flag_catch_team_id']]);
    }

    public function test_the_admins_are_told_once_however_many_changes_are_held(): void
    {
        foreach (range(2, 5) as $number) {
            $this->record($this->sam, $this->offline(['client_id' => $this->deviceId($number)]))->assertAccepted();
        }

        $this->assertCount(4, $this->held());
        $this->assertCount(1, $this->load($this->admin)['attention']);
        $this->assertSame(1, $this->admin->notifications()->count());
    }

    public function test_marking_a_game_as_checked_keeps_its_held_changes_and_its_result(): void
    {
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();
        $result = $this->load($this->admin);

        $this->deleteJson($this->url('/attention'))->assertNoContent();

        $checked = $this->load($this->admin);
        $this->assertSame([], $checked['attention']);
        $this->assertSame([$result['game'], $result['gameEvents'], $result['held']], [$checked['game'], $checked['gameEvents'], $checked['held']]);
        $this->assertSame(0, $this->admin->unreadNotifications()->count());
    }

    public function test_throwing_held_changes_away_leaves_the_finished_game_as_it_was(): void
    {
        $goal = $this->offline(['client_id' => $this->deviceId(2)]);
        $before = $this->load($this->admin);
        $this->record($this->sam, $goal)->assertAccepted();
        $shown = $this->load($this->admin);
        // Arrives after the admin's page was loaded.
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(3)]))->assertAccepted();

        // What "Throw away" sends: "Use this version for everyone" without its changes.
        $this->actingAs($this->admin)->deleteJson($this->url('/attention'), ['used' => $shown['held'][0]['held_id'], 'reasons' => $shown['attention']])->assertNoContent();
        $this->assertSame([$this->deviceId(3)], array_column($this->held(), 'client_id'));

        $this->deleteJson($this->url('/attention'), ['used' => $this->held()[0]['held_id'], 'reasons' => []])->assertNoContent();
        $this->assertSame($before, $this->load($this->admin));
        $this->assertFalse($this->load($this->sam)['sentToAdmins']);
        $this->assertSame(0, $this->admin->unreadNotifications()->count());
    }

    public function test_open_pages_are_told_when_held_changes_go_so_no_other_admin_can_use_them(): void
    {
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();
        $used = $this->held()[0]['held_id'];
        Events::fake([GameUpdated::class]);

        $this->deleteJson($this->url('/attention'), ['used' => $used])->assertNoContent();

        Events::assertDispatchedTimes(GameUpdated::class, 1);
    }

    public function test_changes_that_arrive_after_others_were_thrown_away_are_held_and_the_admins_told_again(): void
    {
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();
        $this->actingAs($this->admin)->deleteJson($this->url('/attention'), ['used' => $this->held()[0]['held_id']])->assertNoContent();

        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(3)]))->assertAccepted();

        $this->assertSame([$this->deviceId(3)], array_column($this->held(), 'client_id'));
        $this->assertCount(1, $this->load($this->admin)['attention']);
        $this->assertSame(1, $this->admin->unreadNotifications()->count());
    }

    public function test_only_this_events_admins_see_or_clear_held_changes(): void
    {
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();
        $other = User::factory()->create();
        UserRole::create(['user_id' => $other->id, 'role_id' => Role::EVENT_ADMIN, 'event_id' => Event::forceCreate(['name' => 'Other event', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()])->id]);

        $this->assertNull($this->load($other)['held']);
        // Only the person whose changes they are is told about them.
        $this->assertFalse($this->load($other)['sentToAdmins']);
        $this->assertTrue($this->load($this->sam)['sentToAdmins']);
        $this->actingAs($other);
        $this->deleteJson($this->url('/attention'), ['used' => PHP_INT_MAX])->assertForbidden();

        // Site admins and global event admins run every event.
        $this->assertCount(1, $this->load(User::factory()->withRole()->create())['held']);
        $this->assertCount(1, $this->held());
    }

    public function test_an_admin_of_another_event_cannot_have_changes_held_for_this_game(): void
    {
        $other = Event::forceCreate(['name' => 'Other event', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $stranger = User::factory()->create();
        UserRole::create(['user_id' => $stranger->id, 'role_id' => Role::EVENT_ADMIN, 'event_id' => $other->id]);
        $url = "/api/events/{$other->id}/games/{$this->game->id}/events/{$this->card}";

        $this->actingAs($stranger);
        $this->patchJson($url, $this->offline(['shirt_number' => 9]))->assertNotFound();
        $this->postJson("{$url}/release", $this->offline())->assertNotFound();

        $this->assertSame([], $this->held());
    }

    public function test_using_one_games_changes_leaves_another_games_alone(): void
    {
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();
        $other = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $this->home->id, 'team_b_id' => $this->away->id, 'start_time' => now()]);

        $this->actingAs($this->admin)->deleteJson("/api/events/{$this->event->id}/games/{$other->id}/attention", ['used' => PHP_INT_MAX])->assertNoContent();

        $this->assertCount(1, $this->held());
    }

    public function test_held_changes_outlive_the_account_that_sent_them(): void
    {
        $this->record($this->sam, $this->offline(['client_id' => $this->deviceId(2)]))->assertAccepted();

        $this->sam->delete();

        $this->assertCount(1, $this->held());
    }
}
