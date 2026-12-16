<?php

namespace App\Notifications;

use App\Actions\BuildGameNightCalendar;
use App\Models\GameNight;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GameNightChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** @param array<int, int> $versions */
    public function __construct(public array $versions, public bool $canceled)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    /** @return Collection<int, GameNight> */
    private function events(User $user): Collection
    {
        return GameNight::query()->visibleTo($user)->whereKey(array_keys($this->versions))->with(['host', 'selectedGames'])->where(function (Builder $query): void {
            foreach ($this->versions as $id => $sequence) {
                $query->orWhere(fn (Builder $query) => $query->whereKey($id)->where('calendar_sequence', $sequence));
            }
        })->where('host_id', '!=', $user->id)
            ->when($this->canceled, fn (Builder $query) => $query->whereNotNull('canceled_at'), fn (Builder $query) => $query->whereNull('canceled_at'))
            ->whereHas('invitations', fn (Builder $query) => $query->whereBelongsTo($user)->where('status', '!=', RsvpStatus::Revoked))
            ->orderBy('starts_at')->orderBy('id')->get();
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $notifiable->fresh()?->email_game_night_updates && $this->events($notifiable)->isNotEmpty();
    }

    public function toMail(User $notifiable): MailMessage
    {
        $events = $this->events($notifiable);
        $message = (new MailMessage)->subject($this->canceled ? __('Game night dates canceled') : __('Game night details changed'))
            ->line($this->canceled ? __('The host canceled the following game night dates:') : __('The host updated the following game night dates. Please check the current details:'));
        foreach ($events as $event) {
            $message->line(__(':title — :when', ['title' => $event->title, 'when' => $event->starts_at->setTimezone($event->timezone)->format('D, M j, Y · g:i A T').' '.$event->timezone]));
            if (! $this->canceled) {
                $message->line(__('Where: :location', ['location' => $event->location]));
                if ($event->gameNames()) {
                    $message->line(__('Games: :games', ['games' => $event->gameNames()]));
                }
            }
        }

        $message->line($this->canceled ? __('These dates are canceled. You do not need to RSVP or decline. There is no need to release a seat for a canceled date.') : __('Review the new details, your RSVP, and any seat-offer deadline on the event page. If you can no longer attend, release your seat so someone else can join.'));

        return $message->action($this->canceled ? __('View canceled dates') : __('Review updated details'), $events->count() === 1 ? route('game-nights.show', $events->first()) : route('game-nights.index'))
            ->attachData((new BuildGameNightCalendar)->build($events), 'game-nights.ics', ['mime' => 'text/calendar; charset=UTF-8'])
            ->line(__('The attached calendar file contains the current details. Re-import it to update a saved date; downloads do not sync automatically.'))
            ->line(__('Choose whether to receive changes and cancellations in [notification settings](:url).', ['url' => route('notifications.edit')]));
    }
}
