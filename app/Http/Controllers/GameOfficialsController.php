<?php

namespace App\Http\Controllers;

use App\Models\ClubUser;
use App\Models\Event;
use App\Models\EventRoster;
use App\Models\Game;
use App\Models\GameOfficial;
use App\Models\RefereeTest;
use App\Models\User;
use App\Models\UserRefereeTest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Who is scheduled to officiate a game. Everyone can see it; that event's admins change it. */
class GameOfficialsController extends Controller
{
    /** Minutes either side of a game's start that count as the same time for double bookings. */
    private const CLASH_MINUTES = 50;

    public function show(Request $request, int $event, int $game): JsonResponse
    {
        $record = $this->findGame($event, $game);
        $canEdit = (bool) $request->user()?->canManageEvents($event);
        $tests = RefereeTest::pluck('name', 'id');
        $testsOf = UserRefereeTest::get(['user_id', 'referee_test_id'])->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('referee_test_id')->map(fn ($id) => (int) $id)->all());
        $clashes = $this->clashes($record);
        $playing = $this->playingIn($record);
        $conflicts = $this->conflictClubs($record);

        $officials = GameOfficial::join('users', 'users.id', '=', 'game_officials.user_id')
            ->where('game_officials.game_id', $game)
            ->get(['game_officials.position', 'game_officials.slot', 'users.id', 'users.name'])
            ->map(function ($row) use ($tests, $testsOf, $clashes, $playing, $conflicts) {
                $test = GameOfficial::POSITIONS[$row->position]['test'] ?? null;
                $warnings = $clashes[$row->id] ?? [];

                // Changes since they were scheduled: kept in the slot, but flagged.
                if (isset($playing[$row->id])) {
                    $warnings[] = "Now on {$playing[$row->id]}'s roster for this game";
                }

                if ($test !== null && ! in_array($test, $testsOf[$row->id] ?? [], true)) {
                    $warnings[] = "Hasn't passed the {$tests[$test]} test";
                }

                return [
                    'position' => (int) $row->position,
                    'slot' => (int) $row->slot,
                    'id' => (int) $row->id,
                    'name' => $row->name,
                    'conflict_club' => $conflicts[$row->id] ?? null,
                    'warnings' => $warnings,
                ];
            })
            ->values();

