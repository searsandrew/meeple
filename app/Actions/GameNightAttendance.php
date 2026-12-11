<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\Group;
use App\Models\RsvpStatus;
use App\Models\User;
use App\Notifications\WaitlistSeatOffered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GameNightAttendance
{
    public function __construct(private NotifyGameNightChanges $notifications) {}

    public function respond(GameNight $gameNight, User $user, string $response): RsvpStatus
    {
        if (! in_array($response, ['attend', 'decline', 'accept'], true)) {
            throw ValidationException::withMessages(['rsvp' => __('Choose a valid RSVP response.')]);
        }

        return DB::transaction(function () use ($gameNight, $user, $response): RsvpStatus {
            $gameNight = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize('respond', $gameNight);
            $this->maintain($gameNight);
            $invitation = $response === 'accept'
                ? $gameNight->invitations()->whereBelongsTo($user)->firstOrFail()
                : $gameNight->invitations()->firstOrCreate(['user_id' => $user->id]);

            if ($response === 'accept') {
                if ($invitation->status === RsvpStatus::Offered) {
                    $invitation->update(['status' => RsvpStatus::Going, 'offer_expires_at' => null, 'offer_token' => null]);
                }

                return $invitation->status;
            }

            if ($response === 'decline') {
                $invitation->update([
                    'status' => RsvpStatus::Declined, 'waitlisted_at' => null, 'queue_position' => null,
                    'offer_expires_at' => null, 'offer_token' => null,
                ]);
                $this->maintain($gameNight);

                return RsvpStatus::Declined;
            }

            if (in_array($invitation->status, [RsvpStatus::Going, RsvpStatus::Waitlisted, RsvpStatus::Offered], true)) {
                return $invitation->status;
            }

            $status = $gameNight->reservedSeats() < $gameNight->capacity ? RsvpStatus::Going : RsvpStatus::Waitlisted;
            $invitation->update([
                'status' => $status,
                'waitlisted_at' => $status === RsvpStatus::Waitlisted ? now() : null,
                'queue_position' => $status === RsvpStatus::Waitlisted ? 1 + ($gameNight->invitations()->max('queue_position') ?? 0) : null,
                'offer_expires_at' => null, 'offer_token' => null,
            ]);

            return $status;
        }, 5);
    }

    public function revoke(GameNight $gameNight, User $host, int $invitationId): void
    {
        DB::transaction(function () use ($gameNight, $host, $invitationId): void {
            $gameNight = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($host)->authorize('update', $gameNight);
            $gameNight->invitations()->findOrFail($invitationId)->update([
                'status' => RsvpStatus::Revoked, 'waitlisted_at' => null, 'queue_position' => null,
                'offer_expires_at' => null, 'offer_token' => null,
            ]);
            $this->maintain($gameNight);
        }, 5);
    }

    public function reconcile(GameNight $gameNight, bool $offerSeats = true): void
    {
        DB::transaction(function () use ($gameNight, $offerSeats): void {
            $gameNight = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            $this->maintain($gameNight, $offerSeats);
        }, 5);
    }

    public function reconcileMember(Group $group, User $user): void
    {
        DB::transaction(function () use ($group, $user): void {
            $group = Group::query()->lockForUpdate()->findOrFail($group->id);
            $departed = $group->owner_id !== $user->id && ! $group->memberships()->whereBelongsTo($user)->whereNotNull('accepted_at')->exists();
            $events = GameNight::query()->whereBelongsTo($group)->where('starts_at', '>', now())
                ->where(function ($query) use ($user, $departed): void {
                    $query->whereHas('invitations', fn ($query) => $query->whereBelongsTo($user));
                    if ($departed) {
                        $query->orWhere('host_id', $user->id);
                    }
                })->orderBy('id')->lockForUpdate()->get();
            $canceled = [];
            foreach ($events as $event) {
                if ($departed && $event->host_id === $user->id && $event->canceled_at === null) {
                    $event->canceled_at = now();
                    $event->is_exception = $event->series_id !== null;
                    $event->calendar_sequence++;
                    $event->save();
                    $canceled[] = $event;
                }
                $this->maintain($event);
            }
            $this->notifications->send($canceled, canceled: true);
        }, 5);
    }

    public function checkCapacity(GameNight $gameNight, int $capacity): void
    {
        $this->reconcile($gameNight, offerSeats: false);
        if ($capacity < $gameNight->reservedSeats()) {
            throw ValidationException::withMessages(['form.capacity' => __('Total seats cannot be lower than the host, confirmed guests, and outstanding seat offers.')]);
        }
    }

    /** The caller must hold the game night row lock for the whole transition. */
    private function maintain(GameNight $gameNight, bool $offerSeats = true): void
    {
        $gameNight->load('group.memberships');
        $eligibleIds = $gameNight->group->memberships->whereNotNull('accepted_at')->pluck('user_id')
            ->push($gameNight->group->owner_id)->all();
        $invitations = $gameNight->invitations()->with('user')->get();
        foreach ($invitations as $invitation) {
            if (! in_array($invitation->user_id, $eligibleIds, true) || $invitation->user_id === $gameNight->host_id) {
                $invitation->update(['status' => RsvpStatus::Revoked, 'waitlisted_at' => null, 'queue_position' => null, 'offer_expires_at' => null, 'offer_token' => null]);
            } elseif ($invitation->status === RsvpStatus::Offered) {
                if ($gameNight->canceled_at !== null || $gameNight->starts_at->lte(now()) || $invitation->offer_expires_at === null || $invitation->offer_expires_at->lte(now())) {
                    $invitation->update(['status' => RsvpStatus::Expired, 'offer_expires_at' => null, 'offer_token' => null]);
                } elseif ($invitation->offer_expires_at->gt($gameNight->starts_at)) {
                    $invitation->update(['offer_expires_at' => $gameNight->starts_at]);
                }
            }
        }

        if ($gameNight->canceled_at === null && $gameNight->starts_at->isFuture()) {
            $goingIds = $gameNight->invitations()->where('status', RsvpStatus::Going)->pluck('user_id')->push($gameNight->host_id);
            $gameNight->foodItems()->whereNotNull('claimed_by_id')->whereNotIn('claimed_by_id', $goingIds)->update(['claimed_by_id' => null]);
        }

        if (! $offerSeats || $gameNight->canceled_at !== null || $gameNight->starts_at->lte(now())) {
            return;
        }

        $available = max(0, $gameNight->capacity - $gameNight->reservedSeats());
        $waiting = $gameNight->invitations()->with('user')->where('status', RsvpStatus::Waitlisted)
            ->orderBy('queue_position')->orderBy('id')->limit($available)->get();
        foreach ($waiting as $invitation) {
            $expires = now()->addHours(config('game_nights.waitlist_offer_hours'));
            $token = Str::uuid()->toString();
            $invitation->update([
                'status' => RsvpStatus::Offered,
                'offer_expires_at' => $expires->min($gameNight->starts_at),
                'offer_token' => $token,
            ]);
            $invitation->user->notify(new WaitlistSeatOffered($invitation->id, $token));
        }
    }
}
