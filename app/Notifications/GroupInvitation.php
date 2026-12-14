<?php

namespace App\Notifications;

use App\Models\GroupMembership;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GroupInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $membershipId;

    public string $groupName;

    public string $ownerName;

    public function __construct(GroupMembership $membership)
    {
        $this->membershipId = $membership->id;
        $this->groupName = $membership->group->name;
        $this->ownerName = $membership->group->owner->name;
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return GroupMembership::query()->whereKey($this->membershipId)
            ->whereBelongsTo($notifiable)->whereNull('accepted_at')->exists();
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('You have a gaming group invitation'))
            ->line(__(':owner invited you to join :group.', ['owner' => $this->ownerName, 'group' => $this->groupName]))
            ->action(__('Accept or decline group invitation'), route('groups.index'))
            ->line(__('Sign in to accept or decline. After accepting, choose a game night and RSVP separately. Joining a group does not reserve seats at game nights.'))
            ->line(__('Group invitations stay on so you can respond. [Manage optional emails](:url).', ['url' => route('notifications.edit')]));
    }
}
