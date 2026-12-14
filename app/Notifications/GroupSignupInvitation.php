<?php

namespace App\Notifications;

use App\Models\GroupJoinInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GroupSignupInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $invitationId;

    public string $groupName;

    public string $ownerName;

    public function __construct(GroupJoinInvitation $invitation, public string $token)
    {
        $this->invitationId = $invitation->id;
        $this->groupName = $invitation->group->name;
        $this->ownerName = $invitation->group->owner->name;
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $invitation = GroupJoinInvitation::forToken($this->token);

        return $invitation?->id === $this->invitationId && $invitation->available();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $deadline = GroupJoinInvitation::query()->findOrFail($this->invitationId)->expires_at->utc()->format('M j, Y · g:i A').' UTC';

        return (new MailMessage)
            ->subject(__('You’re invited to :group on Meeple', ['group' => $this->groupName]))
            ->line(__(':owner invited you to join :group for game nights.', ['owner' => $this->ownerName, 'group' => $this->groupName]))
            ->line(__('No account yet? This link will help you create one and automatically join the group. Already registered? Sign in to accept.'))
            ->action(__('Join the group'), route('group-invitations.show', $this->token))
            ->line(__('This invitation expires :deadline. If it expires, ask the host for a new link.', ['deadline' => $deadline]))
            ->line(__('After joining, choose an upcoming night in the group and RSVP. Joining the group does not reserve a seat at a game night.'))
            ->line(__('If you were not expecting this invitation, you can ignore it. No account or group membership is created until you accept.'));
    }
}
