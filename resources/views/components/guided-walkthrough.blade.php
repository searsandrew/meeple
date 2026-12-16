<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Actions\BrowseGameNights;
use App\Models\Group;
use App\Models\GameNight;
use App\Models\RsvpStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    public bool $show = false;
    public string $groupCode = '';

    public function boot(): void
    {
        abort_unless(Auth::check(), 403);
    }

    public function mount(): void
    {
        $this->show = Auth::user()->onboarding_step !== null;
        if ($this->show) {
            $routeGroup = request()->route('group');
            $this->groupCode = $routeGroup instanceof Group ? $routeGroup->public_code : (string) session('onboarding_group', '');
            $this->selectAvailableGroup();
        }
    }

    #[Computed]
    public function step(): int
    {
        return Auth::user()->onboarding_step ?? 0;
    }

    #[Computed]
    public function hosting(): bool
    {
        return Auth::user()->onboarding_track === 'host';
    }

    /** @return Collection<int, Group> */
    #[Computed]
    public function groups(): Collection
    {
        return Group::query()->where(function (Builder $query): void {
            $query->where('owner_id', Auth::id());
            if (! $this->hosting) {
                $query->orWhereHas('memberships', fn (Builder $query) => $query->where('user_id', Auth::id())->whereNotNull('accepted_at'));
            }
        })->orderBy('name')->orderBy('id')->get();
    }

    #[Computed]
    public function group(): ?Group
    {
        return $this->groups->firstWhere('public_code', $this->groupCode);
    }

    /** @return Collection<int, GameNight> */
    #[Computed]
    public function upcomingNights(): Collection
    {
        if ($this->group === null) {
            return new Collection;
        }

        return app(BrowseGameNights::class)->query(Auth::user(), (string) $this->group->id)
            ->whereNull('canceled_at')->where('starts_at', '>', now())
            ->where(function (Builder $query): void {
                $query->where('host_id', Auth::id())
                    ->orWhere(fn (Builder $query) => $query->where('open_to_group', true)->whereDoesntHave('invitations', fn (Builder $query) => $query->where('user_id', Auth::id())->where('status', RsvpStatus::Revoked)))
                    ->orWhereHas('invitations', fn (Builder $query) => $query->where('user_id', Auth::id())->where('status', '!=', RsvpStatus::Revoked));
            })->orderBy('starts_at')->orderBy('id')->limit(3)->get();
    }

    public function updatedGroupCode(): void
    {
        unset($this->group, $this->upcomingNights);
        $this->selectAvailableGroup();
        if ($this->group !== null) {
            session()->put('onboarding_group', $this->group->public_code);
        } else {
            session()->forget('onboarding_group');
        }
    }

    private function selectAvailableGroup(): void
    {
        if ($this->group === null) {
            $this->groupCode = $this->groups->first()?->public_code ?? '';
            unset($this->group, $this->upcomingNights);
        }
    }

    #[On('start-walkthrough')]
    public function restart(): void
    {
        $this->saveProgress(0);
        $this->show = true;
        $this->selectAvailableGroup();
    }

    public function choose(string $track): void
    {
        Validator::make(['track' => $track], ['track' => ['required', Rule::in(['player', 'host'])]])->validate();
        $user = Auth::user();
        $user->onboarding_track = $track;
        $user->onboarding_step = 1;
        $user->save();
        unset($this->step, $this->hosting, $this->groups, $this->group, $this->upcomingNights);
        $this->selectAvailableGroup();
    }

    public function next(): void
    {
        if (Auth::user()->onboarding_step !== null && $this->step > 0) {
            $this->saveProgress(min(3, $this->step + 1));
        }
    }

    public function previous(): void
    {
        if (Auth::user()->onboarding_step !== null) {
            $this->saveProgress(max(0, $this->step - 1));
        }
    }

    public function dismiss(): void
    {
        $this->saveProgress(null);
        $this->show = false;
        session()->forget('onboarding_group');
    }

    public function finish(string $destination = 'dashboard'): void
    {
        $group = $this->group;
        $url = match ($destination) {
            'groups' => route('groups.index'),
            'nights' => route('game-nights.index'),
            'group' => $group ? route('groups.show', $group) : route('groups.index'),
            'plan' => $this->hosting && $group ? route('game-nights.create', $group) : route('groups.index'),
            default => route('dashboard'),
        };
        $this->dismiss();
        $this->redirect($url, navigate: true);
    }

    public function openNight(int $nightId): void
    {
        $night = $this->upcomingNights->firstWhere('id', $nightId);
        abort_if($night === null, 404);
        $this->dismiss();
        $this->redirectRoute('game-nights.show', ['gameNight' => $night], navigate: true);
    }

    private function saveProgress(?int $step): void
    {
        $user = Auth::user();
        $user->onboarding_step = $step;
        if ($step === null || $step === 0) {
            $user->onboarding_track = null;
        }
        $user->save();
        unset($this->step, $this->hosting, $this->groups, $this->group, $this->upcomingNights);
    }
}; ?>

