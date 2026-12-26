<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PitchesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Event $event;

    /** @var list<Team> */
    private array $teams = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withRole()->create();
        $this->event = Event::forceCreate(['name' => 'Pitch Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()->addDay(), 'pitches' => 2]);

        foreach (['North', 'South', 'East', 'West'] as $name) {
            $team = Team::forceCreate(['name' => $name, 'club_id' => 0]);
            EventTeam::create(['event_id' => $this->event->id, 'team_id' => $team->id, 'active' => 1]);
            $this->teams[] = $team;
        }
    }

    private function addGame(int $a, int $b, string $time, int $pitch)
    {
        return $this->actingAs($this->admin)->postJson("/api/events/{$this->event->id}/games", [
            'team_a_id' => $this->teams[$a]->id,
            'team_b_id' => $this->teams[$b]->id,
            'start_time' => now()->addDay()->format('Y-m-d')."T{$time}",
            'pitch' => $pitch,
        ]);
    }

    public function test_a_pitch_holds_one_game_per_slot(): void
    {
        $first = $this->addGame(0, 1, '10:00', 1)->assertCreated()->assertJsonPath('pitch', 1);

        // Same pitch, same slot (exact or overlapping): refused.
        $this->addGame(2, 3, '10:00', 1)->assertUnprocessable()->assertJsonValidationErrorFor('pitch');
        $this->addGame(2, 3, '10:30', 1)->assertUnprocessable()->assertJsonValidationErrorFor('pitch');
        // Another pitch, or the next slot: fine.
        $this->addGame(2, 3, '10:00', 2)->assertCreated();
        $this->addGame(2, 3, '10:50', 1)->assertCreated();
        // Past the event's pitches: refused.
        $this->addGame(0, 2, '12:00', 3)->assertUnprocessable()->assertJsonValidationErrorFor('pitch');

        // Saving a game in its own slot doesn't clash with itself.
        $this->actingAs($this->admin)->patchJson("/api/events/{$this->event->id}/games/{$first->json('id')}", [
            'team_a_id' => $this->teams[1]->id,
            'team_b_id' => $this->teams[0]->id,
            'start_time' => now()->addDay()->format('Y-m-d').'T10:00',
            'pitch' => 1,
        ])->assertOk();
    }

    public function test_a_team_plays_one_game_per_slot(): void
    {
        $first = $this->addGame(0, 1, '10:00', 1)->assertCreated();

        // Either side of the new game, whichever side it was on in the other one.
        $this->addGame(0, 2, '10:49', 2)->assertUnprocessable()->assertJsonPath('errors.team_a_id.0', 'North already has a game at 10:00.');
        $this->addGame(2, 0, '09:11', 2)->assertUnprocessable()->assertJsonPath('errors.team_b_id.0', 'North already has a game at 10:00.');
        $this->addGame(1, 2, '10:00', 2)->assertUnprocessable()->assertJsonPath('errors.team_a_id.0', 'South already has a game at 10:00.');
        $this->addGame(2, 1, '10:00', 2)->assertUnprocessable()->assertJsonPath('errors.team_b_id.0', 'South already has a game at 10:00.');

        // Exactly one slot before or after: fine.
        $this->addGame(0, 2, '10:50', 2)->assertCreated();
        $this->addGame(3, 1, '09:10', 2)->assertCreated();

        // Its own slot is fine when edited; another game's isn't.
        $edit = fn (string $time) => $this->patchJson("/api/events/{$this->event->id}/games/{$first->json('id')}", [
            'team_a_id' => $this->teams[0]->id,
            'team_b_id' => $this->teams[1]->id,
            'start_time' => now()->addDay()->format('Y-m-d')."T{$time}",
            'pitch' => 1,
        ]);
        $edit('10:00')->assertOk();
        $edit('10:01')->assertUnprocessable()->assertJsonPath('errors.team_a_id.0', 'North already has a game at 10:50.');
    }

    public function test_a_team_cannot_play_at_two_events_at_once(): void
    {
        $other = Event::forceCreate(['name' => 'Other Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()->addDay()]);
        Game::create(['event_id' => (string) $other->id, 'team_a_id' => $this->teams[0]->id, 'team_b_id' => $this->teams[1]->id, 'start_time' => now()->addDay()->format('Y-m-d').' 10:00:00', 'pitch' => 1]);

        $this->addGame(0, 2, '10:00', 1)->assertUnprocessable()->assertJsonValidationErrorFor('team_a_id');
        $this->addGame(2, 1, '10:00', 1)->assertUnprocessable()->assertJsonValidationErrorFor('team_b_id');
        $this->addGame(2, 3, '10:00', 1)->assertCreated();
    }

    public function test_a_game_is_on_one_of_the_events_days(): void
    {
        $this->event->forceFill(['date_start' => '2030-06-07', 'date_end' => '2030-06-09'])->save();
        $fixture = fn (string $start) => [
            'team_a_id' => $this->teams[0]->id,
            'team_b_id' => $this->teams[1]->id,
            'start_time' => $start,
            'pitch' => 1,
        ];
        $add = fn (string $start) => $this->actingAs($this->admin)->postJson("/api/events/{$this->event->id}/games", $fixture($start));
        $message = "The game must be on the event's dates: 7 June 2030 to 9 June 2030.";

        $add('2030-06-06T23:59')->assertUnprocessable()->assertJsonPath('errors.start_time.0', $message);
        $add('2030-06-10T00:00')->assertUnprocessable()->assertJsonPath('errors.start_time.0', $message);
        $add('2030-06-07T00:00')->assertCreated();
        $last = $add('2030-06-09T23:59')->assertCreated()->json('id');

        $this->patchJson("/api/events/{$this->event->id}/games/{$last}", $fixture('2030-06-10T00:00'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.start_time.0', $message);

        $this->event->forceFill(['date_end' => '2030-06-07'])->save();
        $add('2030-06-08T10:00')->assertJsonPath('errors.start_time.0', "The game must be on the event's dates: 7 June 2030.");
    }

    public function test_new_event_dates_keep_the_games_inside_them(): void
    {
        Storage::fake('public');
        $this->event->forceFill(['date_start' => '2030-06-07', 'date_end' => '2030-06-10'])->save();
        $game = fn (string $start) => Game::create(['event_id' => (string) $this->event->id, 'team_a_id' => $this->teams[0]->id, 'team_b_id' => $this->teams[1]->id, 'start_time' => $start, 'pitch' => 1]);
        $game('2030-06-08 00:00:00');
        $game('2030-06-09 23:59:00');
        // Another event's game doesn't matter.
        Game::create(['event_id' => '999', 'team_a_id' => $this->teams[0]->id, 'team_b_id' => $this->teams[1]->id, 'start_time' => '2030-06-07 10:00:00', 'pitch' => 1]);
        $update = fn (string $start, string $end, array $changes = []) => $this->actingAs($this->admin)->patchJson("/api/events/{$this->event->id}", $changes + [
            'name' => 'Pitch Cup', 'event_type' => 1, 'date_start' => $start, 'date_end' => $end, 'pitches' => 2, 'timeouts' => 1,
        ]);
        $tooLate = 'A game is on 8 June 2030, so the event must start by then.';
        $tooEarly = "A game is on 9 June 2030, so the event can't end before then.";

        $update('2030-06-09', '2030-06-10', ['logo' => UploadedFile::fake()->create('logo.png', 10, 'image/png')])
            ->assertUnprocessable()
            ->assertExactJson(['message' => $tooLate, 'errors' => ['date_start' => [$tooLate]]]);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $update('2030-06-07', '2030-06-08')
            ->assertUnprocessable()
            ->assertExactJson(['message' => $tooEarly, 'errors' => ['date_end' => [$tooEarly]]]);
        // The whole event moved: its games have to move first.
        $update('2030-07-07', '2030-07-10')->assertUnprocessable()->assertJsonPath('errors.date_start.0', $tooLate);
        $this->assertSame('2030-06-07', substr($this->event->fresh()->date_start, 0, 10));

        // Down to just the days with games, then wider.
        $update('2030-06-08', '2030-06-09')->assertNoContent();
        $update('2030-06-01', '2030-06-30')->assertNoContent();
    }

    public function test_games_already_outside_the_event_dates_never_block_saving(): void
    {
        $this->event->forceFill(['date_start' => '2030-06-07', 'date_end' => '2030-06-10'])->save();
        foreach (['2030-06-06 23:59:00', '2030-06-08 10:00:00', '2030-06-11 00:00:00'] as $start) {
            Game::create(['event_id' => (string) $this->event->id, 'team_a_id' => $this->teams[0]->id, 'team_b_id' => $this->teams[1]->id, 'start_time' => $start, 'pitch' => 1]);
        }
        $update = fn (string $start, string $end) => $this->actingAs($this->admin)->patchJson("/api/events/{$this->event->id}", [
            'name' => 'Renamed Cup', 'event_type' => 1, 'date_start' => $start, 'date_end' => $end, 'pitches' => 3, 'timeouts' => 1,
        ]);

        $update('2030-06-07', '2030-06-10')->assertNoContent();
        $this->assertSame('Renamed Cup', $this->event->fresh()->name);
        // Shorter is fine too while the game that is inside stays inside.
        $update('2030-06-08', '2030-06-08')->assertNoContent();
        $update('2030-06-09', '2030-06-09')->assertJsonValidationErrors(['date_start' => 'A game is on 8 June 2030']);
    }

    public function test_pitches_cannot_drop_below_a_pitch_in_use(): void
    {
        $this->addGame(0, 1, '10:00', 2)->assertCreated();
        $update = fn (int $pitches) => $this->actingAs($this->admin)->patchJson("/api/events/{$this->event->id}", [
            'name' => 'Pitch Cup',
            'event_type' => 1,
            'date_start' => now()->toDateString(),
            'date_end' => now()->addDay()->toDateString(),
            'pitches' => $pitches,
            'timeouts' => 1,
        ]);

        $update(1)->assertUnprocessable()->assertJsonValidationErrorFor('pitches');
        $update(4)->assertNoContent();
        $this->assertSame(4, (int) $this->event->fresh()->pitches);
    }
}
