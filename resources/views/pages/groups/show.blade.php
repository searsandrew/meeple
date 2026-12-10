<?php

use App\Actions\GameNightAttendance;
use App\Models\Group;
use App\Models\User;
use App\Notifications\GroupInvitation;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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

    public function inviteMember(): void
    {
        $group = Group::query()->findOrFail($this->groupId);
        $this->authorize('update', $group);
        $this->inviteEmail = Str::lower(trim($this->inviteEmail));
        $this->validate(['inviteEmail' => ['required', 'email', 'max:255']]);

        $key = 'group-invitations:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['inviteEmail' => __('Please wait a minute before sending more invitations.')]);
        }
        RateLimiter::hit($key, 60);

        $user = User::query()->where('email', $this->inviteEmail)->first();
        if (! $user) {
            throw ValidationException::withMessages(['inviteEmail' => __('Ask your friend to register first, then invite them using their account email.')]);
        }
        if ($user->id === $group->owner_id) {
            throw ValidationException::withMessages(['inviteEmail' => __('You already own this group.')]);
        }

        DB::transaction(function () use ($group, $user): void {
            $group = Group::query()->lockForUpdate()->findOrFail($group->id);
            $membership = $group->memberships()->firstOrCreate(['user_id' => $user->id]);
            if (! $membership->wasRecentlyCreated) {
                throw ValidationException::withMessages(['inviteEmail' => __('This person is already a member or has a pending invitation.')]);
            }
            $user->notify(new GroupInvitation($membership));
        });

        $this->reset('inviteEmail');
        unset($this->group);
        Flux::toast(variant: 'success', text: __('Invitation sent.'));
    }

    public function removeMember(int $membershipId, GameNightAttendance $attendance): void
    {
        $group = Group::query()->findOrFail($this->groupId);
        $this->authorize('update', $group);
        $membership = $group->memberships()->with('user')->findOrFail($membershipId);
        $membership->delete();
        $attendance->reconcileMember($group, $membership->user);

        unset($this->group);
        Flux::toast(text: __('Membership or invitation removed.'));
    }

    public function leaveGroup(GameNightAttendance $attendance): void
    {
        $group = Group::query()->findOrFail($this->groupId);
        $this->authorize('view', $group);
        abort_if($group->owner_id === Auth::id(), 403, __('The owner cannot leave their group.'));
        $group->memberships()->where('user_id', Auth::id())->whereNotNull('accepted_at')->firstOrFail()->delete();
        $attendance->reconcileMember($group, Auth::user());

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
            <flux:button wire:click="leaveGroup" wire:confirm="{{ __('Leave this group? You will need another invitation to rejoin.') }}" variant="danger">{{ __('Leave group') }}</flux:button>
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
                                        <flux:button size="sm" variant="ghost" wire:click="removeMember({{ $membership->id }})" wire:confirm="{{ __('Remove this member or revoke their invitation?') }}" :aria-label="__('Remove :name', ['name' => $membership->user->name])">{{ $membership->accepted_at ? __('Remove') : __('Revoke') }}</flux:button>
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
                        <flux:text class="mt-1">{{ __('Use the email address of their registered account. They will receive an email and can accept from their Groups page.') }}</flux:text>
                    </div>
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
