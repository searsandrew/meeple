<?php

use App\Actions\GameNightAttendance;
use App\Models\GameNight;
use App\Models\RsvpStatus;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('game-nights:process-waitlists', function (GameNightAttendance $attendance): void {
    GameNight::query()->whereHas('invitations', fn ($query) => $query->whereIn('status', [RsvpStatus::Going, RsvpStatus::Waitlisted, RsvpStatus::Offered]))
        ->where('ends_at', '>', now())->eachById(fn (GameNight $gameNight) => $attendance->reconcile($gameNight));
})->purpose('Expire seat offers and offer open seats to the next eligible guests');

Schedule::command('game-nights:process-waitlists')->everyMinute()->withoutOverlapping();
