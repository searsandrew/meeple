<?php

use App\Actions\GameNightAttendance;
use App\Actions\InviteGroupMember;
use App\Models\Group;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Gaming group')] class extends Component {
    #[Locked]
    public int $groupId;

    public string $name = '';
    public string $description = '';
    public string $inviteEmail = '';
    public string $friendId = '';
    public string $friendSearch = '';

    public function mount(Group $group): void
    {
        $this->authorize('view', $group);
        $this->groupId = $group->id;
        $this->name = $group->name;
        $this->description = $group->description ?? '';
    }

    #[Computed]
    public function group(): Group
    {
        $group = Group::query()->with(['owner', 'memberships.user'])->findOrFail($this->groupId);
        $this->authorize('view', $group);

        return $group;
    }

    public function updateGroup(): void
    {
        $group = Group::query()->findOrFail($this->groupId);
        $this->authorize('update', $group);
        $this->name = trim($this->name);
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $group->update($validated);

        unset($this->group);
        Flux::toast(variant: 'success', text: __('Group updated.'));
    }

    #[Computed]
    public function availableFriends(): \Illuminate\Database\Eloquent\Collection
    {
        $this->authorize('update', $this->group);
        $search = mb_substr(trim($this->friendSearch), 0, 100);

        return Auth::user()->friends()->select(['users.id', 'users.name', 'users.player_code'])->whereNotNull('email_verified_at')
            ->whereDoesntHave('groupMemberships', fn ($query) => $query->where('group_id', $this->groupId))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('player_code', strtoupper(ltrim($search, '#')))))
            ->orderBy('name')->orderBy('id')->limit(50)->get();
    }

    public function inviteFriend(InviteGroupMember $invitations): void
    {
        $this->authorize('update', $this->group);
        $this->validate(['friendId' => ['required', 'integer', 'min:1']]);
        $invitations->byFriend($this->group, Auth::user(), (int) $this->friendId);
        $this->reset('friendId', 'friendSearch');
        unset($this->group, $this->availableFriends);
        Flux::toast(variant: 'success', text: __('Invitation sent. Your friend can accept from Groups.'));
    }

    public function inviteMember(InviteGroupMember $invitations): void
    {
        $invitations->byEmail(Group::query()->findOrFail($this->groupId), Auth::user(), $this->inviteEmail);
        $this->reset('inviteEmail');
        unset($this->group, $this->availableFriends);
        Flux::toast(variant: 'success', text: __('Invitation sent.'));
    }

    public function removeMember(int $membershipId, GameNightAttendance $attendance): void
    {
        DB::transaction(function () use ($membershipId, $attendance): void {
            $group = Group::query()->lockForUpdate()->findOrFail($this->groupId);
            $this->authorize('update', $group);
            $membership = $group->memberships()->with('user')->findOrFail($membershipId);
            $membership->delete();
            $attendance->reconcileMember($group, $membership->user);
        }, 5);

        unset($this->group, $this->availableFriends);
        Flux::toast(text: __('Membership or invitation removed.'));
    }

    public function leaveGroup(GameNightAttendance $attendance): void
    {
        DB::transaction(function () use ($attendance): void {
            $group = Group::query()->lockForUpdate()->findOrFail($this->groupId);
            $this->authorize('view', $group);
            abort_if($group->owner_id === Auth::id(), 403, __('The owner cannot leave their group.'));
            $group->memberships()->where('user_id', Auth::id())->whereNotNull('accepted_at')->firstOrFail()->delete();
            $attendance->reconcileMember($group, Auth::user());
        }, 5);

        $this->redirectRoute('groups.index', navigate: true);
    }
}; ?>