        return response()->json([
            'canEdit' => $canEdit,
            'positions' => collect(GameOfficial::POSITIONS)->map(fn ($position, $id) => [
                'id' => $id,
                'label' => $position['label'],
                'slots' => $position['slots'],
                'test' => $position['test'],
                'test_name' => $position['test'] === null ? null : $tests[$position['test']],
            ])->values(),
            'officials' => $officials,
            'choices' => $canEdit ? $this->choices($record, $testsOf, $clashes, $playing, $conflicts) : [],
        ]);
    }

    /** Everyone who could officiate at an event, for its admins to plan with. */
    public function forEvent(Request $request, int $event): JsonResponse
    {
        abort_unless(Event::where('id', $event)->exists(), 404);
        abort_unless($request->user()?->canManageEvents($event), 403);

        $testsOf = UserRefereeTest::get(['user_id', 'referee_test_id'])->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('referee_test_id')->map(fn ($id) => (int) $id)->sort()->values()->all());
        $teamOf = EventRoster::join('teams', 'teams.id', '=', 'event_rosters.team_id')
            ->where('event_rosters.event_id', $event)
            ->pluck('teams.name', 'event_rosters.user_id');
        $clubOf = ClubUser::join('clubs', 'clubs.id', '=', 'club_user.club_id')->pluck('clubs.name', 'club_user.user_id');
        $scheduled = GameOfficial::join('games', 'games.id', '=', 'game_officials.game_id')
            ->where('games.event_id', (string) $event)
            ->get(['game_officials.user_id'])
            ->countBy('user_id');

        return response()->json([
            'tests' => RefereeTest::orderBy('id')->get(['id', 'name'])
                ->map(fn ($test) => ['id' => (int) $test->id, 'name' => $test->name]),
            'people' => User::orderBy('name')->get(['id', 'name'])->map(fn ($user) => [
                'id' => (int) $user->id,
                'name' => $user->name,
                'team' => $teamOf[$user->id] ?? null,
                'club' => $clubOf[$user->id] ?? null,
                'tests' => $testsOf[$user->id] ?? [],
                'scheduled' => $scheduled[$user->id] ?? 0,
            ]),
        ]);
    }

    /** Puts someone in a slot, replacing whoever was there. */
    public function update(Request $request, int $event, int $game, int $position, int $slot): JsonResponse
    {
        $record = $this->findGame($event, $game);
        abort_unless($request->user()?->canManageEvents($event), 403);
        abort_unless($slot >= 1 && $slot <= (GameOfficial::POSITIONS[$position]['slots'] ?? 0), 404);

        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $user = User::find($data['user_id'], ['id', 'name']);
        $test = GameOfficial::POSITIONS[$position]['test'];

        if ($test !== null && ! UserRefereeTest::where('user_id', $user->id)->where('referee_test_id', $test)->exists()) {
            return $this->refuse("{$user->name} hasn't passed the ".RefereeTest::where('id', $test)->value('name').' test.');
        }

        if (isset($this->playingIn($record)[$user->id])) {
            return $this->refuse("{$user->name} is on a roster for one of the teams in this game.");
        }

        $elsewhere = GameOfficial::where('game_id', $game)
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('position', '!=', $position)->orWhere('slot', '!=', $slot))
            ->exists();

        if ($elsewhere) {
            return $this->refuse("{$user->name} is already officiating this game.");
        }

        GameOfficial::updateOrCreate(
            ['game_id' => $game, 'position' => $position, 'slot' => $slot],
            ['user_id' => $user->id],
        );

        return response()->json(null, 204);
    }

    public function destroy(Request $request, int $event, int $game, int $position, int $slot): JsonResponse
    {
        $this->findGame($event, $game);
        abort_unless($request->user()?->canManageEvents($event), 403);

        $removed = GameOfficial::where('game_id', $game)->where('position', $position)->where('slot', $slot)->delete();
        abort_unless($removed > 0, 404);

        return response()->json(null, 204);
    }

    private function findGame(int $event, int $game): object
    {
        $record = Game::join('teams as team_a', 'team_a.id', '=', 'games.team_a_id')
            ->join('teams as team_b', 'team_b.id', '=', 'games.team_b_id')
            ->where('games.id', $game)
            ->where('games.event_id', (string) $event)
            ->first([
                'games.id',
                'games.event_id',
                'games.start_time',
                'games.team_a_id',
                'games.team_b_id',
                'team_a.name as team_a_name',
                'team_b.name as team_b_name',
                'team_a.club_id as team_a_club_id',
                'team_b.club_id as team_b_club_id',
            ]);

        if ($record === null) {
            throw new NotFoundHttpException;
        }

        return $record;
    }

    /** Players on either team's roster for this game, keyed by user id, with their team's name. */
    private function playingIn(object $game): array
    {
        return EventRoster::where('event_id', (int) $game->event_id)
            ->whereIn('team_id', [$game->team_a_id, $game->team_b_id])
            ->get(['user_id', 'team_id'])
            ->mapWithKeys(fn ($row) => [
                (int) $row->user_id => (int) $row->team_id === (int) $game->team_a_id ? $game->team_a_name : $game->team_b_name,
            ])
            ->all();
    }

    /**
     * Double bookings: people officiating, or on a roster for a team playing, in another
     * game starting within CLASH_MINUTES of this one, at any event.
     *
     * @return array<int, list<string>> warnings keyed by user id
     */
    private function clashes(object $game): array
    {
        $start = Carbon::parse($game->start_time);
        $nearby = Game::join('teams as team_a', 'team_a.id', '=', 'games.team_a_id')
            ->join('teams as team_b', 'team_b.id', '=', 'games.team_b_id')
            ->where('games.id', '!=', $game->id)
            ->whereBetween('games.start_time', [
                $start->copy()->subMinutes(self::CLASH_MINUTES),
                $start->copy()->addMinutes(self::CLASH_MINUTES),
            ])
            ->get([
                'games.id',
                'games.event_id',
                'games.start_time',
                'games.team_a_id',
                'games.team_b_id',
                'team_a.name as team_a_name',
                'team_b.name as team_b_name',
            ])
            ->keyBy('id');

        $warnings = [];
        $at = fn ($other) => Carbon::parse($other->start_time)->format('H:i');

        foreach (GameOfficial::whereIn('game_id', $nearby->keys())->get(['game_id', 'user_id']) as $row) {
            $other = $nearby[$row->game_id];
            $warnings[(int) $row->user_id][] = "Conflict: officiating {$other->team_a_name} v {$other->team_b_name} at {$at($other)}";
        }

        // shortcut: one roster query per nearby game; fine while few games overlap, batch it if that grows.
        foreach ($nearby as $other) {
            foreach ($this->playingIn($other) as $userId => $team) {
                $warnings[$userId][] = "Conflict: playing for {$team} at {$at($other)}";
            }
        }

        return $warnings;
    }

    /**
     * Members of the clubs with a team in this game, who may have a conflict of interest.
     *
     * @return array<int, string> club name keyed by user id
     */
    private function conflictClubs(object $game): array
    {
        return ClubUser::join('clubs', 'clubs.id', '=', 'club_user.club_id')
            ->whereIn('club_user.club_id', array_filter([(int) $game->team_a_club_id, (int) $game->team_b_club_id]))
            ->pluck('clubs.name', 'club_user.user_id')
            ->all();
    }

    /** Everyone who could be scheduled, people officiating elsewhere at this event first. */
    private function choices(object $game, $testsOf, array $clashes, array $playing, array $conflicts)
    {
        $scheduledHere = GameOfficial::where('game_id', $game->id)->pluck('user_id')->flip();
        $atThisEvent = GameOfficial::join('games', 'games.id', '=', 'game_officials.game_id')
            ->where('games.event_id', (string) $game->event_id)
            ->where('games.id', '!=', $game->id)
            ->pluck('game_officials.user_id')
            ->flip();
        // Their team at this event (a player is on one roster per event) and their club (one at most), for searching.
        $teamOf = EventRoster::join('teams', 'teams.id', '=', 'event_rosters.team_id')
            ->where('event_rosters.event_id', (int) $game->event_id)
            ->pluck('teams.name', 'event_rosters.user_id');
        $clubOf = ClubUser::join('clubs', 'clubs.id', '=', 'club_user.club_id')->pluck('clubs.name', 'club_user.user_id');

        return User::orderBy('name')
            ->get(['id', 'name'])
            ->reject(fn ($user) => isset($playing[$user->id]) || $scheduledHere->has($user->id))
            // Stable sort, so names stay in order within each group.
            ->sortBy(fn ($user) => $atThisEvent->has($user->id) ? 0 : 1)
            ->map(fn ($user) => [
                'id' => (int) $user->id,
                'name' => $user->name,
                'team' => $teamOf[$user->id] ?? null,
                'club' => $clubOf[$user->id] ?? null,
                'conflict_club' => $conflicts[$user->id] ?? null,
                'tests' => $testsOf[$user->id] ?? [],
                'officiating_here' => $atThisEvent->has($user->id),
                'warnings' => $clashes[$user->id] ?? [],
            ])
            ->values();
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['errors' => ['user_id' => [$message]]], 422);
    }
}
