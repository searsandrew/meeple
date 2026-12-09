<?php

use App\Models\Group;
use App\Models\GroupMembership;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Groups')] class extends Component {
    public string $name = '';
    public string $description = '';

    public function createGroup(): void
    {
        $this->name = trim($this->name);
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $group = Auth::user()->ownedGroups()->create($validated);

        $this->redirectRoute('groups.show', ['group' => $group], navigate: true);
    }

    public function acceptInvitation(int $membershipId): void
    {
        DB::transaction(function () use ($membershipId): void {
            $membership = Auth::user()->groupMemberships()->whereNull('accepted_at')
                ->lockForUpdate()->findOrFail($membershipId);
            $membership->update(['accepted_at' => now()]);
        });

        unset($this->groups, $this->invitations);
        Flux::toast(variant: 'success', text: __('You joined the group.'));
    }

    public function declineInvitation(int $membershipId): void
    {
        Auth::user()->groupMemberships()->whereNull('accepted_at')->findOrFail($membershipId)->delete();

        unset($this->invitations);
        Flux::toast(text: __('Invitation declined.'));
    }

    /** @return Collection<int, Group> */
    #[Computed]
    public function groups(): Collection
    {
        return Group::query()->where(function (Builder $query): void {
            $query->where('owner_id', Auth::id())->orWhereHas('memberships', function (Builder $query): void {
                $query->where('user_id', Auth::id())->whereNotNull('accepted_at');
            });
        })->with('owner')->withCount(['memberships as member_count' => fn (Builder $query) => $query->whereNotNull('accepted_at')])
            ->orderBy('name')->orderBy('id')->get();
    }

    /** @return Collection<int, GroupMembership> */
    #[Computed]
    public function invitations(): Collection
    {
        return Auth::user()->groupMemberships()->whereNull('accepted_at')
            ->with('group.owner')->latest('id')->get();
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-8">
    <div>
        <flux:heading size="xl" level="1">{{ __('Your gaming groups') }}</flux:heading>
        <flux:text class="mt-2">{{ __('Gather your people. Keep each gaming circle together and ready for the next game night.') }}</flux:text>
    </div>

    @if ($this->invitations->isNotEmpty())
        <div class="space-y-4">
            <flux:heading size="lg" level="2">{{ __('Invitations') }}</flux:heading>
            @foreach ($this->invitations as $invitation)
                <flux:card wire:key="invitation-{{ $invitation->id }}" class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <flux:heading>{{ $invitation->group->name }}</flux:heading>
                        <flux:text>{{ __('Invited by :name', ['name' => $invitation->group->owner->name]) }}</flux:text>
                    </div>
                    <div class="flex gap-2">
                        <flux:button wire:click="acceptInvitation({{ $invitation->id }})" variant="primary">{{ __('Accept') }}</flux:button>
                        <flux:button wire:click="declineInvitation({{ $invitation->id }})" wire:confirm="{{ __('Decline this group invitation?') }}">{{ __('Decline') }}</flux:button>
                    </div>
                </flux:card>
            @endforeach
        </div>
    @endif

    <div class="grid items-start gap-8 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <flux:heading size="lg" level="2">{{ __('My groups') }}</flux:heading>
            @forelse ($this->groups as $group)
                <flux:card wire:key="group-{{ $group->id }}" class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:heading size="lg">{{ $group->name }}</flux:heading>
                        <flux:badge size="sm">{{ $group->owner_id === auth()->id() ? __('Owner') : __('Member') }}</flux:badge>
                    </div>
                    @if ($group->description)
                        <flux:text class="whitespace-pre-line break-words">{{ $group->description }}</flux:text>
                    @endif
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <flux:text>{{ trans_choice(':count member|:count members', $group->member_count + 1) }} &middot; {{ __('Hosted by :name', ['name' => $group->owner->name]) }}</flux:text>
                        <flux:button :href="route('groups.show', $group)" wire:navigate>{{ __('View group') }}</flux:button>
                    </div>
                </flux:card>
            @empty
                <flux:card class="space-y-2">
                    <flux:heading>{{ __('Your next game night starts with a group') }}</flux:heading>
                    <flux:text>{{ __('Create your first group, or accept an invitation from a friend.') }}</flux:text>
                </flux:card>
            @endforelse
        </div>

        <flux:card class="space-y-5">
            <div>
                <flux:heading size="lg" level="2">{{ __('Create a group') }}</flux:heading>
                <flux:text class="mt-1">{{ __('You will be the owner and first member.') }}</flux:text>
            </div>
            <form wire:submit="createGroup" class="space-y-5">
                <flux:input wire:model="name" :label="__('Group name')" placeholder="{{ __('Saturday strategists') }}" maxlength="100" required />
                <flux:textarea wire:model="description" :label="__('Description (optional)')" rows="3" maxlength="2000" />
                <flux:button type="submit" variant="primary" class="w-full">{{ __('Create group') }}</flux:button>
            </form>
        </flux:card>
    </div>
</section>
