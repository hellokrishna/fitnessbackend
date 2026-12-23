<?php

namespace App\Listeners;

use App\Http\Middleware\RejectLeaveBookings;
use Illuminate\Routing\Events\RouteMatched;

/** Auto-discovered. Adds the leave check to the existing booking endpoint. */
class GuardLeaveBookings
{
    public function handle(RouteMatched $event): void
    {
        if ($event->route->uri() === 'api/v1/appointments' && in_array('POST', $event->route->methods(), true)) {
            $event->route->middleware(RejectLeaveBookings::class);
        }
    }
}
