<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamShorthandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_team_keeps_an_optional_shorthand_name(): void
    {
        $admin = User::factory()->withRole()->create();
        $club = Club::forceCreate(['name' => 'Southampton Quadball Club', 'club_type' => 1, 'active' => true]);
        $details = ['name' => 'Southampton Firsts', 'club_id' => $club->id];

        $this->actingAs($admin)->postJson('/api/teams', $details + ['shorthand_name' => 'Soton'])
            ->assertCreated()
            ->assertJsonPath('shorthand_name', 'Soton');
        $team = Team::first();

        $this->actingAs($admin)->getJson('/api/teams')->assertJsonPath('teams.0.shorthand_name', 'Soton');
        $this->actingAs($admin)->getJson("/api/clubs/{$club->id}")->assertJsonPath('teams.0.shorthand_name', 'Soton');

        // Cleared, it goes back to null so screen readers use the initials.
        $this->actingAs($admin)->patchJson("/api/teams/{$team->id}", $details + ['shorthand_name' => ''])->assertNoContent();
        $this->assertNull($team->fresh()->shorthand_name);

        $this->actingAs($admin)->patchJson("/api/teams/{$team->id}", $details + ['shorthand_name' => str_repeat('a', 21)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('shorthand_name');
    }
}
