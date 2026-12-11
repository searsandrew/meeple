<?php

use App\Actions\GameNightAttendance;
use App\Actions\SendGameNightReminders;
use App\Models\GameNight;
use App\Models\RsvpStatus;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('game-nights:process-waitlists', function (GameNightAttendance $attendance): void {
    GameNight::query()->where(function ($query): void {
        $query->whereHas('invitations', fn ($query) => $query->where('status', RsvpStatus::Offered))
            ->orWhere(fn ($query) => $query->where('ends_at', '>', now())
                ->whereHas('invitations', fn ($query) => $query->whereIn('status', [RsvpStatus::Going, RsvpStatus::Waitlisted])));
    })->eachById(fn (GameNight $gameNight) => $attendance->reconcile($gameNight));
})->purpose('Expire seat offers and offer open seats to the next eligible guests');

Schedule::command('game-nights:process-waitlists')->everyMinute()->withoutOverlapping();

Artisan::command('game-nights:send-reminders', function (SendGameNightReminders $reminders): void {
    GameNight::query()->whereNull('canceled_at')->where('starts_at', '>', now())->where('starts_at', '<=', now()->addHours(24))
        ->eachById(fn (GameNight $gameNight) => $reminders->send($gameNight));
})->purpose('Queue 24-hour reminders for hosts and confirmed attendees');

Schedule::command('game-nights:send-reminders')->everyMinute()->withoutOverlapping();
