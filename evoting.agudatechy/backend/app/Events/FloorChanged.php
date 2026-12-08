<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * "The meeting changed" signal for a floor election: a round opened, closed or was
 * declared, nominees changed, the meeting ended. Carries no ballot content: phones
 * and screens fetch the state again. Not sent per vote (that would flood every phone);
 * votes reach the organiser through VoteCast on the private channel.
 */
class FloorChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $eventId) {}

    public function broadcastOn(): array
    {
        return [
            new Channel('evoting.floor.' . $this->eventId),
            new PrivateChannel('evoting.admin.event.' . $this->eventId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'floor.changed';
    }

    public function broadcastWith(): array
    {
        return ['event_id' => $this->eventId];
    }
}
