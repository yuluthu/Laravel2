<?php

namespace Database\Seeders;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\EventTeam;
use App\Models\Game;
use App\Models\GameOfficial;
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

    private const PLAYERS_PER_CLUB = 20;

    private const ADMINS_PER_CLUB = 2;

    /** Share of each club's players put on its roster for each event. */
    private const ROSTER_SHARE = 0.7;

    public function run(): void
    {
        $places = UkPlaces::all();
        $teams = [];
        $testsOf = [];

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
                        $testsOf[$player->id][] = $test;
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
                // Enough for every game in a round to be played at once.
                'pitches' => intdiv(count($teams), 2),
            ]);

            $rostered = [];

            foreach ($teams as $index => ['team' => $team, 'players' => $players]) {
                EventTeam::create(['event_id' => $event->id, 'team_id' => $team->id, 'active' => 1]);

                $picked = $players->shuffle()->take((int) round(self::PLAYERS_PER_CLUB * self::ROSTER_SHARE))->values();
                $rostered[$index] = $picked->pluck('id')->all();

                foreach ($picked as $number => $player) {
                    EventRoster::create([
                        'event_id' => $event->id,
                        'team_id' => $team->id,
                        'user_id' => $player->id,
                        'shirt_number' => $number + 1,
                    ]);
                }
            }

            // Every team plays every other once (circle method): one round an hour from 10:00,
            // a round's games all kick off together and no team plays twice in a slot.
            $kickOff = $start->copy()->setTime(10, 0);
            $order = array_keys($teams);
            if (count($order) % 2 === 1) {
                $order[] = null; // bye
            }
            $size = count($order);

            for ($round = 1; $round < $size; $round++) {
                $pairs = [];
                for ($i = 0; $i < $size / 2; $i++) {
                    [$a, $b] = [$order[$i], $order[$size - 1 - $i]];
                    if ($a !== null && $b !== null) {
                        $pairs[] = [$a, $b];
                    }
                }

                // Nobody officiates while playing or officiating another game in this slot.
                $busy = [];
                foreach (array_merge(...$pairs) as $index) {
                    $busy += array_fill_keys($rostered[$index], true);
                }

                foreach ($pairs as $pitch => [$a, $b]) {
                    $game = Game::create([
                        'event_id' => (string) $event->id,
                        'team_a_id' => $teams[$a]['team']->id,
                        'team_b_id' => $teams[$b]['team']->id,
                        'start_time' => $kickOff,
                        'pitch' => $pitch + 1,
                    ]);

                    // Officials come from the clubs not playing, so there's no conflict of interest.
                    $pool = collect($teams)->except([$a, $b])->flatMap(fn ($team) => $team['players'])->shuffle();

                    foreach (GameOfficial::POSITIONS as $position => ['slots' => $slots, 'test' => $test]) {
                        for ($slot = 1; $slot <= $slots; $slot++) {
                            $official = $pool->first(fn ($player) => ! isset($busy[$player->id])
                                && ($test === null || in_array($test, $testsOf[$player->id] ?? [], true)));

                            // No one qualified and free: leave the slot empty for an admin to fill.
                            if ($official !== null) {
                                GameOfficial::create(['game_id' => $game->id, 'user_id' => $official->id, 'position' => $position, 'slot' => $slot]);
                                $busy[$official->id] = true;
                            }
                        }
                    }
                }
                $kickOff = $kickOff->copy()->addHour();
                // Keep the first team fixed and rotate the rest one place.
                array_splice($order, 1, 0, [array_pop($order)]);
            }
        }
    }
}
