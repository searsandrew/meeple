<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** @phpstan-type DashboardData array{next: GameNight|null, upcoming: Collection<int, GameNight>, invitations: Collection<int, GameNight>, invitationCount: int, groupInvitations: Collection<int, GroupMembership>, groupInvitationCount: int, friendRequestCount: int, groups: Collection<int, Group>, summaries: array<int, array{availableSeats: int, availability: string, rsvp: string}>} */
class GameNightDashboard
{
    public function __construct(private BrowseGameNights $browse) {}

    /** @return DashboardData */
    public function read(User $user): array
    {
        $events = $this->browse->query($user, '')->whereNull('canceled_at');
        $next = (clone $events)->where('ends_at', '>', now())->where(function (Builder $query) use ($user): void {
            $query->where('host_id', $user->id)->orWhereHas('invitations', fn (Builder $query) => $query->whereBelongsTo($user)->where('status', RsvpStatus::Going));
        })->orderBy('starts_at')->orderBy('id')->first();
        $upcoming = (clone $events)->where('starts_at', '>', now())->when($next !== null, fn (Builder $query) => $query->whereKeyNot($next->id))
            ->orderBy('starts_at')->orderBy('id')->limit(6)->get();
        $pending = (clone $events)->where('starts_at', '>', now())->where('host_id', '!=', $user->id)->whereHas('invitations', function (Builder $query) use ($user): void {
            $query->whereBelongsTo($user)->where(fn (Builder $query) => $query->where('status', RsvpStatus::Invited)
                ->orWhere(fn (Builder $query) => $query->where('status', RsvpStatus::Offered)->where('offer_expires_at', '>', now())));
        });
        $invitationCount = (clone $pending)->count();
        $invitations = $pending->orderBy('starts_at')->orderBy('id')->limit(4)->get();
        $groupInvites = $user->groupMemberships()->whereNull('accepted_at');
        $groupInvitationCount = (clone $groupInvites)->count();
        $groupInvitations = $groupInvites->with('group.owner:id,name,player_code,avatar_revision')->latest('id')->limit(3)->get();
        $groups = Group::query()->where(fn (Builder $query) => $query->where('owner_id', $user->id)
            ->orWhereHas('memberships', fn (Builder $query) => $query->whereBelongsTo($user)->whereNotNull('accepted_at')))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'public_code']);
        $summaries = [];
        foreach ($upcoming->concat($invitations)->when($next !== null, fn ($events) => $events->push($next))->unique('id') as $event) {
            $summaries[$event->id] = $this->browse->summary($event, $user);
        }

        return [
            'next' => $next, 'upcoming' => $upcoming, 'invitations' => $invitations, 'invitationCount' => $invitationCount,
            'groupInvitations' => $groupInvitations, 'groupInvitationCount' => $groupInvitationCount, 'groups' => $groups,
            'friendRequestCount' => $user->friendships()->whereNull('accepted_at')->where('requested_by', '!=', $user->id)->count(),
            'summaries' => $summaries,
        ];
    }
}
