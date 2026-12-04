<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A game's live state, sent straight to Reverb (no queue) whenever its clock or score changes. */
class GameUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    /**
     * @param  array{game_id: int, started: bool, finished: bool, clock: array{elapsed: int, running: bool}, team_a_score: int, team_b_score: int, flag_catch_team_id: int|null}  $game
     */
    public function __construct(
        public int $tournamentId,
        public array $game,
    ) {}

    public function broadcastOn(): Channel
    {
        // Public: clocks and scores are shown to everyone, signed in or not.
        return new Channel("tournaments.{$this->tournamentId}");
    }

    /**
     * @return array{game_id: int, started: bool, finished: bool, clock: array{elapsed: int, running: bool}, team_a_score: int, team_b_score: int, flag_catch_team_id: int|null}
     */
    public function broadcastWith(): array
    {
        return $this->game;
    }
}
