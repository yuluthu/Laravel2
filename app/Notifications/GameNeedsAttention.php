<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/** Tells an admin that a game has been flagged, and why. */
class GameNeedsAttention extends Notification
{
    public function __construct(
        private int $eventId,
        private int $gameId,
        private string $title,
        private string $text,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        // Saved first, so a down websocket server only costs the live update.
        return ['database', 'broadcast'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'game_id' => $this->gameId,
            'title' => $this->title,
            'text' => $this->text,
            'url' => "/events/{$this->eventId}/games/{$this->gameId}",
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        // Straight away, not through the queue, like GameUpdated.
        return (new BroadcastMessage([]))->onConnection('sync');
    }
}
