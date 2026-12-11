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

        return Auth::user()->friends()->select(['users.id', 'users.name'])->whereNotNull('email_verified_at')
            ->whereDoesntHave('groupMemberships', fn ($query) => $query->where('group_id', $this->groupId))
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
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

<section class="mx-auto flex w-full max-w-6xl flex-col gap-8">
    <flux:breadcrumbs>
        <flux:breadcrumbs.item :href="route('groups.index')" wire:navigate>{{ __('Groups') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ $this->group->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="space-y-2">
            <flux:heading size="xl" level="1">{{ $this->group->name }}</flux:heading>
            <flux:text class="max-w-2xl whitespace-pre-line break-words">{{ $this->group->description }}</flux:text>
            <flux:badge>{{ __('Private group') }}</flux:badge>
            <flux:button :href="route('groups.stats', $this->group)" wire:navigate>{{ __('Group stats') }}</flux:button>
        </div>
        @if ($this->group->owner_id !== auth()->id())
            <flux:button wire:click="leaveGroup" wire:confirm="{{ __('Leave this group? Upcoming nights you host here will be canceled. You will need another invitation to rejoin.') }}" variant="danger">{{ __('Leave group') }}</flux:button>
        @endif
    </div>

    <flux:card class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="lg" level="2">{{ __('Make time for game night') }}</flux:heading>
            <flux:text>{{ __('Plan an evening or set up a repeating schedule for your group.') }}</flux:text>
        </div>
        <flux:button :href="route('game-nights.create', $this->group)" wire:navigate variant="primary">{{ __('Plan a game night') }}</flux:button>
    </flux:card>

    <div class="grid items-start gap-8 lg:grid-cols-3">
        <flux:card class="space-y-5 lg:col-span-2">
            <div>
                <flux:heading size="lg" level="2">{{ __('People') }}</flux:heading>
                <flux:text>{{ __('Group membership is separate from signing up for a game night.') }}</flux:text>
            </div>
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    @can('update', $this->group)
                        <flux:table.column><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                    @endcan
                </flux:table.columns>
                <flux:table.rows>
                    <flux:table.row>
                        <flux:table.cell variant="strong">{{ $this->group->owner->name }}</flux:table.cell>
                        <flux:table.cell><flux:badge size="sm" color="violet">{{ __('Owner') }}</flux:badge></flux:table.cell>
                        @can('update', $this->group)<flux:table.cell />@endcan
                    </flux:table.row>
                    @foreach ($this->group->memberships->sortBy('id') as $membership)
                        @if ($membership->accepted_at || $this->group->owner_id === auth()->id())
                            <flux:table.row wire:key="membership-{{ $membership->id }}">
                                <flux:table.cell variant="strong">{{ $membership->user->name }}</flux:table.cell>
                                <flux:table.cell><flux:badge size="sm" :color="$membership->accepted_at ? 'green' : 'zinc'">{{ $membership->accepted_at ? __('Member') : __('Invited') }}</flux:badge></flux:table.cell>
                                @can('update', $this->group)
                                    <flux:table.cell align="end">
                                        <flux:button size="sm" variant="ghost" wire:click="removeMember({{ $membership->id }})" wire:confirm="{{ __('Remove this member or revoke their invitation? Upcoming nights they host here will be canceled.') }}" :aria-label="__('Remove :name', ['name' => $membership->user->name])">{{ $membership->accepted_at ? __('Remove') : __('Revoke') }}</flux:button>
                                    </flux:table.cell>
                                @endcan
                            </flux:table.row>
                        @endif
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>

        @can('update', $this->group)
            <div class="space-y-6">
                <flux:card class="space-y-5">
                    <div>
                        <flux:heading size="lg" level="2">{{ __('Invite a friend') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('Choose an accepted friend. They will receive an email and can accept from their Groups page.') }}</flux:text>
                    </div>
                    <form wire:submit="inviteFriend" class="space-y-4">
                        <flux:input wire:model.live.debounce.300ms="friendSearch" :label="__('Filter friends by name')" :description="__('Up to 50 friends who are not already members or invited.')" maxlength="100" />
                        <flux:select wire:model="friendId" :label="__('Friend')"><flux:select.option value="">{{ __('Choose a friend') }}</flux:select.option>
                            @foreach ($this->availableFriends as $friend)<flux:select.option :value="$friend->id" wire:key="invite-friend-{{ $friend->id }}">{{ $friend->name }} · #{{ $friend->id }}</flux:select.option>@endforeach
                        </flux:select>
                        <flux:button type="submit" variant="primary" class="w-full">{{ __('Invite selected friend') }}</flux:button>
                    </form>
                    <flux:link :href="route('friends.index')" wire:navigate>{{ __('Find and manage friends') }}</flux:link>
                    <flux:separator />
                    <flux:heading level="3">{{ __('Or invite by account email') }}</flux:heading>
                    <form wire:submit="inviteMember" class="space-y-4">
                        <flux:input wire:model="inviteEmail" :label="__('Account email')" type="email" required maxlength="255" />
                        <flux:button type="submit" variant="primary" class="w-full">{{ __('Send invitation') }}</flux:button>
                    </form>
                </flux:card>
                <flux:card class="space-y-5">
                    <flux:heading size="lg" level="2">{{ __('Group settings') }}</flux:heading>
                    <form wire:submit="updateGroup" class="space-y-4">
                        <flux:input wire:model="name" :label="__('Group name')" maxlength="100" required />
                        <flux:textarea wire:model="description" :label="__('Description (optional)')" rows="3" maxlength="2000" />
                        <flux:button type="submit" class="w-full">{{ __('Save changes') }}</flux:button>
                    </form>
                </flux:card>
            </div>
        @endcan
    </div>
</section>
