<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\GameOfficial;
use App\Models\Role;
use App\Models\Team;
use App\Models\UserRefereeTest;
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
        $this->assertSame(80, ClubUser::count());
        $this->assertSame(8, UserRole::where('role_id', Role::CLUB_ADMIN)->count());
        $this->assertSame(3, Event::count());
        $this->assertSame(12, EventTeam::count());
        // 14 of each club's 20 players, for each of the 4 teams at each of the 3 events.
        $this->assertSame(168, EventRoster::count());
        // Round robin of 4 teams: 6 games per event.
        $this->assertSame(18, Game::count());
        // ...in 3 hourly slots of 2 games, with every pairing once and no team twice in a slot.
        foreach (Event::all() as $event) {
            $games = Game::where('event_id', (string) $event->id)->get();
            $slots = $games->groupBy(fn ($game) => (string) $game->start_time);
            $this->assertSame([2, 2, 2], $slots->map->count()->values()->all());
            // Each game in a slot on its own pitch, out of the event's 2.
            $this->assertSame(2, (int) $event->pitches);
            $slots->each(fn ($slot) => $this->assertSame([1, 2], $slot->pluck('pitch')->map(fn ($p) => (int) $p)->sort()->values()->all()));
            $slots->each(fn ($slot) => $this->assertSame(4, $slot->flatMap(fn ($g) => [$g->team_a_id, $g->team_b_id])->unique()->count()));
            $this->assertSame(6, $games->map(fn ($g) => collect([$g->team_a_id, $g->team_b_id])->sort()->join('-'))->unique()->count());
        }

        // Officials: qualified, from a club not in the game, and not playing or officiating elsewhere in the slot.
        $this->assertGreaterThan(0, GameOfficial::count());
        $clubOf = ClubUser::pluck('club_id', 'user_id');
        $teamClub = Team::pluck('club_id', 'id');

        foreach (GameOfficial::all() as $official) {
            $game = Game::find($official->game_id);
            $test = GameOfficial::POSITIONS[$official->position]['test'];
            $slotGames = Game::where('event_id', $game->event_id)->where('start_time', $game->start_time)->get();

            $this->assertNotContains($clubOf[$official->user_id], [$teamClub[$game->team_a_id], $teamClub[$game->team_b_id]]);
            if ($test !== null) {
                $this->assertTrue(UserRefereeTest::where('user_id', $official->user_id)->where('referee_test_id', $test)->exists());
            }
            $this->assertFalse(EventRoster::where('event_id', $game->event_id)->where('user_id', $official->user_id)
                ->whereIn('team_id', $slotGames->flatMap(fn ($g) => [$g->team_a_id, $g->team_b_id]))->exists());
            $this->assertSame(1, GameOfficial::whereIn('game_id', $slotGames->pluck('id'))->where('user_id', $official->user_id)->count());
        }

        // Rostered players belong to the club whose team they're on.
        $this->assertSame(0, EventRoster::join('teams', 'teams.id', '=', 'event_rosters.team_id')
            ->leftJoin('club_user', fn ($join) => $join->on('club_user.user_id', '=', 'event_rosters.user_id')
                ->on('club_user.club_id', '=', 'teams.club_id'))
            ->whereNull('club_user.id')
            ->count());
    }
}
