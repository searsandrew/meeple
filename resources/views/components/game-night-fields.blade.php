@props(['future' => false, 'groupId', 'gameNightId' => null, 'timezone' => 'America/Chicago'])

<div class="space-y-5">
    <flux:input wire:model="form.title" :label="__('Game night title')" placeholder="{{ __('Third Saturday games') }}" maxlength="150" required />
    <flux:textarea wire:model="form.description" :label="__('Description (optional)')" rows="3" maxlength="5000" />
    <flux:input wire:model="form.location" :label="__('Location')" maxlength="255" required />
    <livewire:game-picker wire:model.live="form.gameIds" :group-id="$groupId" :game-night-id="$gameNightId" />
    <flux:error name="form.gameIds" />
    <flux:error name="form.gameIds.*" />
    <flux:textarea wire:model="form.games" :label="__('Other games / manual entry (optional)')" :description="__('Enter up to 20 games, one per line (255 characters each). Saving the event also adds these names to your owned library. You can decide later.')" rows="3" maxlength="2000" />

    @unless ($future)
        <flux:date-picker wire:model.live="form.date" :label="__('Date')" selectable-header with-today />
    @else
        <flux:callout>
            <flux:callout.text>{{ __('This updates shared details and local times on this and future dates. Existing dates stay in place; customized and canceled dates are preserved. To move a date, edit that date individually.') }}</flux:callout.text>
        </flux:callout>
    @endunless

    <div class="grid gap-5 sm:grid-cols-2">
        <flux:time-picker wire:model="form.startTime" :label="__('Start time (:timezone)', ['timezone' => $timezone])" />
        <flux:time-picker wire:model="form.endTime" :label="__('End time (:timezone)', ['timezone' => $timezone])" />
    </div>
    <flux:checkbox wire:model="form.endsNextDay" :label="__('Ends the next day')" />
    <flux:select wire:model.live="form.timezone" :label="__('Event timezone')" variant="listbox" searchable>
        @foreach (DateTimeZone::listIdentifiers() as $timezone)
            <flux:select.option :value="$timezone" wire:key="timezone-{{ $timezone }}">{{ str_replace('_', ' ', $timezone) }}</flux:select.option>
        @endforeach
    </flux:select>
    <div class="space-y-3 rounded-xl border border-teal-900/10 bg-teal-50 p-4 dark:border-zinc-700 dark:bg-teal-950">
        <flux:heading level="3">{{ __('Who can RSVP?') }}</flux:heading>
        <flux:checkbox wire:model="form.openToGroup" :label="__('Open RSVPs to group members')" :description="__('Accepted members, including new members, can reserve seats or join the waitlist without a separate invitation. Leave unchecked for invite-only RSVPs.')" />
        <flux:text size="sm">{{ __('This stays private to the group. Turning it off keeps existing RSVPs and invitations valid.') }}</flux:text>
    </div>
    <flux:input wire:model="form.capacity" :label="__('Total seats, including you')" :description="__('One seat is reserved for you as the host.')" type="number" min="1" max="100" required />
</div>