<section class="flex min-w-0 flex-col gap-6">
    <flux:link :href="route('groups.index')" wire:navigate class="self-start">{{ __('← All groups') }}</flux:link>
    <div class="flex flex-col items-start justify-between gap-4 sm:flex-row">
        <div class="min-w-0 flex-1 space-y-3">
            <p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('YOUR GAMING CIRCLE') }}</p>
            <flux:heading size="xl" level="1" class="break-words">{{ $this->group->name }}</flux:heading>
            <flux:text class="max-w-2xl whitespace-pre-line break-words">{{ $this->group->description }}</flux:text>
            <div class="flex flex-wrap gap-2"><flux:badge size="sm" color="teal">{{ __('Private group') }}</flux:badge><flux:badge size="sm">{{ trans_choice(':count member|:count members', $this->group->memberships->whereNotNull('accepted_at')->count() + 1) }}</flux:badge></div>
        </div>
        @can('update', $this->group)
            <div class="flex flex-wrap gap-2">
                <flux:modal.trigger name="invite-players"><flux:button variant="primary" icon="plus" class="min-h-11">{{ __('Invite players') }}</flux:button></flux:modal.trigger>
                <flux:modal.trigger name="group-settings"><flux:button class="min-h-11">{{ __('Group settings') }}</flux:button></flux:modal.trigger>
            </div>
        @endcan
    </div>
    <div class="grid gap-4 lg:grid-cols-3">
        <div class="flex flex-col items-start justify-between gap-4 rounded-2xl bg-teal-900 p-6 text-white sm:flex-row sm:items-center lg:col-span-2 dark:bg-teal-950">
            <div><flux:heading size="lg" level="2" class="text-white!">{{ __('Make time for game night') }}</flux:heading><p class="mt-2 text-sm text-teal-100">{{ __('Plan an evening or set up a repeating schedule for your group.') }}</p></div>
            <flux:button :href="route('game-nights.create', $this->group)" wire:navigate class="min-h-11 shrink-0 bg-amber-200! text-teal-950!">{{ __('Plan a game night') }}</flux:button>
        </div>
        <a href="{{ route('groups.stats', $this->group) }}" wire:navigate class="flex items-center justify-between gap-4 rounded-2xl border border-amber-200 bg-amber-50 p-6 dark:border-amber-900 dark:bg-amber-950">
            <div><flux:heading level="2">{{ __('Group stats') }}</flux:heading><flux:text size="sm" class="mt-1">{{ __('Shared games. Friendly competition.') }}</flux:text></div><flux:icon.arrow-right class="size-5 shrink-0" />
        </a>
    </div>
    <section class="space-y-4" aria-labelledby="people-heading">
        <div><flux:heading size="lg" level="2" id="people-heading">{{ __('People') }}</flux:heading><flux:text class="mt-1">{{ __('Group membership is separate from signing up for a game night.') }}</flux:text></div>
        <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <flux:card class="flex min-w-0 items-center gap-3 rounded-2xl!">
                <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-teal-100 text-teal-900 dark:bg-teal-950 dark:text-teal-200" aria-hidden="true"><flux:icon.user class="size-5" /></span>
                <div class="min-w-0 space-y-1"><flux:heading level="3" class="break-words">{{ $this->group->owner->name }}</flux:heading><flux:badge size="sm" color="teal">{{ __('Owner') }}</flux:badge></div>
            </flux:card>
            @foreach ($this->group->memberships->sortBy('id') as $membership)
                @if ($membership->accepted_at || $this->group->owner_id === auth()->id())
                    <flux:card wire:key="membership-{{ $membership->id }}" class="flex min-w-0 flex-col justify-between gap-4 rounded-2xl!">
                        <div class="flex items-start gap-3">
                            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300" aria-hidden="true"><flux:icon.user class="size-5" /></span>
                            <div class="min-w-0 space-y-1"><flux:heading level="3" class="break-words">{{ $membership->user->name }}</flux:heading><flux:badge size="sm" :color="$membership->accepted_at ? 'teal' : 'orange'">{{ $membership->accepted_at ? __('Member') : __('Invited') }}</flux:badge></div>
                        </div>
                        @can('update', $this->group)
                            <flux:button variant="ghost" wire:click="removeMember({{ $membership->id }})" wire:confirm="{{ __('Remove this member or revoke their invitation? Upcoming nights they host here will be canceled.') }}" :aria-label="__('Remove :name', ['name' => $membership->user->name])" class="min-h-11 self-start">{{ $membership->accepted_at ? __('Remove') : __('Revoke') }}</flux:button>
                        @endcan
                    </flux:card>
                @endif
            @endforeach
        </div>
    </section>
    @if ($this->group->owner_id !== auth()->id())
        <div class="border-t border-zinc-200 pt-6 dark:border-zinc-800"><flux:button wire:click="leaveGroup" wire:confirm="{{ __('Leave this group? Upcoming nights you host here will be canceled. You will need another invitation to rejoin.') }}" variant="ghost" class="min-h-11 text-red-700! dark:text-red-300!">{{ __('Leave group') }}</flux:button></div>
    @endif
    @can('update', $this->group)
        <flux:modal name="invite-players" class="w-full max-w-lg! min-w-0! space-y-5">
            <div><flux:heading size="lg" level="2">{{ __('Invite a friend') }}</flux:heading><flux:text class="mt-2">{{ __('Choose an accepted friend. They will receive an email and can accept from their Groups page.') }}</flux:text></div>
            <form wire:submit="inviteFriend" class="space-y-4">
                        <flux:input wire:model.live.debounce.300ms="friendSearch" :label="__('Filter friends by name or code')" :description="__('Up to 50 friends who are not already members or invited.')" maxlength="100" />
                        <flux:select wire:model="friendId" :label="__('Friend')"><flux:select.option value="">{{ __('Choose a friend') }}</flux:select.option>
                            @foreach ($this->availableFriends as $friend)<flux:select.option :value="$friend->id" wire:key="invite-friend-{{ $friend->id }}">{{ $friend->name }} · {{ $friend->player_code }}</flux:select.option>@endforeach
                        </flux:select>
                        <flux:button type="submit" variant="primary" class="min-h-11 w-full">{{ __('Invite selected friend') }}</flux:button>
                    </form>
            <flux:link :href="route('friends.index')" wire:navigate>{{ __('Find and manage friends') }}</flux:link>
            <flux:separator />
            <details><summary class="flex min-h-11 cursor-pointer items-center text-sm font-medium text-accent-content">{{ __('Or invite by account email') }}</summary><div class="pt-3"><form wire:submit="inviteMember" class="space-y-4">
                        <flux:input wire:model="inviteEmail" :label="__('Account email')" type="email" required maxlength="255" />
                        <flux:button type="submit" variant="primary" class="min-h-11 w-full">{{ __('Send invitation') }}</flux:button>
                    </form></div></details>
        </flux:modal>
        <flux:modal name="group-settings" class="w-full max-w-lg! min-w-0! space-y-5">
            <flux:heading size="lg" level="2">{{ __('Group settings') }}</flux:heading>
            <form wire:submit="updateGroup" class="space-y-4">
                        <flux:input wire:model="name" :label="__('Group name')" maxlength="100" required />
                        <flux:textarea wire:model="description" :label="__('Description (optional)')" rows="3" maxlength="2000" />
                        <flux:button type="submit" class="min-h-11 w-full">{{ __('Save changes') }}</flux:button>
                    </form>
        </flux:modal>
    @endcan
</section>
