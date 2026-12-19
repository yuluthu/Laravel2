<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\GameOfficial;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BoardTest extends TestCase
{
    use RefreshDatabase;

    public function test_games_from_every_event_show_with_their_events_in_order(): void
    {
        $home = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
        $later = Event::forceCreate(['name' => 'Later cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $sooner = Event::forceCreate(['name' => 'Sooner cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $game = fn (Event $event, $start) => Game::forceCreate(['event_id' => (string) $event->id, 'team_a_id' => $home->id, 'team_b_id' => $away->id, 'start_time' => $start]);

        $first = $game($sooner, now()->addHour());
        $second = $game($later, now()->addHours(2));
        $game($sooner, now()->subHours(5)); // long over: left off

        $this->getJson('/api/board')
            ->assertOk()
            ->assertJsonPath('events', [
                ['id' => $sooner->id, 'name' => 'Sooner cup'],
                ['id' => $later->id, 'name' => 'Later cup'],
            ])
            ->assertJsonPath('fixtures.*.game_id', [$first->id, $second->id])
            ->assertJsonPath('fixtures.*.event_id', [$sooner->id, $later->id])
            ->assertJsonPath('fixtures.*.pitch', [1, 1])
            ->assertJsonPath('fixtures.0.when', $first->start_time->format('D j M · H:i'));
    }

    public function test_finished_games_do_not_push_live_and_upcoming_ones_off_the_board(): void
    {
        $home = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
        $cup = Event::forceCreate(['name' => 'Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $game = fn ($start, $finished = null) => Game::forceCreate(['event_id' => (string) $cup->id, 'team_a_id' => $home->id, 'team_b_id' => $away->id, 'start_time' => $start, 'finished_at' => $finished]);

        // As many as the board has room for, all earlier than the games still to watch.
        foreach (range(1, 8) as $ignored) {
            $game(now()->subHours(2), now()->subHour());
        }

        $live = $game(now()->subMinutes(10));
        $upcoming = $game(now()->addHour());

        $this->getJson('/api/board')->assertJsonPath('fixtures.*.game_id', [$live->id, $upcoming->id]);
    }

    public function test_the_roster_board_shows_only_the_players_own_games_at_each_event(): void
    {
        $player = User::factory()->create();
        $mine = Team::forceCreate(['name' => 'Mine', 'club_id' => 0]);
        $other = Team::forceCreate(['name' => 'Other', 'club_id' => 0]);
        $third = Team::forceCreate(['name' => 'Third', 'club_id' => 0]);
        $cup = Event::forceCreate(['name' => 'Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        $league = Event::forceCreate(['name' => 'League', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);
        EventRoster::create(['event_id' => $cup->id, 'team_id' => $mine->id, 'user_id' => $player->id]);
        $game = fn (Event $event, Team $a, Team $b) => Game::forceCreate(['event_id' => (string) $event->id, 'team_a_id' => $a->id, 'team_b_id' => $b->id, 'start_time' => now()->addHour()]);

        $shown = $game($cup, $other, $mine);
        $game($cup, $other, $third);   // not their team
        $game($league, $mine, $other); // their team, but not rostered at this event
        $refereeing = $game($league, $other, $third);
        GameOfficial::create(['game_id' => $refereeing->id, 'user_id' => $player->id, 'position' => 1, 'slot' => 1]);

        $this->actingAs($player)->getJson('/api/board?roster=1')
            ->assertJsonPath('fixtures.*.game_id', [$shown->id, $refereeing->id])
            ->assertJsonPath('fixtures.*.role', ['Playing for Mine', 'Head referee'])
            ->assertJsonPath('events.*.name', ['Cup', 'League']);

        // The public board shows everything, with no role.
        $this->getJson('/api/board')->assertJsonCount(4, 'fixtures')->assertJsonPath('fixtures.0.role', null);
    }
}
