<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\RsvpStatus;
use App\Notifications\GameNightChanged;

class NotifyGameNightChanges
{
    /** @param list<GameNight> $events */
    public function send(array $events, bool $canceled): void
    {
        $recipients = [];
        $changes = [];
        foreach ($events as $event) {
            $event->load(['group.memberships', 'invitations.user']);
            $eligibleIds = $event->group->memberships->whereNotNull('accepted_at')->pluck('user_id')->push($event->group->owner_id)->all();
            foreach ($event->invitations as $invitation) {
                $user = $invitation->user;
                if ($user->id === $event->host_id || ! $user->email_game_night_updates || $invitation->status === RsvpStatus::Revoked || ! in_array($user->id, $eligibleIds, true)) {
                    continue;
                }
                $recipients[$user->id] = $user;
                $changes[$user->id][$event->id] = $event->calendar_sequence;
            }
        }
        foreach ($recipients as $user) {
            $user->notify(new GameNightChanged($changes[$user->id], $canceled));
        }
    }
}
