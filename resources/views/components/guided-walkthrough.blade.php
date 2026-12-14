<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    public bool $show = false;

    public function boot(): void
    {
        abort_unless(Auth::check(), 403);
    }

    public function mount(): void
    {
        $this->show = Auth::user()->onboarding_step !== null;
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

    #[On('start-walkthrough')]
    public function restart(): void
    {
        $this->saveProgress(0);
        $this->show = true;
    }

    public function choose(string $track): void
    {
        Validator::make(['track' => $track], ['track' => ['required', Rule::in(['player', 'host'])]])->validate();
        $user = Auth::user();
        $user->onboarding_track = $track;
        $user->onboarding_step = 1;
        $user->save();
        unset($this->step, $this->hosting);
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
    }

    public function finish(string $destination = 'dashboard'): void
    {
        $route = match ($destination) {
            'groups' => 'groups.index',
            'nights' => 'game-nights.index',
            default => 'dashboard',
        };
        $this->dismiss();
        $this->redirectRoute($route, navigate: true);
    }

    private function saveProgress(?int $step): void
    {
        $user = Auth::user();
        $user->onboarding_step = $step;
        if ($step === null || $step === 0) {
            $user->onboarding_track = null;
        }
        $user->save();
        unset($this->step, $this->hosting);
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
            <div class="flex gap-2" aria-label="{{ __('Step :step of 4', ['step' => $this->step + 1]) }}">
                @for ($index = 0; $index < 4; $index++)<span @class(['h-1.5 flex-1 rounded-full', 'bg-teal-600 dark:bg-teal-300' => $index <= $this->step, 'bg-zinc-200 dark:bg-zinc-700' => $index > $this->step]) aria-hidden="true"></span>@endfor
            </div>
            <div aria-live="polite" class="space-y-4" wire:key="walkthrough-step-{{ $this->step }}">
                @if ($this->step === 0)
                    <flux:heading level="2" class="text-2xl! font-semibold!">{{ __('Good games start with your people.') }}</flux:heading>
                    <flux:text>{{ __('Let’s find your first step. How are you getting started?') }}</flux:text>
                    <div class="grid gap-3">
                        <flux:button wire:click="choose('player')" class="h-auto! justify-start! whitespace-normal! p-4! text-left!"><span><span class="block font-semibold">{{ __('I’m joining friends') }}</span><span class="mt-1 block text-sm font-normal text-zinc-500 dark:text-zinc-400">{{ __('Find your group, pick a night, and save your seat.') }}</span></span></flux:button>
                        <flux:button wire:click="choose('host')" class="h-auto! justify-start! whitespace-normal! p-4! text-left!"><span><span class="block font-semibold">{{ __('I’m bringing people together') }}</span><span class="mt-1 block text-sm font-normal text-zinc-500 dark:text-zinc-400">{{ __('Create a group and get your first game night on the calendar.') }}</span></span></flux:button>
                    </div>
                @elseif ($this->step === 1)
                    <flux:heading level="2" class="text-2xl! font-semibold!">{{ $this->hosting ? __('First, gather your group.') : __('Start with your group invitation.') }}</flux:heading>
                    <flux:text>{{ $this->hosting ? __('Open Groups to create your gaming circle. Add your friends directly, or invite anyone by email. They can create an account and join your group from the invitation link.') : __('Open Groups to find groups your friends added you to, or accept a pending invitation. Once you’re a member, you can see the group’s game nights. No group yet? Ask your host to add your account.') }}</flux:text>
                    <div class="rounded-2xl bg-teal-50 p-4 dark:bg-teal-950"><flux:heading>{{ __('Your people, in one place') }}</flux:heading><flux:text class="mt-2">{{ __('Use Friends to find players by name or their shared player code. Friends can be added to a group directly by its owner. If you receive a group invitation instead, accept it from Groups.') }}</flux:text></div>
                @elseif ($this->step === 2)
                    <flux:heading level="2" class="text-2xl! font-semibold!">{{ $this->hosting ? __('Put a date on the calendar.') : __('Pick your night. Reserve your seat.') }}</flux:heading>
                    <flux:text>{{ $this->hosting ? __('From your group, plan a night with a time, place, and total number of seats. Your seat is included. Repeat it monthly or weekly, then adjust individual dates as needed.') : __('Open Game nights to browse the calendar or agenda. You can RSVP to an invitation or any night marked Open to group. Reserve a seat when you’re ready to commit.') }}</flux:text>
                    <div class="rounded-2xl bg-amber-50 p-4 dark:bg-amber-950/40"><flux:heading>{{ $this->hosting ? __('Choose who can RSVP') : __('Full table? Join the waitlist.') }}</flux:heading><flux:text class="mt-2">{{ $this->hosting ? __('Open RSVPs to group members lets current and future members sign up without individual invites. Keep it invite-only for a smaller guest list. Send invitations when you want to email people.') : __('Seats are first come, first served. When a seat opens, the next person gets an email and up to 24 hours to accept, ending at the event’s start time.') }}</flux:text></div>
                    <flux:text size="sm">{{ __('On the night’s page, save a calendar invite, discuss plans, and coordinate snacks. You can manage reminder emails in Settings.') }}</flux:text>
                @else
                    <flux:heading level="2" class="text-2xl! font-semibold!">{{ __('Keep the good nights going.') }}</flux:heading>
                    <flux:text>{{ __('You’re ready to play. The rest is here whenever you need it.') }}</flux:text>
                    <div class="space-y-3 rounded-2xl bg-canvas p-4 dark:bg-zinc-900">
                        <div><flux:heading>{{ __('Build your game shelf') }}</flux:heading><flux:text size="sm">{{ __('Find My collection under More. Add games yourself or import your BoardGameGeek collection. A BGG account is optional.') }}</flux:text></div>
                        <div><flux:heading>{{ __('Remember the highlights') }}</flux:heading><flux:text size="sm">{{ __('Hosts can log plays, scores, and winners from the game night. Explore shared scorecard designs under More, and see friendly competition in group stats.') }}</flux:text></div>
                    </div>
                    <flux:text size="sm">{{ __('Reopen this guide anytime from your account menu → Getting started.') }}</flux:text>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                @if ($this->step > 0)<flux:button wire:click="previous" variant="ghost">{{ __('Back') }}</flux:button>@endif
                <flux:button wire:click="dismiss" variant="ghost">{{ __('Skip tour') }}</flux:button>
                @if ($this->step > 0 && $this->step < 3)<flux:button wire:click="next" variant="primary" class="ml-auto">{{ __('Next') }}</flux:button>
                @elseif ($this->step === 3)<flux:button wire:click="finish('groups')" variant="primary" class="ml-auto">{{ $this->hosting ? __('Let’s make a group') : __('Find my group') }}</flux:button>@endif
            </div>
        </div>
    </flux:modal>
    @endif
</div>
