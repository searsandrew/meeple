<?php

namespace App\Notifications;

use App\Actions\BuildGameNightCalendar;
use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GameNightInvited extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** @param list<int> $invitationIds */
    public function __construct(public array $invitationIds)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    /** @return Builder<GameNightInvitation> */
    private function pending(User $user): Builder
    {
        return GameNightInvitation::query()->whereKey($this->invitationIds)->whereBelongsTo($user)
            ->where('status', RsvpStatus::Invited)->whereHas('gameNight', function (Builder $query) use ($user): void {
                $query->visibleTo($user)->whereNull('canceled_at')->where('starts_at', '>', now());
            });
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $this->pending($notifiable)->exists();
    }

    public function toMail(User $notifiable): MailMessage
    {
        $invitations = $this->pending($notifiable)->with('gameNight.host')->get();
        $message = (new MailMessage)->subject(__('You are invited to game night'))
            ->line(trans_choice('You have an invitation to :count game night.|You have invitations to :count game nights.', $invitations->count()));
        foreach ($invitations->take(12) as $invitation) {
            $event = $invitation->gameNight;
            $message->line(__(':title on :date, hosted by :host.', [
                'title' => $event->title,
                'date' => $event->starts_at->setTimezone($event->timezone)->format('M j, Y · g:i A T').' '.$event->timezone,
                'host' => $event->host->name,
            ]));
            $message->line(__('Where: :location', ['location' => $event->location]));
        }
        if ($invitations->count() > 12) {
            $message->line(__('Open Meeple to see all :count invited dates.', ['count' => $invitations->count()]));
        }

        return $message->action(__('Choose your dates and RSVP'), $invitations->count() === 1
            ? route('game-nights.show', $invitations->first()->game_night_id) : route('game-nights.index'))
            ->attachData((new BuildGameNightCalendar)->build($invitations->map(fn (GameNightInvitation $invitation): GameNight => $invitation->gameNight)), 'game-nights.ics', ['mime' => 'text/calendar; charset=UTF-8'])
            ->line(__('Sign in to reserve a seat. Each date has its own RSVP, and full nights have a waitlist.'))
            ->line(__('This invitation and its calendar attachment do not reserve a seat. Check the event page for current availability.'))
            ->line(__('Invitation emails stay on so you can respond. [Manage optional emails](:url).', ['url' => route('notifications.edit')]));
    }
}
