<?php

use App\Actions\ManageGameNightComments;
use App\Models\GameNight;
use App\Models\GameNightComment;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    #[Locked]
    public int $gameNightId;
    #[Locked]
    public ?int $editingCommentId = null;
    public string $commentBody = '';
    public string $editBody = '';

    public function mount(GameNight $gameNight): void
    {
        $this->authorize('view', $gameNight);
        $this->gameNightId = $gameNight->id;
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $event = GameNight::query()->findOrFail($this->gameNightId);
        $this->authorize('view', $event);

        return $event;
    }

    /** @return LengthAwarePaginator<int, GameNightComment> */
    #[Computed]
    public function comments(): LengthAwarePaginator
    {
        return $this->gameNight->comments()->with('author')->latest('id')->paginate(15, pageName: 'commentsPage');
    }

    public function post(ManageGameNightComments $comments): void
    {
        $comments->create($this->gameNight, Auth::user(), $this->commentBody);
        $this->reset('commentBody');
        $this->resetPage('commentsPage');
        unset($this->comments);
        Flux::toast(variant: 'success', text: __('Comment posted.'));
    }

    public function edit(int $commentId): void
    {
        $comment = $this->gameNight->comments()->findOrFail($commentId);
        $this->authorize('update', $comment);
        $this->editingCommentId = $comment->id;
        $this->editBody = $comment->body;
        $this->resetValidation('editBody');
    }

    public function save(ManageGameNightComments $comments): void
    {
        abort_if($this->editingCommentId === null, 404);
        $comments->update($this->gameNight, Auth::user(), $this->editingCommentId, $this->editBody);
        $this->cancelEdit();
        unset($this->comments);
        Flux::toast(variant: 'success', text: __('Comment updated.'));
    }

    public function cancelEdit(): void
    {
        $this->reset('editingCommentId', 'editBody');
        $this->resetValidation('editBody');
    }

    public function remove(int $commentId, ManageGameNightComments $comments): void
    {
        $comments->delete($this->gameNight, Auth::user(), $commentId);
        if ($this->editingCommentId === $commentId) {
            $this->cancelEdit();
        }
        $this->resetPage('commentsPage');
        unset($this->comments);
        Flux::toast(text: __('Comment deleted.'));
    }

    #[On('game-night-updated')]
    public function refreshDiscussion(): void
    {
        unset($this->gameNight, $this->comments);
    }
}; ?>

<flux:card wire:poll.30s="refreshDiscussion" class="space-y-6">
    <div>
        <flux:heading size="lg" level="2">{{ __('Discussion') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Ask questions, plan the evening, or share how it went. This discussion is only for this date.') }}</flux:text>
    </div>

    @can('discuss', $this->gameNight)
        <form wire:submit="post" class="space-y-3">
            <flux:textarea wire:model="commentBody" :label="__('Add a comment')" placeholder="{{ __('Any games you would like to try?') }}" rows="3" maxlength="4000" required />
            <flux:button type="submit" variant="primary">{{ __('Post comment') }}</flux:button>
        </form>
    @else
        <flux:text>{{ __('This event is canceled. Discussion is read-only; you can still delete your own comments.') }}</flux:text>
    @endcan

    <div class="space-y-5">
        @forelse ($this->comments as $comment)
            <article wire:key="comment-{{ $comment->id }}" class="space-y-3 border-t border-zinc-200 pt-5 dark:border-zinc-700">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <flux:heading>{{ $comment->author?->name ?? __('Deleted account') }}</flux:heading>
                        <flux:text size="sm">{{ $comment->created_at->setTimezone($this->gameNight->timezone)->format('M j, Y · g:i A T') }} {{ $this->gameNight->timezone }}{{ $comment->edited_at ? ' · '.__('Edited') : '' }}</flux:text>
                    </div>
                    <div class="flex gap-2">
                        @can('update', $comment)
                            <flux:button size="sm" variant="ghost" wire:click="edit({{ $comment->id }})" :aria-label="__('Edit comment by :name', ['name' => $comment->author?->name ?? __('Deleted account')])">{{ __('Edit') }}</flux:button>
                        @endcan
                        @can('delete', $comment)
                            <flux:button size="sm" variant="ghost" wire:click="remove({{ $comment->id }})" wire:confirm="{{ __('Delete this comment?') }}" :aria-label="__('Delete comment by :name', ['name' => $comment->author?->name ?? __('Deleted account')])">{{ __('Delete') }}</flux:button>
                        @endcan
                    </div>
                </div>
                @if ($editingCommentId === $comment->id)
                    <form wire:submit="save" class="space-y-3">
                        <flux:textarea wire:model="editBody" :label="__('Edit comment')" rows="3" maxlength="4000" required />
                        <div class="flex gap-2">
                            <flux:button type="submit" variant="primary" size="sm">{{ __('Save comment') }}</flux:button>
                            <flux:button wire:click="cancelEdit" size="sm">{{ __('Discard changes') }}</flux:button>
                        </div>
                    </form>
                @else
                    <flux:text class="whitespace-pre-line break-words">{{ $comment->body }}</flux:text>
                @endif
            </article>
        @empty
            <flux:text>{{ __('No comments yet. Start the conversation.') }}</flux:text>
        @endforelse
    </div>
    <flux:pagination :paginator="$this->comments" />
</flux:card>
