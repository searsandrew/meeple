<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Notification settings')] class extends Component {
    public bool $emailReminders = true;
    public bool $emailUpdates = true;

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

        Flux::toast(variant: 'success', text: __('Notification preferences saved.'));
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Notification settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Notifications')" :subheading="__('Choose which game night emails you receive')">
        <form wire:submit="save" class="space-y-6">
            <flux:switch wire:model="emailReminders" :label="__('24-hour game night reminders')" :description="__('Get a reminder for dates you host or have confirmed you are attending. If you sign up within 24 hours of the start, we will remind you then.')" />
            <flux:switch wire:model="emailUpdates" :label="__('Event changes and cancellations')" :description="__('Get updates when the host changes or cancels dates you have been invited to, including dates you declined or are waitlisted for.')" />
            <flux:text>{{ __('Group invitations, game night invitations, and waitlist seat offers are still sent so you can respond to them.') }}</flux:text>
            <flux:button type="submit" variant="primary">{{ __('Save preferences') }}</flux:button>
        </form>
    </x-pages::settings.layout>
</section>
