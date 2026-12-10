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
    public string $inviteRecipient = 'group';
    public string $inviteScope = 'single';

    public function mount(GameNight $gameNight, GameNightAttendance $attendance): void
    {
        $this->authorize('view', $gameNight);
        $this->gameNightId = $gameNight->id;
        $attendance->reconcile($gameNight);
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
    }

    #[On('game-night-updated')]
    public function eventUpdated(GameNightAttendance $attendance): void
    {
        $this->refreshAttendance($attendance);
    }

    public function invite(InviteToGameNight $invitations): void
    {
        $count = $invitations->send($this->gameNight, Auth::user(), $this->inviteRecipient, $this->inviteScope);
        $this->clearAttendance();
        Flux::toast(variant: 'success', text: $count === 0 ? __('Everyone selected is already invited.') : trans_choice(':count invitation sent.|:count invitations sent.', $count));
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

<div wire:poll.30s="refreshAttendance" class="space-y-6">
    <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
        <flux:card class="space-y-5 lg:col-span-2">
            <div class="space-y-2">
                <flux:heading size="lg" level="2">{{ __('Who is coming?') }}</flux:heading>
                <flux:text>{{ __(':total total · 1 reserved for the host · :remaining for guests', ['total' => $this->gameNight->capacity, 'remaining' => $this->gameNight->capacity - 1]) }}</flux:text>
                <div class="flex flex-wrap gap-2">
                    <flux:badge color="green">{{ __(':count confirmed, including the host', ['count' => 1 + $this->gameNight->invitations->where('status', RsvpStatus::Going)->count()]) }}</flux:badge>
                    <flux:badge>{{ __(':count seats held for waitlist offers', ['count' => $this->gameNight->invitations->where('status', RsvpStatus::Offered)->count()]) }}</flux:badge>
                    <flux:badge>{{ __(':count open seats', ['count' => $this->availableSeats]) }}</flux:badge>
                </div>
            </div>

            @if ($this->gameNight->canceled_at || $this->gameNight->starts_at->isPast())
                <flux:text>{{ __('RSVPs are closed for this game night.') }}</flux:text>
            @elseif ($this->gameNight->host_id === auth()->id())
                <flux:text>{{ __('You are hosting. Your seat is already reserved.') }}</flux:text>
            @elseif ($this->invitation && $this->invitation->status !== RsvpStatus::Revoked)
                <div class="space-y-3">
                    <flux:heading>{{ __('Your RSVP: :status', ['status' => $this->invitation->status->label()]) }}</flux:heading>
                    @if ($this->invitation->status === RsvpStatus::Offered)
                        <flux:callout color="green">
                            <flux:callout.heading>{{ __('A seat is being held for you') }}</flux:callout.heading>
                            <flux:callout.text>{{ __('Accept by :deadline or it passes to the next person.', ['deadline' => $this->invitation->offer_expires_at?->setTimezone($this->gameNight->timezone)->format('M j, Y · g:i A').' '.$this->gameNight->timezone]) }}</flux:callout.text>
                        </flux:callout>
                        <flux:button variant="primary" wire:click="respond('accept')">{{ __('Accept seat') }}</flux:button>
                        <flux:button wire:click="respond('decline')">{{ __('Decline seat') }}</flux:button>
                    @elseif ($this->invitation->status === RsvpStatus::Going)
                        <flux:button wire:click="respond('decline')" wire:confirm="{{ __('Release your seat? It may be offered to someone on the waitlist.') }}">{{ __('I can no longer attend') }}</flux:button>
                    @elseif ($this->invitation->status === RsvpStatus::Waitlisted)
                        <flux:text>{{ __('You are number :position on the waitlist. We will email you when a seat is offered.', ['position' => $this->waitlistPosition]) }}</flux:text>
                        <flux:button wire:click="respond('decline')">{{ __('Leave waitlist') }}</flux:button>
                    @else
                        <flux:button variant="primary" wire:click="respond('attend')">{{ $this->availableSeats > 0 ? __('Reserve my seat') : __('Join waitlist') }}</flux:button>
                        @if ($this->invitation->status !== RsvpStatus::Declined)
                            <flux:button wire:click="respond('decline')">{{ __('Not going') }}</flux:button>
                        @endif
                    @endif
                    <flux:text size="sm">{{ __('Seats are first come, first served. Waitlist offers last up to 24 hours and never beyond the event start.') }}</flux:text>
                </div>
            @else
                <flux:text>{{ __('Ask the host for an invitation before signing up for this date.') }}</flux:text>
            @endif
            <flux:error name="rsvp" />

            <div class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <flux:text>{{ $this->gameNight->host->name }}</flux:text>
                    <flux:badge size="sm" color="violet">{{ __('Host') }}</flux:badge>
                </div>
                @foreach ($this->gameNight->invitations->sortBy([['queue_position', 'asc'], ['id', 'asc']]) as $guest)
                    @if ($guest->status !== RsvpStatus::Revoked && (in_array($guest->status, [RsvpStatus::Going, RsvpStatus::Offered, RsvpStatus::Waitlisted]) || $this->gameNight->host_id === auth()->id()))
                        <div wire:key="guest-{{ $guest->id }}" class="flex flex-wrap items-center justify-between gap-2">
                            <flux:text>{{ $guest->user->name }}</flux:text>
                            <div class="flex items-center gap-2">
                                <flux:badge size="sm">{{ $guest->status->label() }}</flux:badge>
                                @can('update', $this->gameNight)
                                    <flux:button size="sm" variant="ghost" wire:click="revoke({{ $guest->id }})" wire:confirm="{{ __('Revoke this invitation and release any held seat?') }}" :aria-label="__('Revoke invitation for :name', ['name' => $guest->user->name])">{{ __('Revoke') }}</flux:button>
                                @endcan
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
        </flux:card>

        @can('update', $this->gameNight)
            <flux:card class="space-y-4">
                <flux:heading size="lg" level="2">{{ __('Invite your group') }}</flux:heading>
                <flux:text>{{ __('Send invitations to accepted group members. Inviting the series lets each person choose their dates separately.') }}</flux:text>
                <form wire:submit="invite" class="space-y-4">
                    <flux:select wire:model="inviteRecipient" :label="__('Invite')">
                        <flux:select.option value="group">{{ __('Everyone in the group') }}</flux:select.option>
                        @foreach ($this->recipients as $recipient)
                            <flux:select.option :value="(string) $recipient->id" wire:key="invite-person-{{ $recipient->id }}">{{ $recipient->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @if ($this->gameNight->series_id)
                        <flux:select wire:model="inviteScope" :label="__('Dates to invite')">
                            <flux:select.option value="single">{{ __('Only this date') }}</flux:select.option>
                            <flux:select.option value="series">{{ __('All upcoming dates in this series') }}</flux:select.option>
                        </flux:select>
                    @endif
                    <flux:error name="inviteScope" />
                    <flux:button type="submit" variant="primary" class="w-full">{{ __('Send invitations') }}</flux:button>
                    <flux:text size="sm">{{ __('People already invited will not receive duplicate invitations.') }}</flux:text>
                </form>
            </flux:card>
        @endcan
    </div>
</div>
