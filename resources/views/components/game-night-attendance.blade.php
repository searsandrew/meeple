<?php

use App\Actions\GameNightAttendance;
use App\Actions\InviteToGameNight;
use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\RsvpStatus;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public int $gameNightId;
    #[Locked]
    public string $panel = 'all';
    public string $inviteRecipient = 'group';
    public string $inviteScope = 'single';
    #[Locked]
    public string $inviteFeedback = '';

    public function mount(GameNight $gameNight, GameNightAttendance $attendance, string $panel = 'all'): void
    {
        $this->authorize('view', $gameNight);
        abort_unless(in_array($panel, ['all', 'rsvp', 'manage'], true), 404);
        if ($panel === 'manage') {
            $this->authorize('update', $gameNight);
        }
        $this->panel = $panel;
        $this->gameNightId = $gameNight->id;
        if ($panel !== 'manage') {
            $attendance->reconcile($gameNight);
        }
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $gameNight = GameNight::query()->with(['host', 'group.owner', 'group.memberships.user', 'invitations.user'])->findOrFail($this->gameNightId);
        $this->authorize('view', $gameNight);

        return $gameNight;
    }

    #[Computed]
    public function invitation(): ?GameNightInvitation
    {
        return $this->gameNight->invitations->firstWhere('user_id', Auth::id());
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function recipients(): Collection
    {
        $group = $this->gameNight->group;

        return new Collection($group->memberships->whereNotNull('accepted_at')->pluck('user')
            ->push($group->owner)->unique('id')->reject(fn (User $user): bool => $user->id === $this->gameNight->host_id)->values()->all());
    }

    #[Computed]
    public function availableSeats(): int
    {
        return max(0, $this->gameNight->capacity - 1 - $this->gameNight->invitations->whereIn('status', [RsvpStatus::Going, RsvpStatus::Offered])->count());
    }

    #[Computed]
    public function waitlistPosition(): int
    {
        $ids = $this->gameNight->invitations->where('status', RsvpStatus::Waitlisted)
            ->sortBy([['queue_position', 'asc'], ['id', 'asc']])->pluck('user_id')->values();
        $position = $ids->search(Auth::id(), strict: true);

        return $position === false ? 0 : $position + 1;
    }

    public function refreshAttendance(GameNightAttendance $attendance): void
    {
        $attendance->reconcile($this->gameNight);
        $this->clearAttendance();
        $this->dispatch('game-night-attendance-updated');
    }

    #[On('game-night-attendance-updated')]
    public function attendanceUpdated(): void
    {
        $this->clearAttendance();
    }

    #[On('game-night-updated')]
    public function eventUpdated(GameNightAttendance $attendance): void
    {
        $this->refreshAttendance($attendance);
    }

    public function invite(InviteToGameNight $invitations): void
    {
        $this->inviteFeedback = '';
        $this->resetValidation(['inviteRecipient', 'inviteScope']);
        $count = $invitations->send($this->gameNight, Auth::user(), $this->inviteRecipient, $this->inviteScope);
        $this->clearAttendance();
        $this->dispatch('game-night-attendance-updated');
        $this->inviteFeedback = $count === 0 ? __('No new invitations were created. Everyone selected already has an invitation or RSVP, so no duplicate emails were queued.') : trans_choice(':count date invitation created. Email notifications are queued.|:count date invitations created. Email notifications are queued.', $count);
        Flux::toast(variant: 'success', text: $this->inviteFeedback);
    }

    public function respond(string $response, GameNightAttendance $attendance): void
    {
        $status = $attendance->respond($this->gameNight, Auth::user(), $response);
        $this->clearAttendance();
        $this->dispatch('game-night-attendance-updated');
        Flux::toast(text: $status === RsvpStatus::Expired ? __('This offer has expired. You can join the waitlist again.') : $status->label());
    }

    public function revoke(int $invitationId, GameNightAttendance $attendance): void
    {
        $attendance->revoke($this->gameNight, Auth::user(), $invitationId);
        $this->clearAttendance();
        $this->dispatch('game-night-attendance-updated');
        Flux::toast(text: __('Invitation revoked.'));
    }

    private function clearAttendance(): void
    {
        unset($this->gameNight, $this->invitation, $this->availableSeats, $this->waitlistPosition, $this->recipients);
    }
}; ?>

