<?php

namespace App\Http\Middleware;

use App\Domain\Access;
use App\Domain\CoachingScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** No new booking may fall on a trainer's leave day. Invalid input is left to the controller's validation. */
class RejectLeaveBookings
{
    public function handle(Request $request, Closure $next)
    {
        $id = $request->input('relationship_id');
        $startsAt = $request->input('starts_at');
        if ($request->user() && is_string($id) && is_string($startsAt) && strtotime($startsAt) !== false) {
            $rel = Access::relationship($request->user(), $id, true);
            $start = Carbon::parse($startsAt)->utc();
            $end = $start->copy()->addMinutes(max(1, (int) $request->input('minutes', 1)));
            abort_if(CoachingScope::onLeave($rel->trainer, $start, $end), 422, 'The trainer is on leave on that date.');
        }

        return $next($request);
    }
}
