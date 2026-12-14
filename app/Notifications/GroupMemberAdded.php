<?php

namespace App\Notifications;

use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GroupMemberAdded extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $membershipId;

    public int $groupId;

    public string $groupName;

    public string $ownerName;

    public function __construct(GroupMembership $membership)
    {
        $this->membershipId = $membership->id;
        $this->groupId = $membership->group_id;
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
        return GroupMembership::query()->whereKey($this->membershipId)->where('group_id', $this->groupId)
            ->whereBelongsTo($notifiable)->whereNotNull('accepted_at')->exists();
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('You were added to a gaming group'))
            ->line(__(':owner added you to :group.', ['owner' => $this->ownerName, 'group' => $this->groupName]))
            ->line(__('You are already a member—there is no invitation to accept.'))
            ->action(__('Find your group’s game nights'), route('groups.show', Group::query()->findOrFail($this->groupId)))
            ->line(__('Joining a group does not reserve a seat at game nights. Open the group’s game nights to RSVP.'))
            ->line(__('You can leave at any time from the group’s page.'))
            ->line(__('Group membership notices stay on. [Manage optional emails](:url).', ['url' => route('notifications.edit')]));
    }
}
