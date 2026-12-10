<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\GameNightSeries;
use App\Models\RsvpStatus;
use App\Models\User;
use App\Notifications\GameNightInvited;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class InviteToGameNight
{
    public function send(GameNight $gameNight, User $host, string $recipient, string $scope): int
    {
        return DB::transaction(function () use ($gameNight, $host, $recipient, $scope): int {
            if ($gameNight->series_id !== null) {
                GameNightSeries::query()->whereKey($gameNight->series_id)->lockForUpdate()->firstOrFail();
            }
            $gameNight = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($host)->authorize('update', $gameNight);
            if (! in_array($scope, ['single', 'series'], true) || ($scope === 'series' && $gameNight->series_id === null)) {
                throw ValidationException::withMessages(['inviteScope' => __('Choose a valid invitation scope.')]);
            }

            $key = 'game-night-invitations:'.$host->id;
            if (RateLimiter::tooManyAttempts($key, 10)) {
                throw ValidationException::withMessages(['inviteRecipient' => __('Please wait a minute before sending more invitations.')]);
            }

            $group = $gameNight->group;
            $ids = $group->memberships()->whereNotNull('accepted_at')->pluck('user_id')->push($group->owner_id)->unique();
            if ($recipient !== 'group' && (! ctype_digit($recipient) || ! $ids->containsStrict((int) $recipient))) {
                throw ValidationException::withMessages(['inviteRecipient' => __('Choose an accepted member of this group.')]);
            }
            $recipients = User::query()->whereIn('id', $ids)->whereKeyNot($gameNight->host_id)
                ->when($recipient !== 'group', fn ($query) => $query->whereKey((int) $recipient))->get();
            if ($recipients->isEmpty()) {
                throw ValidationException::withMessages(['inviteRecipient' => __('There are no other accepted group members to invite.')]);
            }
            RateLimiter::hit($key, 60);

            $events = $scope === 'single' ? collect([$gameNight]) : GameNight::query()->where('series_id', $gameNight->series_id)
                ->whereNull('canceled_at')->where('starts_at', '>', now())->orderBy('id')->lockForUpdate()->get();
            $sent = 0;
            foreach ($recipients as $user) {
                $invitationIds = [];
                foreach ($events as $event) {
                    $invitation = $event->invitations()->firstOrCreate(['user_id' => $user->id]);
                    if ($invitation->wasRecentlyCreated || $invitation->status === RsvpStatus::Revoked) {
                        $invitation->update(['status' => RsvpStatus::Invited]);
                        $invitationIds[] = $invitation->id;
                        $sent++;
                    }
                }
                if ($invitationIds !== []) {
                    $user->notify(new GameNightInvited($invitationIds));
                }
            }

            return $sent;
        }, 5);
    }
}