<div @if ($panel !== 'manage') wire:poll.30s="refreshAttendance" @endif class="space-y-5">
    @if ($panel !== 'manage')
        <flux:card class="space-y-4 border-t-4 p-4! sm:p-6! {{ $this->gameNight->canceled_at || $this->gameNight->starts_at->lte(now()) ? 'border-t-zinc-400' : ($this->invitation?->status === RsvpStatus::Waitlisted ? 'border-t-amber-400' : 'border-t-emerald-500') }}">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <flux:text class="text-xs! font-semibold! uppercase tracking-widest">{{ __('Your spot at the table') }}</flux:text>
                    <flux:heading size="lg" level="2" class="mt-2" aria-live="polite">
                        @if ($this->gameNight->canceled_at){{ __('This night is canceled') }}
                        @elseif ($this->gameNight->host_id === auth()->id()){{ __('You’re hosting') }}
                        @elseif ($this->invitation && $this->invitation?->status !== RsvpStatus::Revoked){{ __('Your RSVP: :status', ['status' => $this->invitation?->status->label()]) }}
                        @else{{ __('Come play?') }}@endif
                    </flux:heading>
                </div>
                @if (! $this->gameNight->canceled_at && $this->gameNight->starts_at->isFuture())<flux:badge :color="$this->availableSeats > 0 ? 'green' : 'amber'" size="sm">{{ $this->availableSeats > 0 ? trans_choice(':count seat open|:count seats open', $this->availableSeats) : __('Full') }}</flux:badge>@endif
            </div>
            @if ($this->gameNight->canceled_at || $this->gameNight->starts_at->lte(now()))
                <flux:text>{{ __('RSVPs are closed for this game night.') }}</flux:text>
                @if (! $this->gameNight->canceled_at)<flux:text>{{ __('Enjoy the games. Scores and results are available below.') }}</flux:text>@endif
            @elseif ($this->gameNight->host_id === auth()->id())
                <flux:text>{{ __('You are hosting. Your seat is already reserved.') }}</flux:text>
                <flux:text>{{ __('Use Host controls to invite your group and manage this date.') }}</flux:text>
                @if ($panel === 'rsvp')<flux:button href="#host-controls" class="w-full">{{ __('Manage this night') }}</flux:button>@endif
            @elseif (($this->invitation && $this->invitation?->status !== RsvpStatus::Revoked) || ($this->gameNight->open_to_group && $this->invitation === null))
                <div class="space-y-4">
                    @if ($this->invitation === null)<flux:text>{{ __('This night is open to your group. You can RSVP without a separate invitation.') }}</flux:text>@endif
                    @if ($this->invitation?->status === RsvpStatus::Offered)
                        <flux:callout color="green"><flux:callout.heading>{{ __('A seat is being held for you') }}</flux:callout.heading><flux:callout.text>{{ __('Accept by :deadline or it passes to the next person.', ['deadline' => $this->invitation->offer_expires_at?->setTimezone($this->gameNight->timezone)->format('M j · g:i A T').' '.$this->gameNight->timezone]) }}</flux:callout.text></flux:callout>
                        <flux:button variant="primary" class="w-full" wire:click="respond('accept')">{{ __('Accept seat') }}</flux:button>
                        <flux:button variant="ghost" class="w-full" wire:click="respond('decline')">{{ __('Decline seat') }}</flux:button>
                    @elseif ($this->invitation?->status === RsvpStatus::Going)
                        <flux:text>{{ __('Your seat is reserved. See you at the table!') }}</flux:text>
                        <flux:button variant="ghost" class="w-full" wire:click="respond('decline')" wire:confirm="{{ __('Release your seat? It may be offered to someone on the waitlist.') }}">{{ __('I can no longer attend') }}</flux:button>
                    @elseif ($this->invitation?->status === RsvpStatus::Waitlisted)
                        <div class="rounded-xl bg-amber-50 p-4 dark:bg-amber-950/40"><flux:heading>{{ __('Waitlist #:position', ['position' => $this->waitlistPosition]) }}</flux:heading><flux:text class="mt-1">{{ __('You are number :position on the waitlist. We will email you when a seat is offered.', ['position' => $this->waitlistPosition]) }}</flux:text></div>
                        <flux:button variant="ghost" class="w-full" wire:click="respond('decline')">{{ __('Leave waitlist') }}</flux:button>
                    @else
                        <flux:text>{{ $this->availableSeats > 0 ? __('There’s room for you. Reserve a seat to join this game night.') : __('The table is full. Join the waitlist and we’ll email you if a seat opens.') }}</flux:text>
                        <flux:button variant="primary" class="w-full" wire:click="respond('attend')">{{ $this->availableSeats > 0 ? __('Reserve my seat') : __('Join waitlist') }}</flux:button>
                        @if ($this->invitation?->status !== RsvpStatus::Declined)<flux:button variant="ghost" class="w-full" wire:click="respond('decline')">{{ __('Not going') }}</flux:button>@endif
                    @endif
                    <flux:text size="sm">{{ __('Seats are first come, first served. Waitlist offers last up to 24 hours and never beyond the event start.') }}</flux:text>
                </div>
            @else
                <flux:text>{{ $this->invitation?->status === RsvpStatus::Revoked ? __('Your invitation was revoked. Contact the host if you’d like to join again.') : __('Ask the host for an invitation before signing up for this date.') }}</flux:text>
            @endif
            <flux:error name="rsvp" />
            <flux:separator />
            <div class="grid grid-cols-3 gap-3 text-center">
                <div><p class="text-xl font-semibold text-zinc-900 dark:text-white">{{ 1 + $this->gameNight->invitations->where('status', RsvpStatus::Going)->count() }}</p><flux:text size="sm">{{ __('Going') }}</flux:text></div>
                <div><p class="text-xl font-semibold text-zinc-900 dark:text-white">{{ $this->gameNight->invitations->where('status', RsvpStatus::Offered)->count() }}</p><flux:text size="sm">{{ __('Held') }}</flux:text></div>
                <div><p class="text-xl font-semibold text-zinc-900 dark:text-white">{{ $this->gameNight->invitations->where('status', RsvpStatus::Waitlisted)->count() }}</p><flux:text size="sm">{{ __('Waiting') }}</flux:text></div>
            </div>
            <flux:text size="sm">{{ __(':total seats total. Going includes the host; held seats are waiting for an offer response.', ['total' => $this->gameNight->capacity]) }}</flux:text>
        </flux:card>
        <flux:card>
            <flux:accordion><flux:accordion.item :heading="__('Who is coming?')" expanded>
                <div class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2"><div class="flex min-w-0 items-center gap-2"><x-player-avatar :user="$this->gameNight->host" size="sm" /><flux:text class="break-words">{{ $this->gameNight->host->name }}</flux:text></div><flux:badge size="sm" color="violet">{{ __('Host') }}</flux:badge></div>
                    @foreach ($this->gameNight->invitations->sortBy([['queue_position', 'asc'], ['id', 'asc']]) as $guest)
                        @if (in_array($guest->status, [RsvpStatus::Going, RsvpStatus::Offered, RsvpStatus::Waitlisted]) || ($panel === 'all' && $this->gameNight->host_id === auth()->id() && $guest->status !== RsvpStatus::Revoked))
                            <div wire:key="guest-{{ $guest->id }}" class="flex flex-wrap items-center justify-between gap-2"><div class="flex min-w-0 items-center gap-2"><x-player-avatar :user="$guest->user" size="sm" /><flux:text class="break-words">{{ $guest->user->name }}</flux:text></div><flux:badge size="sm">{{ $guest->status->label() }}</flux:badge></div>
                        @endif
                    @endforeach
                </div>
            </flux:accordion.item></flux:accordion>
        </flux:card>
    @endif
    @if ($panel !== 'rsvp')
        @can('update', $this->gameNight)
            <div class="space-y-6">
                <div class="space-y-4">
                    <flux:heading size="lg" level="3">{{ __('Invite your group') }}</flux:heading>
                    <flux:text>{{ $this->gameNight->open_to_group ? __('Accepted group members can already RSVP. Send invitations if you also want to notify them by email.') : __('Invite accepted members. A series invitation lets each person pick their own dates.') }}</flux:text>
                    <form wire:submit="invite" class="space-y-4">
                        @if ($inviteFeedback !== '')<flux:callout variant="success" role="status"><flux:callout.text>{{ $inviteFeedback }}</flux:callout.text></flux:callout>@endif
                        <flux:select wire:model="inviteRecipient" :label="__('Invite')"><flux:select.option value="group">{{ __('Everyone in the group') }}</flux:select.option>@foreach ($this->recipients as $recipient)<flux:select.option :value="(string) $recipient->id" wire:key="invite-person-{{ $recipient->id }}">{{ $recipient->name }}</flux:select.option>@endforeach</flux:select>
                        @if ($this->gameNight->series_id)<flux:select wire:model="inviteScope" :label="__('Dates to invite')"><flux:select.option value="single">{{ __('Only this date') }}</flux:select.option><flux:select.option value="series">{{ __('All upcoming dates in this series') }}</flux:select.option></flux:select>@endif
                        <flux:error name="inviteScope" />
                        <flux:button type="submit" variant="primary" :disabled="$this->recipients->isEmpty()">{{ __('Send invitations') }}</flux:button>
                        <flux:text wire:loading wire:target="invite" role="status">{{ __('Creating invitations and queuing emails…') }}</flux:text>
                        <flux:text size="sm">{{ $this->recipients->isEmpty() ? __('Add members from your group page before sending invitations.') : __('People already invited will not receive duplicate invitations.') }}</flux:text>
                    </form>
                </div>
                @if ($this->gameNight->invitations->where('status', '!=', RsvpStatus::Revoked)->isNotEmpty())
                    <flux:separator />
                    <div class="space-y-4">
                        <flux:heading level="3">{{ __('Manage invitations') }}</flux:heading>
                        @foreach ($this->gameNight->invitations as $guest)
                            @if ($guest->status !== RsvpStatus::Revoked)
                                <div wire:key="manage-guest-{{ $guest->id }}" class="flex flex-wrap items-center justify-between gap-3"><div class="min-w-0"><div class="flex min-w-0 items-center gap-2"><x-player-avatar :user="$guest->user" size="sm" /><flux:text class="break-words">{{ $guest->user->name }}</flux:text></div><flux:badge size="sm">{{ $guest->status->label() }}</flux:badge></div><flux:button size="sm" variant="ghost" wire:click="revoke({{ $guest->id }})" wire:confirm="{{ __('Revoke this invitation and release any held seat?') }}" :aria-label="__('Revoke invitation for :name', ['name' => $guest->user->name])">{{ __('Revoke') }}</flux:button></div>
                            @endif
                        @endforeach
                    </div>
                @endif
            </div>
        @endcan
    @endif
</div>
