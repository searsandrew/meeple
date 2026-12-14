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
        $group = DB::transaction(function () use ($membershipId): Group {
            $membership = Auth::user()->groupMemberships()->whereNull('accepted_at')
                ->lockForUpdate()->findOrFail($membershipId);
            $membership->update(['accepted_at' => now()]);

            return $membership->group;
        });

        session()->flash('group-joined', true);
        $this->redirectRoute('groups.show', ['group' => $group], navigate: true);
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

<section class="flex min-w-0 flex-col gap-8">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-xl">
            <p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('YOUR PEOPLE. YOUR TABLE.') }}</p>
            <flux:heading size="xl" level="1" class="mt-2">{{ __('Your gaming groups') }}</flux:heading>
            <flux:text class="mt-2">{{ __('Keep your gaming circles together. Pick a group, gather your people, and plan the next night.') }}</flux:text>
        </div>
        <flux:modal.trigger name="create-group"><flux:button variant="primary" icon="plus" class="min-h-11">{{ __('Create a group') }}</flux:button></flux:modal.trigger>
    </div>

    @if ($this->invitations->isNotEmpty())
        <section class="space-y-3" aria-labelledby="invitations-heading">
            <div class="flex flex-wrap items-center gap-2"><flux:heading size="lg" level="2" id="invitations-heading">{{ __('Invitations') }}</flux:heading><flux:badge color="orange" size="sm">{{ $this->invitations->count() }}</flux:badge></div>
            @foreach ($this->invitations as $invitation)
                <flux:card wire:key="invitation-{{ $invitation->id }}" class="flex flex-col gap-4 rounded-2xl! border-t-4! border-t-coral! sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0 space-y-1">
                        <p class="text-xs font-medium text-accent-content">{{ __('A place in the group is waiting for you') }}</p>
                        <flux:heading level="3" class="break-words">{{ $invitation->group->name }}</flux:heading>
                        <flux:text class="break-words">{{ __('Invited by :name', ['name' => $invitation->group->owner->name]) }}</flux:text>
                    </div>
                    <div class="flex flex-wrap gap-2 shrink-0">
                        <flux:button wire:click="acceptInvitation({{ $invitation->id }})" variant="primary" class="min-h-11">{{ __('Accept') }}</flux:button>
                        <flux:button wire:click="declineInvitation({{ $invitation->id }})" wire:confirm="{{ __('Decline this group invitation?') }}" variant="ghost" class="min-h-11">{{ __('Decline') }}</flux:button>
                    </div>
                </flux:card>
            @endforeach
        </section>
    @endif

    <section class="space-y-4" aria-labelledby="groups-heading">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading size="lg" level="2" id="groups-heading">{{ __('My groups') }} <span class="ml-1 text-sm font-normal text-zinc-500">{{ $this->groups->count() }}</span></flux:heading>
            <flux:link :href="route('friends.index')" wire:navigate>{{ __('Find gaming friends') }}</flux:link>
        </div>
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @forelse ($this->groups as $group)
                <flux:card wire:key="group-{{ $group->id }}" class="flex min-w-0 flex-col gap-4 rounded-2xl!">
                    <div class="flex items-start justify-between gap-3">
                        <span class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200"><flux:icon.user-group class="size-6" /></span>
                        <flux:badge size="sm" :color="$group->owner_id === auth()->id() ? 'teal' : 'zinc'">{{ $group->owner_id === auth()->id() ? __('Owner') : __('Member') }}</flux:badge>
                    </div>
                    <div class="min-w-0 space-y-2">
                        <flux:heading size="lg" level="3" class="break-words"><flux:link :href="route('groups.show', $group)" wire:navigate class="text-zinc-900! no-underline! hover:underline! dark:text-white!">{{ $group->name }}</flux:link></flux:heading>
                        @if ($group->description)<flux:text class="line-clamp-3 break-words">{{ $group->description }}</flux:text>@endif
                    </div>
                    <div class="mt-auto space-y-4">
                        <div class="space-y-1"><p class="text-sm font-medium">{{ trans_choice(':count member|:count members', $group->member_count + 1) }}</p><flux:text size="sm" class="break-words">{{ __('Hosted by :name', ['name' => $group->owner->name]) }}</flux:text></div>
                        <flux:button :href="route('groups.show', $group)" wire:navigate icon-trailing="arrow-right" class="min-h-11 w-full">{{ __('View group') }}</flux:button>
                    </div>
                </flux:card>
            @empty
                <flux:card class="flex flex-col items-center gap-4 rounded-2xl! py-10! text-center md:col-span-2 xl:col-span-3">
                    <span class="rounded-2xl bg-amber-100 p-4 text-amber-900 dark:bg-amber-950 dark:text-amber-200"><flux:icon.user-group class="size-8" /></span>
                    <flux:heading size="lg">{{ __('Your next game night starts with a group') }}</flux:heading>
                    <flux:text class="max-w-md">{{ __('Create your first group, or accept an invitation from a friend.') }}</flux:text>
                    <flux:modal.trigger name="create-group"><flux:button variant="primary" class="min-h-11">{{ __('Create your first group') }}</flux:button></flux:modal.trigger>
                </flux:card>
            @endforelse
        </div>
    </section>
    <flux:modal name="create-group" class="w-full max-w-lg! min-w-0! space-y-5">
        <div class="pr-10"><x-modal-heading>{{ __('Create a group') }}</x-modal-heading><flux:text class="mt-2">{{ __('You will be the owner and first member.') }}</flux:text></div>
        <form wire:submit="createGroup" class="space-y-5">
                <flux:input wire:model="name" :label="__('Group name')" placeholder="{{ __('Saturday strategists') }}" maxlength="100" required />
                <flux:textarea wire:model="description" :label="__('Description (optional)')" rows="3" maxlength="2000" />
                <flux:button type="submit" variant="primary" class="min-h-11 w-full">{{ __('Create group') }}</flux:button>
            </form>
    </flux:modal>
</section>
