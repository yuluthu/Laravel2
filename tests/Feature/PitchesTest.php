<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventTeam;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
