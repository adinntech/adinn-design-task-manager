<?php

namespace App\Events\Operations;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * "Something the calendar shows has changed" - sent over Reverb to every open calendar (Operations,
 * Printing Manager, Printing Operator, Operations Head), which then reloads its own data. It carries no data
 * (the page fetches what its user may see), so nothing private is on the socket.
 */
class OperationsCalendarChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function broadcastOn(): array
    {
        return [new PrivateChannel('operations-calendar')];
    }

    public function broadcastAs(): string
    {
        return 'changed';
    }
}
