<?php

namespace Database\Seeders;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\RefereeTest;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRefereeTest;
use App\Models\UserRole;
use App\Support\UkPlaces;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Sample clubs, players, events and fixtures for trying the app out.
 * Adds a new set every run: use `php artisan migrate:fresh --seed` for a clean database.
 */
class DemoDataSeeder extends Seeder
{
    private const CLUBS = ['Northside Nomads', 'Riverside Rovers', 'Eastgate Eagles', 'Westbrook Wolves'];

    private const PLAYERS_PER_CLUB = 15;

    private const ADMINS_PER_CLUB = 2;

    /** Share of each club's players put on its roster for each event. */
    private const ROSTER_SHARE = 0.7;

    public function run(): void
    {
        $places = UkPlaces::all();
        $teams = [];

        foreach (self::CLUBS as $name) {
            $club = Club::create([
                'name' => $name,
                'club_type' => 1,
                'location' => $places === [] ? null : $places[array_rand($places)],
                'active' => true,
            ]);
            // A club's first team shares its name, as when a club is made in the app.
            $team = Team::create(['name' => $name, 'club_id' => $club->id]);

            $players = User::factory()->count(self::PLAYERS_PER_CLUB)->create();

            foreach ($players as $index => $player) {
                ClubUser::create(['club_id' => $club->id, 'user_id' => $player->id]);

                if ($index < self::ADMINS_PER_CLUB) {
                    UserRole::create(['user_id' => $player->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $club->id]);
                }

                // Some referee tests, so game officials can be scheduled.
                foreach ([RefereeTest::HEAD_REFEREE, RefereeTest::ASSISTANT_REFEREE, RefereeTest::FLAG_REFEREE] as $test) {
                    if (random_int(0, 1) === 1) {
                        UserRefereeTest::create(['user_id' => $player->id, 'referee_test_id' => $test]);
                    }
                }
            }

            $teams[] = ['team' => $team, 'players' => $players];
        }

        // One finished, one under way today, one to come.
        $events = [
            ['Autumn Cup', Carbon::today()->subMonth(), 1],
            ['Winter League', Carbon::today(), 2],
            ['Spring Open', Carbon::today()->addMonth(), 1],
        ];

        foreach ($events as [$name, $start, $days]) {
            $event = Event::create([
                'name' => $name,
                'event_type' => 1,
                'date_start' => $start->toDateString(),
                'date_end' => $start->copy()->addDays($days - 1)->toDateString(),
            ]);

            foreach ($teams as ['team' => $team, 'players' => $players]) {
                EventTeam::create(['event_id' => $event->id, 'team_id' => $team->id, 'active' => 1]);

                $picked = $players->shuffle()->take((int) round(self::PLAYERS_PER_CLUB * self::ROSTER_SHARE))->values();

                foreach ($picked as $number => $player) {
                    EventRoster::create([
                        'event_id' => $event->id,
                        'team_id' => $team->id,
                        'user_id' => $player->id,
                        'shirt_number' => $number + 1,
                    ]);
                }
            }

            // Every team plays every other once, an hour apart from 10:00.
            $kickOff = $start->copy()->setTime(10, 0);

            foreach ($teams as $a => ['team' => $home]) {
                foreach (array_slice($teams, $a + 1) as ['team' => $away]) {
                    Game::create([
                        'event_id' => (string) $event->id,
                        'team_a_id' => $home->id,
                        'team_b_id' => $away->id,
                        'start_time' => $kickOff,
                    ]);
                    $kickOff = $kickOff->copy()->addHour();
                }
            }
        }
    }
}
