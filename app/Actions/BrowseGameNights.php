<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class BrowseGameNights
{
    /** @return Builder<GameNight> */
    public function query(User $user, string $groupFilter): Builder
    {
        return GameNight::query()->visibleTo($user)
            ->when($groupFilter !== '', fn (Builder $query) => $query->where('group_id', $groupFilter))
            ->with(['host:id,name,player_code,avatar_revision', 'group:id,name,public_code', 'invitations' => fn ($query) => $query->where('user_id', $user->id)])
            ->withCount(['invitations as reserved_guests_count' => fn ($query) => $query->whereIn('status', [RsvpStatus::Going, RsvpStatus::Offered])]);
    }

    /** @return array{availableSeats: int, availability: string, rsvp: string} */
    public function summary(GameNight $night, User $user): array
    {
        $available = max(0, $night->capacity - 1 - (int) $night->getAttribute('reserved_guests_count'));
        $invitation = $night->invitations->firstWhere('user_id', $user->id);
        $status = $invitation?->status;
        if ($status === RsvpStatus::Offered && ($night->canceled_at !== null || $invitation->offer_expires_at === null || $invitation->offer_expires_at->lte(now()) || $night->starts_at->lte(now()))) {
            $status = RsvpStatus::Expired;
        }
        $availability = match (true) {
            $night->canceled_at !== null => __('Canceled'),
            $night->ends_at->lte(now()) => __('Ended'),
            $night->starts_at->lte(now()) => __('Started'),
            $available === 0 => __('Full'),
            default => trans_choice(':count seat available|:count seats available', $available),
        };

        return [
            'availableSeats' => $available,
            'availability' => $availability,
            'rsvp' => $night->host_id === $user->id ? __('Hosting') : ($status?->label() ?? ($night->open_to_group && $night->canceled_at === null && $night->starts_at->isFuture() ? __('Can RSVP') : __('Not invited'))),
        ];
    }
}
