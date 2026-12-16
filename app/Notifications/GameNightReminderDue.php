<?php

namespace App\Notifications;

use App\Actions\BuildGameNightCalendar;
use App\Models\GameNightReminder;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Gate;

class GameNightReminderDue extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public int $reminderId)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        $reminder = GameNightReminder::query()->whereKey($this->reminderId)->whereBelongsTo($notifiable)->with('gameNight')->first();
        if (! $reminder || ! $notifiable->fresh()?->email_game_night_reminders) {
            return false;
        }
        $event = $reminder->gameNight;

        return $event !== null && $event->canceled_at === null && $event->starts_at->gt(now()) && $event->starts_at->lte(now()->addHours(24))
            && $event->starts_at->eq($reminder->starts_at) && Gate::forUser($notifiable)->allows('view', $event)
            && ($event->host_id === $notifiable->id || $event->invitations()->whereBelongsTo($notifiable)->where('status', RsvpStatus::Going)->exists());
    }

    public function toMail(User $notifiable): MailMessage
    {
        $event = GameNightReminder::query()->with('gameNight.host')->findOrFail($this->reminderId)->gameNight;

        return (new MailMessage)->subject(__('Your game night is coming up'))
            ->line(__(':title starts within the next 24 hours.', ['title' => $event->title]))
            ->line(__('When: :when', ['when' => $event->starts_at->setTimezone($event->timezone)->format('l, M j, Y · g:i A T').' '.$event->timezone]))
            ->line(__('Where: :location', ['location' => $event->location]))
            ->line(__('Hosted by :host', ['host' => $event->host->name]))
            ->action(__('View game night'), route('game-nights.show', $event))
            ->attachData((new BuildGameNightCalendar)->build([$event]), 'game-night.ics', ['mime' => 'text/calendar; charset=UTF-8'])
            ->line($event->host_id === $notifiable->id ? __('Your host seat is reserved.') : __('Your seat is reserved. If you can no longer attend, release it on the event page so someone else can join.'))
            ->line(__('You can turn off reminders in [notification settings](:url).', ['url' => route('notifications.edit')]));
    }
}
