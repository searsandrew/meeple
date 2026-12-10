<?php

namespace App\Http\Controllers;

use App\Actions\BuildGameNightCalendar;
use App\Models\GameNight;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class GameNightCalendarController extends Controller
{
    public function __invoke(GameNight $gameNight, BuildGameNightCalendar $calendar): Response
    {
        Gate::authorize('view', $gameNight);

        return response($calendar->build([$gameNight]), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="game-night-'.$gameNight->id.'.ics"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
