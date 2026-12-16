<?php

namespace App\Notifications;

use App\Models\GameNightInvitation;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WaitlistSeatOffered extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public int $invitationId, public string $offerToken)
    {
        $this->afterCommit();
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return GameNightInvitation::query()->whereKey($this->invitationId)->whereBelongsTo($notifiable)
            ->where('status', RsvpStatus::Offered)->where('offer_token', $this->offerToken)->where('offer_expires_at', '>', now())
            ->whereHas('gameNight', function (Builder $query) use ($notifiable): void {
                $query->visibleTo($notifiable)->whereNull('canceled_at')->where('starts_at', '>', now());
            })->exists();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $invitation = GameNightInvitation::query()->with('gameNight')->findOrFail($this->invitationId);
        $event = $invitation->gameNight;

        return (new MailMessage)->subject(__('A game night seat is available for you'))
            ->line(__('A seat is being held for you at :title.', ['title' => $event->title]))
            ->line(__('When: :when', ['when' => $event->starts_at->setTimezone($event->timezone)->format('D, M j, Y · g:i A T').' '.$event->timezone]))
            ->line(__('Where: :location', ['location' => $event->location]))
            ->line(__('Accept by :deadline, or the seat will be offered to the next person.', [
                'deadline' => $invitation->offer_expires_at?->setTimezone($event->timezone)->format('M j, Y · g:i A T').' '.$event->timezone,
            ]))
            ->action(__('Accept or decline your seat'), route('game-nights.show', $event))
            ->line(__('Opening this email does not accept the offer. Sign in and confirm on the event page.'))
            ->line(__('Offers last up to 24 hours and never beyond the event start. If this offer has expired, you can rejoin the waitlist from the event page.'))
            ->line(__('Seat-offer emails stay on so you can respond. [Manage optional emails](:url).', ['url' => route('notifications.edit')]));
    }
}
