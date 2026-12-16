<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\RsvpStatus;
use App\Notifications\GameNightReminderDue;
use Illuminate\Support\Facades\DB;

class SendGameNightReminders
{
    public function send(GameNight $gameNight): void
    {
        DB::transaction(function () use ($gameNight): void {
            $event = GameNight::query()->with(['host', 'group.memberships', 'invitations.user'])->lockForUpdate()->find($gameNight->id);
            if ($event === null || $event->canceled_at !== null || $event->starts_at->lte(now()) || $event->starts_at->gt(now()->addHours(24))) {
                return;
            }
            $eligibleIds = $event->group->memberships->whereNotNull('accepted_at')->pluck('user_id')->push($event->group->owner_id)->all();
            $guests = $event->invitations->where('status', RsvpStatus::Going)->pluck('user')->push($event->host)->unique('id');
            foreach ($guests as $user) {
                if (! $user->email_game_night_reminders || ! in_array($user->id, $eligibleIds, true)) {
                    continue;
                }
                $reminder = $event->reminders()->firstOrCreate(['user_id' => $user->id, 'starts_at' => $event->starts_at]);
                if ($reminder->wasRecentlyCreated) {
                    $user->notify(new GameNightReminderDue($reminder->id));
                }
            }
        }, 5);
    }
}