<div>
    @if ($show)
    <flux:modal name="getting-started" wire:model="show" @close="dismiss" :dismissible="false" class="w-[calc(100%-2rem)] min-w-0! max-w-xl! rounded-3xl! p-5! sm:p-8!">
        <div class="space-y-6">
            <div class="flex items-center gap-3 pr-6">
                <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-teal-800 text-white"><x-app-logo-icon class="size-6" /></span>
                <div><p class="text-xs font-semibold uppercase tracking-widest text-teal-700 dark:text-teal-300">{{ __('A seat at the table') }}</p><flux:text size="sm">{{ __('Your quick guide to Meeple') }}</flux:text></div>
            </div>
            @if ($this->step > 0)
                <div class="space-y-2" role="progressbar" aria-valuemin="1" aria-valuemax="3" aria-valuenow="{{ $this->step }}" aria-label="{{ __('Getting started') }}">
                    <flux:text size="sm">{{ __('Step :step of 3 · :path', ['step' => $this->step, 'path' => $this->hosting ? __('Hosting a night') : __('Joining friends')]) }}</flux:text>
                    <div class="flex gap-2" aria-hidden="true">@for ($index = 1; $index <= 3; $index++)<span @class(['h-1.5 flex-1 rounded-full', 'bg-teal-600 dark:bg-teal-300' => $index <= $this->step, 'bg-zinc-200 dark:bg-zinc-700' => $index > $this->step])></span>@endfor</div>
                </div>
            @endif
            <div aria-live="polite" class="space-y-4" wire:key="walkthrough-step-{{ $this->step }}">
                @if ($this->step === 0)
                    <x-modal-heading class="text-2xl! font-semibold!">{{ __('Good games start with your people.') }}</x-modal-heading>
                    <flux:text>{{ __('Let’s find your first step. How are you getting started?') }}</flux:text>
                    <div class="grid gap-3">
                        <flux:button wire:click="choose('player')" class="h-auto! justify-start! whitespace-normal! p-4! text-left!"><span><span class="block font-semibold">{{ __('I’m joining friends') }}</span><span class="mt-1 block text-sm font-normal text-zinc-500 dark:text-zinc-400">{{ __('Find your group, pick a night, and save your seat.') }}</span></span></flux:button>
                        <flux:button wire:click="choose('host')" class="h-auto! justify-start! whitespace-normal! p-4! text-left!"><span><span class="block font-semibold">{{ __('I’m bringing people together') }}</span><span class="mt-1 block text-sm font-normal text-zinc-500 dark:text-zinc-400">{{ __('Create a group and get your first game night on the calendar.') }}</span></span></flux:button>
                    </div>
                @elseif ($this->step === 1)
                    <x-modal-heading class="text-2xl! font-semibold!">{{ $this->hosting ? __('First, gather your group.') : ($this->group ? __('You’re part of :group.', ['group' => $this->group->name]) : __('Start with your group invitation.')) }}</x-modal-heading>
                    @if ($this->groups->count() > 1)
                        <flux:select wire:model.live="groupCode" :label="$this->hosting ? __('Your hosting group') : __('Your group')">
                            @foreach ($this->groups as $group)<flux:select.option :value="$group->public_code" wire:key="tour-group-{{ $group->public_code }}">{{ $group->name }}</flux:select.option>@endforeach
                        </flux:select>
                    @endif
                    @if ($this->hosting)
                        <flux:text>{{ $this->group ? __('Your group is ready. Open it and use Add players to bring your friends to the table.') : __('Create a group for the people you want to play with. You’ll be its owner and first member.') }}</flux:text>
                        <div class="rounded-2xl bg-teal-50 p-4 dark:bg-teal-950"><flux:heading>{{ __('Invite your people') }}</flux:heading><flux:text class="mt-2">{{ __('Add an accepted friend directly, or invite someone by email. New players can create an account and join your group from that link.') }}</flux:text></div>
                        <flux:button wire:click="finish('group')" class="min-h-11 w-full">{{ $this->group ? __('Open group & add players') : __('Create my group') }}</flux:button>
                    @elseif ($this->group)
                        <flux:callout variant="success"><flux:callout.heading>{{ __('Your membership is active') }}</flux:callout.heading><flux:callout.text>{{ __('There’s no group invitation left to accept. Joining the group has not reserved a seat at a game night.') }}</flux:callout.text></flux:callout>
                        <flux:text>{{ __('Next, pick a date that works for you and RSVP. You can come back for other dates later.') }}</flux:text>
                    @else
                        <flux:text>{{ __('Open Groups to accept a pending invitation or find a group your friends added you to. If you don’t have a group yet, ask your host to invite your email.') }}</flux:text>
                        <flux:button wire:click="finish('groups')" class="min-h-11 w-full">{{ __('Review my groups & invitations') }}</flux:button>
                    @endif
                @elseif ($this->step === 2)
                    <x-modal-heading class="text-2xl! font-semibold!">{{ $this->hosting ? __('Put a date on the calendar.') : __('Pick your night. Reserve your seat.') }}</x-modal-heading>
                    @if ($this->hosting)
                        <flux:text>{{ __('Choose a time, place, and total number of seats. Your host seat is included. Repeat monthly or weekly, then edit or cancel individual dates as needed.') }}</flux:text>
                        <div class="rounded-2xl bg-amber-50 p-4 dark:bg-amber-950/40"><flux:heading>{{ __('Choose who can RSVP') }}</flux:heading><flux:text class="mt-2">{{ __('Open the night to your group so current and future members can sign up. Use invite-only for a smaller guest list. Send invitations when you want to notify people by email.') }}</flux:text></div>
                    @else
                        <flux:text>{{ __('Each date has its own RSVP. Open a night and choose Reserve my seat when you’re ready to commit. An email invitation or calendar download does not reserve a seat.') }}</flux:text>
                        <div class="rounded-2xl bg-amber-50 p-4 dark:bg-amber-950/40"><flux:heading>{{ __('Full table? Join the waitlist.') }}</flux:heading><flux:text class="mt-2">{{ __('A waitlist place is not a reserved seat. We’ll email you when a seat is held for you. Accept within 24 hours, or before the night starts if sooner; otherwise it passes to the next person.') }}</flux:text></div>
                    @endif
                @else
                    <x-modal-heading class="text-2xl! font-semibold!">{{ $this->hosting ? __('Bring your first night together.') : __('Find your next game night.') }}</x-modal-heading>
                    @if ($this->hosting)
                        <ol class="list-decimal space-y-3 pl-5 text-sm text-zinc-600 dark:text-zinc-300">
                            <li>{{ __('Create your group and add or invite players.') }}</li>
                            <li>{{ __('Plan your first date, or a repeating schedule.') }}</li>
                            <li>{{ __('Send invitations from Host controls. Players choose their dates and reserve their own seats.') }}</li>
                        </ol>
                        <flux:text>{{ __('You can coordinate food and discuss plans on the night’s page once it’s scheduled.') }}</flux:text>
                    @else
                        @forelse ($this->upcomingNights as $night)
                            @php($summary = app(BrowseGameNights::class)->summary($night, auth()->user()))
                            <div class="space-y-3 rounded-2xl border border-zinc-200 p-4 dark:border-zinc-700" wire:key="tour-night-{{ $night->id }}">
                                <flux:heading level="3" class="break-words">{{ $night->title }}</flux:heading>
                                <flux:text size="sm">{{ $night->starts_at->setTimezone($night->timezone)->format('D, M j · g:i A T') }} {{ $night->timezone }}</flux:text>
                                <div class="flex flex-wrap gap-2"><flux:badge size="sm">{{ $summary['availability'] }}</flux:badge><flux:badge size="sm">{{ $summary['rsvp'] }}</flux:badge></div>
                                @if ($summary['rsvp'] === RsvpStatus::Going->label())<flux:text size="sm">{{ __('Your seat is already reserved. You can review the plan or release your seat on the event page.') }}</flux:text>
                                @elseif ($summary['rsvp'] === RsvpStatus::Waitlisted->label())<flux:text size="sm">{{ __('You’re on the waitlist. Watch for a seat-offer email; you still need to accept when one arrives.') }}</flux:text>
                                @elseif ($summary['rsvp'] === RsvpStatus::Offered->label())<flux:text size="sm">{{ __('A seat is held for you. Open this night to check the deadline and accept or decline.') }}</flux:text>@endif
                                <flux:button wire:click="openNight({{ $night->id }})" variant="primary" class="min-h-11 w-full" :aria-label="__('Open :title', ['title' => $night->title])">{{ __('View night & RSVP') }}</flux:button>
                            </div>
                        @empty
                            <flux:callout><flux:callout.heading>{{ __('No nights to RSVP to yet') }}</flux:callout.heading><flux:callout.text>{{ __('Check your group for upcoming dates. Invite-only nights need a separate invitation from the host; group-open nights do not.') }}</flux:callout.text></flux:callout>
                        @endforelse
                    @endif
                    <flux:text size="sm">{{ __('Skip anytime. Reopen this guide from your account menu → Getting started.') }}</flux:text>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                @if ($this->step > 0)<flux:button wire:click="previous" variant="ghost">{{ __('Back') }}</flux:button>@endif
                <flux:button wire:click="dismiss" variant="ghost">{{ __('Skip tour') }}</flux:button>
                @if ($this->step > 0 && $this->step < 3)<flux:button wire:click="next" variant="primary" class="ml-auto">{{ __('Next') }}</flux:button>
                @elseif ($this->step === 3)
                    <flux:button wire:click="finish('{{ $this->hosting ? ($this->group ? 'plan' : 'groups') : 'group' }}')" variant="{{ $this->hosting || $this->upcomingNights->isEmpty() ? 'primary' : 'ghost' }}" class="ml-auto min-h-11 whitespace-normal!">{{ $this->hosting ? ($this->group ? __('Plan a game night') : __('Let’s make a group')) : ($this->group ? __('Open my group') : __('Find my group')) }}</flux:button>
                @endif
            </div>
        </div>
    </flux:modal>
    @endif
</div>
