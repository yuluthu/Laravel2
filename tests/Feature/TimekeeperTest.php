<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Game;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TimekeeperTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sam;

    private User $alex;

    private Event $event;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withRole()->create();
        $this->sam = User::factory()->create();
        $this->alex = User::factory()->create();
        $this->event = Event::forceCreate(['name' => 'Test event', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $home = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
        $this->game = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $home->id, 'team_b_id' => $away->id, 'start_time' => now()]);
    }

    private function url(string $rest = ''): string
    {
        return "/api/events/{$this->event->id}/games/{$this->game->id}{$rest}";
    }

    private function claim(User $user, string $code)
    {
        return $this->actingAs($user)->postJson($this->url('/timekeeper'), ['code' => $code]);
    }

    private function startClock(User $user)
    {
        return $this->actingAs($user)->putJson($this->url('/clock'), ['elapsed' => 0, 'running' => true]);
    }

    public function test_every_game_gets_a_six_character_code(): void
    {
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', $this->game->timekeeper_code);
    }

    public function test_only_admins_are_sent_the_code(): void
    {
        $this->actingAs($this->sam)->getJson($this->url())
            ->assertJson(['canEdit' => false, 'canClaim' => true, 'timekeeper' => null]);
        $this->actingAs($this->sam)->getJson("/api/events/{$this->event->id}")
            ->assertJsonMissingPath('games.0.timekeeper_code');

        $this->actingAs($this->admin)->getJson($this->url())
            ->assertJson(['canEdit' => true, 'canClaim' => false, 'timekeeper' => ['code' => $this->game->timekeeper_code, 'name' => null]]);
        $this->actingAs($this->admin)->getJson("/api/events/{$this->event->id}")
            ->assertJsonPath('games.0.timekeeper_code', $this->game->timekeeper_code);
    }

    public function test_a_wrong_code_gives_nothing(): void
    {
        $this->claim($this->sam, 'WRONG1')->assertStatus(422)->assertJsonPath('errors.code.0', "That code isn't right.");
        $this->startClock($this->sam)->assertForbidden();
    }

    public function test_the_code_holder_timekeeps_and_nobody_else_can(): void
    {
        // Typed as it might be copied off paper.
        $typed = strtolower(substr($this->game->timekeeper_code, 0, 3).'-'.substr($this->game->timekeeper_code, 3));
        $this->claim($this->sam, $typed)->assertNoContent();

        // A refresh or another device: access comes from the account, not the page.
        $this->actingAs($this->sam)->getJson($this->url())->assertJson(['canEdit' => true, 'canClaim' => false]);
        $this->startClock($this->sam)->assertNoContent();

        $this->actingAs($this->alex)->getJson($this->url())->assertJson(['canEdit' => false, 'canClaim' => false]);
        $this->claim($this->alex, $this->game->timekeeper_code)->assertStatus(422);
        $this->startClock($this->alex)->assertForbidden();

        $this->actingAs($this->admin)->getJson($this->url())->assertJsonPath('timekeeper.name', $this->sam->name);
        $this->startClock($this->admin)->assertNoContent();
    }

    public function test_the_code_holder_loses_edit_rights_two_hours_after_kick_off(): void
    {
        $this->claim($this->sam, $this->game->timekeeper_code)->assertNoContent();
        $this->startClock($this->sam)->assertNoContent();

        $this->travel(119)->minutes();
        $this->startClock($this->sam)->assertNoContent();

        $this->travel(2)->minutes();
        $this->startClock($this->sam)->assertForbidden();
        $this->actingAs($this->sam)->getJson($this->url())->assertJson(['canEdit' => false, 'canClaim' => false]);
        $this->startClock($this->admin)->assertNoContent();
    }

    public function test_an_admin_unlock_lets_someone_new_take_over_with_the_same_code(): void
    {
        $this->claim($this->sam, $this->game->timekeeper_code)->assertNoContent();

        $this->actingAs($this->sam)->deleteJson($this->url('/timekeeper'))->assertForbidden();
        $this->actingAs($this->admin)->deleteJson($this->url('/timekeeper'))->assertNoContent();

        $this->startClock($this->sam)->assertForbidden();
        $this->claim($this->alex, $this->game->timekeeper_code)->assertNoContent();
        $this->startClock($this->alex)->assertNoContent();
    }

    public function test_guests_get_no_code_box(): void
    {
        $this->getJson($this->url())->assertJson(['canEdit' => false, 'canClaim' => false, 'timekeeper' => null]);
        $this->postJson($this->url('/timekeeper'), ['code' => $this->game->timekeeper_code])->assertUnauthorized();
    }
}
