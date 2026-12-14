<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Computed;
use Livewire\Component;

new #[Title('Notification settings')] class extends Component {
    public bool $emailReminders = true;
    public bool $emailUpdates = true;
    #[Locked]
    public bool $saved = false;

    public function mount(): void
    {
        $this->emailReminders = Auth::user()->email_game_night_reminders;
        $this->emailUpdates = Auth::user()->email_game_night_updates;
    }

    public function save(): void
    {
        $this->validate(['emailReminders' => ['boolean'], 'emailUpdates' => ['boolean']]);
        $user = Auth::user();
        $user->email_game_night_reminders = $this->emailReminders;
        $user->email_game_night_updates = $this->emailUpdates;
        $user->save();
        $this->saved = true;

        Flux::toast(variant: 'success', text: __('Notification preferences saved.'));
    }

    public function updated(): void
    {
        $this->saved = false;
    }

    #[Computed]
    public function hasUnsavedChanges(): bool
    {
        return $this->emailReminders !== Auth::user()->email_game_night_reminders
            || $this->emailUpdates !== Auth::user()->email_game_night_updates;
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Notification settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Notifications')" :subheading="__('Know what needs a reply and choose your optional emails')">
        <form wire:submit="save" class="space-y-6">
            <flux:callout color="teal"><flux:callout.heading>{{ __('Delivered to your account email') }}</flux:callout.heading><flux:callout.text><span class="break-all">{{ auth()->user()->email }}</span> · <flux:link :href="route('profile.edit')" wire:navigate>{{ __('Change email') }}</flux:link></flux:callout.text></flux:callout>
            <div><flux:heading level="2">{{ __('Optional emails') }}</flux:heading><flux:text class="mt-2">{{ __('These preferences apply to all your groups and take effect when an email is sent, including emails already queued.') }}</flux:text></div>
            <flux:switch wire:model.live="emailReminders" :label="__('24-hour game night reminders')" :description="__('Get a reminder for dates you host or have confirmed you are attending. If you sign up within 24 hours of the start, we will remind you then.')" />
            <flux:switch wire:model.live="emailUpdates" :label="__('Event changes and cancellations')" :description="__('Get updates when the host changes or cancels dates you have been invited to, including dates you declined or are waitlisted for.')" />
            @if ($this->hasUnsavedChanges)<flux:text role="status">{{ __('You have unsaved changes. Save preferences to apply them.') }}</flux:text>@endif
            @if ($saved)<flux:callout variant="success" role="status"><flux:callout.text>{{ __('Notification preferences saved.') }}</flux:callout.text></flux:callout>@endif
            <flux:button type="submit" variant="primary" class="min-h-11 w-full sm:w-auto">{{ __('Save preferences') }}</flux:button>
            <flux:text wire:loading wire:target="save" role="status">{{ __('Saving preferences…') }}</flux:text>
        </form>
        <section class="mt-8 space-y-4 border-t border-zinc-200 pt-6 dark:border-zinc-700" aria-labelledby="always-sent-heading">
            <flux:heading level="2" id="always-sent-heading">{{ __('Always sent') }}</flux:heading>
            <flux:text>{{ __('These account and invitation emails stay on, even when optional emails are off.') }}</flux:text>
            <dl class="space-y-4 text-sm text-zinc-600 dark:text-zinc-300">
                <div><dt class="font-medium text-zinc-900 dark:text-white">{{ __('Group invitations and membership notices') }}</dt><dd class="mt-1">{{ __('An invitation needs acceptance. When an accepted friend adds you directly, you are already a member. Neither reserves a game-night seat.') }}</dd></div>
                <div><dt class="font-medium text-zinc-900 dark:text-white">{{ __('Game night invitations') }}</dt><dd class="mt-1">{{ __('Choose your dates and RSVP. Opening an email or adding a date to your calendar does not reserve a seat.') }}</dd></div>
                <div><dt class="font-medium text-zinc-900 dark:text-white">{{ __('Waitlist seat offers') }}</dt><dd class="mt-1">{{ __('We email you when a seat is held for you. Accept on the event page within 24 hours, or before the event starts if sooner. Otherwise it passes to the next person.') }}</dd></div>
                <div><dt class="font-medium text-zinc-900 dark:text-white">{{ __('Account security') }}</dt><dd class="mt-1">{{ __('Password resets and email verification help you keep access to your account.') }}</dd></div>
            </dl>
        </section>
    </x-pages::settings.layout>
</section>
