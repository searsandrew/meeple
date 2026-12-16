<?php

use App\Actions\GameNightAttendance;
use App\Actions\BrowseGameNights;
use App\Actions\InviteGroupMember;
use App\Actions\SendGroupSignupInvitation;
use App\Models\Group;
use App\Models\GroupJoinInvitation;
use App\Models\GameNight;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithFileUploads;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use App\Actions\ManageGroupCover;

new #[Title('Gaming group')] class extends Component {
    use WithPagination, WithFileUploads;

    public ?TemporaryUploadedFile $coverUpload = null;

    #[Locked]
    public int $groupId;

    public string $name = '';
    public string $description = '';
    public string $inviteEmail = '';
    public string $friendId = '';
    public string $friendSearch = '';
    public bool $emailInviteOpen = false;
    #[Locked]
    public string $inviteFeedback = '';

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

    public function updatedCoverUpload(): void
    {
        $this->authorize('update', $this->group);
        $this->validate(['coverUpload' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=4096,max_height=4096']]);
    }

    public function saveGroupCover(ManageGroupCover $covers): void
    {
        $this->authorize('update', $this->group);
        $this->validate(['coverUpload' => ['required', 'file']]);
        $covers->save($this->group, Auth::user(), $this->coverUpload);
        $this->reset('coverUpload');
        unset($this->group);
        Flux::toast(variant: 'success', text: __('Group cover saved.'));
    }

    public function removeGroupCover(ManageGroupCover $covers): void
    {
        $covers->remove($this->group, Auth::user());
        $this->reset('coverUpload');
        unset($this->group);
        Flux::toast(text: __('Group cover removed.'));
    }

    /** @return \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, GameNight> */
    #[Computed]
    public function upcomingNights(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $this->authorize('view', $this->group);

        return app(BrowseGameNights::class)->query(Auth::user(), (string) $this->groupId)
            ->whereNull('canceled_at')->where('starts_at', '>', now())
            ->orderBy('starts_at')->orderBy('id')->paginate(6, pageName: 'nightsPage');
    }

    #[Computed]
    public function availableFriends(): \Illuminate\Database\Eloquent\Collection
    {
        $this->authorize('update', $this->group);
        $search = mb_substr(trim($this->friendSearch), 0, 100);

        return Auth::user()->friends()->select(['users.id', 'users.name', 'users.player_code', 'users.avatar_revision'])->whereNotNull('email_verified_at')
            ->whereDoesntHave('groupMemberships', fn ($query) => $query->where('group_id', $this->groupId))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('player_code', strtoupper(ltrim($search, '#')))))
            ->orderBy('name')->orderBy('id')->limit(50)->get();
    }

    public function chooseInviteMethod(bool $email): void
    {
        $this->emailInviteOpen = $email;
        $this->inviteFeedback = '';
        $this->resetValidation();
    }

    public function addFriend(InviteGroupMember $invitations): void
    {
        $this->authorize('update', $this->group);
        $this->emailInviteOpen = false;
        $this->inviteFeedback = '';
        $this->resetValidation();
        $this->validate(['friendId' => ['required', 'integer', 'min:1']]);
        $invitations->byFriend($this->group, Auth::user(), (int) $this->friendId);
        $this->reset('friendId', 'friendSearch');
        unset($this->group, $this->availableFriends, $this->emailInvitations);
        $this->inviteFeedback = __('Friend added. They can access the group now. Their notification email is queued.');
        Flux::toast(variant: 'success', text: $this->inviteFeedback);
    }

    public function inviteMember(InviteGroupMember $invitations): void
    {
        $this->emailInviteOpen = true;
        $this->inviteFeedback = '';
        $this->resetValidation();
        $added = $invitations->byEmail(Group::query()->findOrFail($this->groupId), Auth::user(), $this->inviteEmail);
        $this->reset('inviteEmail');
        unset($this->group, $this->availableFriends, $this->emailInvitations);
        $this->inviteFeedback = $added ? __('Friend added. They can access the group now. Their notification email is queued.') : __('Invitation created. Their email is queued with a link to sign up or sign in and join this group.');
        Flux::toast(variant: 'success', text: $this->inviteFeedback);
    }

    /** @return Collection<int, GroupJoinInvitation> */
    #[Computed]
    public function emailInvitations(): Collection
    {
        $this->authorize('update', $this->group);

        return $this->group->joinInvitations()->whereNull('accepted_at')->whereNull('revoked_at')->latest('id')->get();
    }

    public function resendEmailInvitation(int $invitationId, SendGroupSignupInvitation $invitations): void
    {
        $this->authorize('update', $this->group);
        $invitation = $this->group->joinInvitations()->findOrFail($invitationId);
        $this->resetValidation('emailInvitation');
        try {
            $invitations->resend($invitation, Auth::user());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['emailInvitation' => $exception->validator->errors()->first()]);
        }
        unset($this->emailInvitations);
        $this->inviteFeedback = __('New invitation email queued. The previous link will no longer work.');
        Flux::toast(variant: 'success', text: $this->inviteFeedback);
    }

    public function revokeEmailInvitation(int $invitationId): void
    {
        DB::transaction(function () use ($invitationId): void {
            $group = Group::query()->lockForUpdate()->findOrFail($this->groupId);
            $this->authorize('update', $group);
            $invitation = $group->joinInvitations()->lockForUpdate()->findOrFail($invitationId);
            $invitation->revoked_at = now();
            $invitation->save();
        });
        unset($this->emailInvitations);
        Flux::toast(text: __('Email invitation revoked.'));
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
    @if (session('group-joined'))<flux:callout variant="success" role="status"><flux:callout.heading>{{ __('You’re in! Welcome to the group.') }}</flux:callout.heading><flux:callout.text>{{ __('Your membership is active. Choose a night below, then reserve a seat or join its waitlist. Joining the group has not reserved a seat.') }} <flux:link href="#group-game-nights">{{ __('Find a game night') }}</flux:link></flux:callout.text></flux:callout>@endif
    @if ($inviteFeedback !== '')<flux:callout variant="success" role="status"><flux:callout.text>{{ $inviteFeedback }}</flux:callout.text></flux:callout>@endif
    @if ($this->group->cover_path)<x-group-cover :group="$this->group" class="aspect-[3/1]! rounded-2xl" />@endif
    <div class="flex flex-col items-start justify-between gap-4 sm:flex-row">
        <div class="min-w-0 flex-1 space-y-3">
            <p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('YOUR GAMING CIRCLE') }}</p>
            <flux:heading size="xl" level="1" class="break-words">{{ $this->group->name }}</flux:heading>
            <flux:text class="max-w-2xl whitespace-pre-line break-words">{{ $this->group->description }}</flux:text>
            <div class="flex flex-wrap gap-2"><flux:badge size="sm" color="teal">{{ __('Private group') }}</flux:badge><flux:badge size="sm">{{ trans_choice(':count member|:count members', $this->group->memberships->whereNotNull('accepted_at')->count() + 1) }}</flux:badge></div>
        </div>
        @can('update', $this->group)
            <div class="flex flex-wrap gap-2">
                <flux:modal.trigger name="invite-players"><flux:button variant="primary" icon="plus" class="min-h-11">{{ __('Add players') }}</flux:button></flux:modal.trigger>
                <flux:modal.trigger name="group-settings"><flux:button class="min-h-11">{{ __('Group settings') }}</flux:button></flux:modal.trigger>
            </div>
        @endcan
    </div>
    <section id="group-game-nights" class="scroll-mt-24 space-y-4" aria-labelledby="group-nights-heading">
        <div><flux:heading size="lg" level="2" id="group-nights-heading">{{ __('Upcoming game nights') }}</flux:heading><flux:text class="mt-1">{{ __('Open a night to RSVP. Each date has its own response; group-open nights need no separate invitation.') }}</flux:text></div>
        <div class="grid gap-3 md:grid-cols-2">
            @forelse ($this->upcomingNights as $night)
                @php($summary = app(BrowseGameNights::class)->summary($night, auth()->user()))
                <flux:card wire:key="group-night-{{ $night->id }}" class="flex min-w-0 flex-col gap-3 rounded-2xl!">
                    <flux:heading level="3" class="break-words">{{ $night->title }}</flux:heading>
                    <flux:text>{{ $night->starts_at->setTimezone($night->timezone)->format('D, M j, Y · g:i A T') }} <span class="text-xs">{{ $night->timezone }}</span></flux:text>
                    <flux:text class="break-words">{{ $night->location }}</flux:text>
                    <div class="flex flex-wrap gap-2"><flux:badge size="sm" :color="$summary['availableSeats'] > 0 ? 'teal' : 'amber'">{{ $summary['availability'] }}</flux:badge><flux:badge size="sm">{{ $summary['rsvp'] }}</flux:badge></div>
                    <flux:button :href="route('game-nights.show', $night)" wire:navigate class="mt-auto min-h-11 w-full" :aria-label="__('View :title and RSVP', ['title' => $night->title])">{{ __('View night & RSVP') }}</flux:button>
                </flux:card>
            @empty
                <flux:card class="md:col-span-2"><flux:heading level="3">{{ __('No upcoming nights yet') }}</flux:heading><flux:text class="mt-2">{{ __('Your group is ready. Ask the host about the next date, or plan a game night below.') }}</flux:text></flux:card>
            @endforelse
        </div>
        <flux:pagination :paginator="$this->upcomingNights" />
        <flux:text size="sm">{{ __('Seat counts include the host and held offers. Open a night for current availability. Invite-only nights still need an invitation from the host.') }}</flux:text>
    </section>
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
                <x-player-avatar :user="$this->group->owner" class="size-11 shrink-0" />
                <div class="min-w-0 space-y-1"><flux:heading level="3" class="break-words">{{ $this->group->owner->name }}</flux:heading><flux:badge size="sm" color="teal">{{ __('Owner') }}</flux:badge></div>
            </flux:card>
            @foreach ($this->group->memberships->sortBy('id') as $membership)
                @if ($membership->accepted_at || $this->group->owner_id === auth()->id())
                    <flux:card wire:key="membership-{{ $membership->id }}" class="flex min-w-0 flex-col justify-between gap-4 rounded-2xl!">
                        <div class="flex items-start gap-3">
                            <x-player-avatar :user="$membership->user" class="size-11 shrink-0" />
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
    @can('update', $this->group)
        <section class="space-y-4" aria-label="{{ __('Email invitations') }}">
            <flux:error name="emailInvitation" />
            @if ($this->emailInvitations->isNotEmpty())
                <div><flux:heading size="lg" level="2">{{ __('Email invitations') }}</flux:heading><flux:text class="mt-1">{{ __('These players can create an account and join your group from their invitation. Links expire after 7 days.') }}</flux:text></div>
                @foreach ($this->emailInvitations as $invitation)
                    <flux:card wire:key="email-invitation-{{ $invitation->id }}" class="flex min-w-0 flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0 space-y-2"><flux:heading class="break-all">{{ $invitation->email }}</flux:heading><flux:badge size="sm" :color="$invitation->expires_at->isPast() ? 'zinc' : 'orange'">{{ $invitation->expires_at->isPast() ? __('Expired') : __('Waiting to join') }}</flux:badge></div>
                        <div class="flex flex-wrap gap-2"><flux:button wire:click="resendEmailInvitation({{ $invitation->id }})" :aria-label="__('Resend invitation to :email', ['email' => $invitation->email])">{{ __('Resend') }}</flux:button><flux:button variant="ghost" wire:click="revokeEmailInvitation({{ $invitation->id }})" wire:confirm="{{ __('Revoke this invitation? Its email link will stop working.') }}" :aria-label="__('Revoke invitation to :email', ['email' => $invitation->email])">{{ __('Revoke') }}</flux:button></div>
                    </flux:card>
                @endforeach
            @endif
        </section>
    @endcan
    @if ($this->group->owner_id !== auth()->id())
        <div class="border-t border-zinc-200 pt-6 dark:border-zinc-800"><flux:button wire:click="leaveGroup" wire:confirm="{{ __('Leave this group? Upcoming nights you host here will be canceled. You will need another invitation to rejoin.') }}" variant="ghost" class="min-h-11 text-red-700! dark:text-red-300!">{{ __('Leave group') }}</flux:button></div>
    @endif
    @can('update', $this->group)
        <flux:modal name="invite-players" class="w-full max-w-lg! min-w-0! space-y-5">
            <div class="pr-10"><x-modal-heading>{{ __('Bring a player into your group') }}</x-modal-heading><flux:text class="mt-2">{{ __('Pick a friend, or send anyone an email invitation. New players can sign up and join this group from the link.') }}</flux:text></div>
            <div class="grid grid-cols-2 gap-2" role="group" aria-label="{{ __('How to add a player') }}">
                <flux:button wire:click="chooseInviteMethod(false)" :variant="$emailInviteOpen ? 'ghost' : 'primary'" :aria-pressed="$emailInviteOpen ? 'false' : 'true'">{{ __('Add a friend') }}</flux:button>
                <flux:button wire:click="chooseInviteMethod(true)" :variant="$emailInviteOpen ? 'primary' : 'ghost'" :aria-pressed="$emailInviteOpen ? 'true' : 'false'">{{ __('Invite by email') }}</flux:button>
            </div>
            @if ($errors->has('friendId') || $errors->has('inviteEmail'))
                <flux:callout variant="danger" role="alert">
                    <flux:callout.heading>{{ __('This player wasn’t added or invited') }}</flux:callout.heading>
                    <flux:callout.text>@foreach (['friendId', 'inviteEmail'] as $field)@if ($errors->has($field))<p>{{ $errors->first($field) }}</p>@endif @endforeach</flux:callout.text>
                </flux:callout>
            @elseif ($inviteFeedback !== '')
                <flux:callout variant="success" role="status"><flux:callout.text>{{ $inviteFeedback }}</flux:callout.text></flux:callout>
            @endif
            @if (! $emailInviteOpen)
            <div><flux:heading level="3">{{ __('Add a friend') }}</flux:heading><flux:text size="sm" class="mt-2">{{ __('They will become a member immediately and receive an email notification. No second acceptance is needed.') }}</flux:text></div>
            <form wire:submit="addFriend" class="space-y-4">
                <flux:input wire:model.live.debounce.300ms="friendSearch" :label="__('Filter friends by name or code')" :description="__('Up to 50 friends who are not already members or invited.')" maxlength="100" />
                <flux:select wire:model="friendId" :label="__('Friend')"><flux:select.option value="">{{ __('Choose a friend') }}</flux:select.option>
                    @foreach ($this->availableFriends as $friend)<flux:select.option :value="$friend->id" wire:key="invite-friend-{{ $friend->id }}">{{ $friend->name }} · {{ $friend->player_code }}</flux:select.option>@endforeach
                </flux:select>
                <flux:button type="submit" variant="primary" class="min-h-11 w-full">{{ __('Add selected friend') }}</flux:button>
            </form>
            <flux:link :href="route('friends.index')" wire:navigate>{{ __('Find and manage friends') }}</flux:link>
            @else
                <div id="group-email-invite" class="space-y-3" wire:key="group-email-invite">
                    <flux:text size="sm">{{ __('No account is needed yet. We’ll email a link to create an account and join this group. Existing players can sign in and accept.') }}</flux:text>
                    <form wire:submit="inviteMember" class="space-y-4">
                        <flux:input wire:model="inviteEmail" :label="__('Email address')" type="email" required maxlength="255" />
                        <flux:button type="submit" variant="primary" class="min-h-11 w-full">{{ __('Send invitation') }}</flux:button>
                    </form>
                </div>
            @endif
        </flux:modal>
        <flux:modal name="group-settings" class="w-full max-w-lg! min-w-0! space-y-5">
            <x-modal-heading class="pr-10">{{ __('Group settings') }}</x-modal-heading>
            <form wire:submit="updateGroup" class="space-y-4">
                        <flux:input wire:model="name" :label="__('Group name')" maxlength="100" required />
                        <flux:textarea wire:model="description" :label="__('Description (optional)')" rows="3" maxlength="2000" />
                        <flux:button type="submit" class="min-h-11 w-full">{{ __('Save changes') }}</flux:button>
                    </form>
            <flux:separator />
            <form wire:submit="saveGroupCover" class="space-y-4">
                <div><flux:heading level="2">{{ __('Group cover') }}</flux:heading><flux:text size="sm" class="mt-1">{{ __('JPG, PNG, or WebP, up to 5 MB and 4096 × 4096 pixels. Center-cropped to a wide cover. Avoid text near the edges.') }}</flux:text></div>
                @if ($coverUpload && ! $errors->has('coverUpload'))<img src="{{ $coverUpload->temporaryUrl() }}" alt="{{ __('New group cover preview') }}" class="aspect-video w-full rounded-xl object-cover" />@else<x-group-cover :group="$this->group" class="rounded-xl" />@endif
                <flux:input type="file" wire:model="coverUpload" :label="__('Choose group image')" accept="image/jpeg,image/png,image/webp" />
                <flux:error name="coverUpload" />
                <p wire:loading wire:target="coverUpload" role="status" class="text-sm text-accent-content">{{ __('Uploading image…') }}</p>
                <div class="flex flex-wrap gap-2"><flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="coverUpload,saveGroupCover">{{ __('Save cover') }}</flux:button>@if ($this->group->cover_path)<flux:button type="button" wire:click="removeGroupCover" wire:confirm="{{ __('Remove this group cover?') }}">{{ __('Remove cover') }}</flux:button>@endif</div>
            </form>
        </flux:modal>
    @endcan
</section>
