<?php

use App\Actions\GameNightDashboard;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Home')] class extends Component {
    protected GameNightDashboard $dashboard;

    public function boot(GameNightDashboard $dashboard): void
    {
        $this->dashboard = $dashboard;
    }

    #[Computed]
    public function overview(): array
    {
        return $this->dashboard->read(Auth::user());
    }

    public function refreshOverview(): void
    {
        unset($this->overview);
    }
}; ?>

<section class="flex flex-col gap-7 sm:gap-9" wire:poll.60s="refreshOverview">
    <header class="flex flex-wrap items-end justify-between gap-4">
        <div class="space-y-2"><p class="text-xs font-semibold uppercase tracking-[0.2em] text-teal-700 dark:text-teal-300">{{ __('Good company. Great games.') }}</p><flux:heading level="1" class="text-3xl! font-semibold! tracking-tight sm:text-4xl!">{{ __('Make room for game night.') }}</flux:heading><flux:text>{{ __('Your people, your plans, and your next seat at the table.') }}</flux:text></div>
        @if ($this->overview['groups']->isNotEmpty())
            <flux:dropdown position="bottom" align="end"><flux:button variant="primary" icon="plus" icon-trailing="chevron-down">{{ __('Plan a night') }}</flux:button><flux:menu>@foreach ($this->overview['groups'] as $group)<flux:menu.item :href="route('game-nights.create', $group)" wire:navigate wire:key="plan-group-{{ $group->id }}">{{ $group->name }}</flux:menu.item>@endforeach</flux:menu></flux:dropdown>
        @else
            <flux:button variant="primary" :href="route('groups.index')" wire:navigate icon="plus">{{ __('Create your first group') }}</flux:button>
        @endif
    </header>
    <div class="grid items-start gap-6 lg:grid-cols-3 lg:gap-8">
        <div class="min-w-0 space-y-7 lg:col-span-2">
            @if ($next = $this->overview['next'])
                <div class="relative overflow-hidden rounded-3xl bg-teal-900 p-6 text-white sm:p-8 dark:bg-teal-950" data-next-night>
                    <div class="pointer-events-none absolute -right-10 -top-16 size-56 rounded-full border-[32px] border-teal-800/70 dark:border-teal-900/60" aria-hidden="true"></div>
                    <div class="relative space-y-5">
                        <div class="flex flex-wrap items-center gap-2"><span class="text-xs font-semibold uppercase tracking-[0.18em] text-teal-200">{{ __('Your next game night') }}</span><flux:badge size="sm" color="amber" class="bg-amber-200! text-teal-950!">{{ $this->overview['summaries'][$next->id]['rsvp'] }}</flux:badge>@if ($next->starts_at->lte(now()))<flux:badge size="sm" color="green">{{ __('Happening now') }}</flux:badge>@endif</div>
                        <flux:heading level="2" class="relative max-w-xl break-words text-2xl! font-semibold! text-white! sm:text-3xl!">{{ $next->title }}</flux:heading>
                        <div class="grid gap-4 sm:grid-cols-2"><div><p class="font-medium">{{ $next->starts_at->setTimezone($next->timezone)->format('D, M j · g:i A T') }}</p><p class="mt-1 text-sm text-teal-200">{{ $next->timezone }}</p></div><div><p class="break-words font-medium">{{ $next->location }}</p><p class="mt-1 break-words text-sm text-teal-200">{{ $next->group->name }}</p></div></div>
                        <flux:button :href="route('game-nights.show', $next)" wire:navigate class="border-0! bg-amber-300! text-teal-950! hover:bg-amber-200!" icon-trailing="arrow-right">{{ __('View game night') }}</flux:button>
                    </div>
                </div>
            @else
                <flux:card class="rounded-3xl! border-teal-200! bg-teal-50! p-6! sm:p-8! dark:border-teal-900! dark:bg-teal-950/50!">
                    <div class="mb-5 flex size-12 items-center justify-center rounded-2xl bg-amber-200 text-teal-900"><flux:icon.calendar-days class="size-6" /></div>
                    <p class="text-xs font-semibold uppercase tracking-widest text-teal-700 dark:text-teal-300">{{ __('Your next game night') }}</p>
                    <flux:heading level="2" class="mt-2 text-2xl! font-semibold!">{{ __('Your next great night starts here.') }}</flux:heading><flux:text class="mt-3">{{ __('RSVP to an invitation or plan a night with your group. Your next confirmed game night will appear here.') }}</flux:text>
                    <flux:button :href="route('game-nights.index')" wire:navigate class="mt-5" icon-trailing="arrow-right">{{ __('Explore game nights') }}</flux:button>
                </flux:card>
            @endif

        </div>
        <aside class="min-w-0 space-y-6 lg:col-start-3 lg:row-start-1 lg:row-span-2" aria-label="{{ __('Invitations and connections') }}">
            <flux:card class="space-y-4 rounded-2xl! border-t-4! border-t-coral!">
                <div class="flex items-center justify-between gap-2"><flux:heading size="lg" level="2">{{ __('Needs a reply') }}</flux:heading>@if ($this->overview['invitationCount'])<flux:badge color="orange" size="sm">{{ $this->overview['invitationCount'] }}</flux:badge>@endif</div>
                <flux:text size="sm">{{ __('A spot at the table is waiting for your answer.') }}</flux:text>
                @forelse ($this->overview['invitations'] as $night)
                    @php($invitation = $night->invitations->first())
                    <div wire:key="reply-night-{{ $night->id }}" class="space-y-2 border-t border-zinc-100 pt-4 dark:border-zinc-700">
                        <flux:heading level="3" class="break-words">{{ $night->title }}</flux:heading><flux:text size="sm">{{ $night->starts_at->setTimezone($night->timezone)->format('M j · g:i A T') }} · {{ $night->timezone }}</flux:text>
                        @if ($invitation->status === App\Models\RsvpStatus::Offered)<flux:badge color="green" size="sm">{{ __('Seat held for you') }}</flux:badge><flux:text size="sm">{{ __('Reply by :deadline', ['deadline' => $invitation->offer_expires_at->setTimezone($night->timezone)->format('M j · g:i A T').' '.$night->timezone]) }}</flux:text>@endif
                        <flux:button :href="route('game-nights.show', $night)" wire:navigate size="sm" class="w-full">{{ __('Review invitation') }}</flux:button>
                    </div>
                @empty
                    <div class="rounded-xl bg-canvas p-4 dark:bg-zinc-900"><flux:text>{{ __('You’re all caught up on game-night invitations.') }}</flux:text></div>
                @endforelse
                @if ($this->overview['invitationCount'] > 4)<flux:link :href="route('game-nights.index')" wire:navigate>{{ __('View all game nights') }}</flux:link>@endif
            </flux:card>
            @if ($this->overview['groupInvitationCount'] || $this->overview['friendRequestCount'])
                <flux:card class="space-y-4 rounded-2xl!">
                    <flux:heading level="2">{{ __('Your people are here') }}</flux:heading>
                    @foreach ($this->overview['groupInvitations'] as $invitation)<div wire:key="group-invitation-{{ $invitation->id }}"><flux:text class="break-words">{{ __('You’re invited to :group', ['group' => $invitation->group->name]) }}</flux:text></div>@endforeach
                    @if ($this->overview['groupInvitationCount'])<flux:button :href="route('groups.index')" wire:navigate size="sm" class="w-full">{{ trans_choice('Review :count group invitation|Review :count group invitations', $this->overview['groupInvitationCount']) }}</flux:button>@endif
                    @if ($this->overview['friendRequestCount'])<flux:button :href="route('friends.index')" wire:navigate size="sm" class="w-full">{{ trans_choice(':count friend request|:count friend requests', $this->overview['friendRequestCount']) }}</flux:button>@endif
                </flux:card>
            @endif
            <flux:card class="hidden! space-y-4 rounded-2xl! bg-amber-50! lg:block! dark:bg-amber-950/30!">
                <div class="flex items-center justify-between gap-2"><flux:heading level="2">{{ __('Your gaming circles') }}</flux:heading><flux:icon.user-group class="size-5 text-amber-700 dark:text-amber-300" /></div>
                @forelse ($this->overview['groups']->take(3) as $group)<flux:link :href="route('groups.show', $group)" wire:navigate wire:key="dashboard-group-{{ $group->id }}" class="block! break-words">{{ $group->name }}</flux:link>@empty<flux:text>{{ __('Create a group or accept an invitation to gather your people.') }}</flux:text>@endforelse
                <flux:link :href="route('groups.index')" wire:navigate>{{ __('Manage groups') }}</flux:link>
            </flux:card>
        </aside>
            <section class="min-w-0 space-y-4 lg:col-span-2" aria-labelledby="upcoming-heading">
                <div class="flex flex-wrap items-center justify-between gap-2"><flux:heading id="upcoming-heading" size="lg" level="2">{{ __('Coming up in your groups') }}</flux:heading><flux:link :href="route('game-nights.index')" wire:navigate>{{ __('Open calendar') }}</flux:link></div>
                @forelse ($this->overview['upcoming'] as $night)
                    <flux:card wire:key="upcoming-night-{{ $night->id }}" class="flex items-start gap-4 p-4! sm:p-5!">
                        <div class="flex w-12 shrink-0 flex-col items-center rounded-xl bg-amber-100 px-2 py-2 text-amber-950 dark:bg-amber-950 dark:text-amber-200"><span class="text-[10px] font-semibold uppercase tracking-widest">{{ $night->starts_at->setTimezone($night->timezone)->format('M') }}</span><span class="text-2xl font-semibold leading-tight">{{ $night->starts_at->setTimezone($night->timezone)->format('j') }}</span></div>
                        <div class="min-w-0 flex-1 space-y-2"><flux:heading level="3"><flux:link :href="route('game-nights.show', $night)" wire:navigate class="break-words">{{ $night->title }}</flux:link></flux:heading><flux:text size="sm" class="break-words">{{ $night->starts_at->setTimezone($night->timezone)->format('D · g:i A T') }} · {{ $night->timezone }}<br />{{ $night->group->name }}</flux:text><div class="flex flex-wrap gap-2"><flux:badge size="sm">{{ $this->overview['summaries'][$night->id]['availability'] }}</flux:badge><flux:badge size="sm">{{ __('You: :status', ['status' => $this->overview['summaries'][$night->id]['rsvp']]) }}</flux:badge></div></div>
                    </flux:card>
                @empty
                    <flux:card><flux:text>{{ __('No more upcoming nights yet. There’s always room for another plan.') }}</flux:text></flux:card>
                @endforelse
            </section>
    </div>
</section>
