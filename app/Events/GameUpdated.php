<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A game's live state, sent straight to Reverb (no queue) whenever its clock or score changes. */
class GameUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array{game_id: int, started: bool, finished: bool, clock: array{elapsed: int, running: bool}, team_a_score: int, team_b_score: int, flag_catch_team_id: int|null}  $game
     */
    public function __construct(
        public int $eventId,
        public array $game,
    ) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        // Public: clocks and scores are shown to everyone, signed in or not.
        // "board" carries every event's games, for the home board that mixes events.
        return [new Channel("events.{$this->eventId}"), new Channel('board')];
    }

    /**
     * @return array{game_id: int, started: bool, finished: bool, clock: array{elapsed: int, running: bool}, team_a_score: int, team_b_score: int, flag_catch_team_id: int|null}
     */
    public function broadcastWith(): array
    {
        return $this->game;
    }
}
