<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\Role;
use App\Models\UserRole;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_clubs_players_events_rosters_and_games(): void
    {
        $this->seed(DemoDataSeeder::class);

        $this->assertSame(4, Club::count());
        $this->assertSame(60, ClubUser::count());
        $this->assertSame(8, UserRole::where('role_id', Role::CLUB_ADMIN)->count());
        $this->assertSame(3, Event::count());
        $this->assertSame(12, EventTeam::count());
        // 11 of each club's 15 players, for each of the 4 teams at each of the 3 events.
        $this->assertSame(132, EventRoster::count());
        // Round robin of 4 teams: 6 games per event.
        $this->assertSame(18, Game::count());

        // Rostered players belong to the club whose team they're on.
        $this->assertSame(0, EventRoster::join('teams', 'teams.id', '=', 'event_rosters.team_id')
            ->leftJoin('club_user', fn ($join) => $join->on('club_user.user_id', '=', 'event_rosters.user_id')
                ->on('club_user.club_id', '=', 'teams.club_id'))
            ->whereNull('club_user.id')
            ->count());
    }
}
