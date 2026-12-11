<?php

use App\Actions\ManageFriendships;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Friends')] class extends Component {
    use WithPagination;

    public string $searchTerm = '';
    #[Locked]
    public string $searchQuery = '';
    public string $view = 'friends';

    public function updatedView(): void
    {
        $this->resetPage();
    }

    public function search(): void
    {
        $this->searchTerm = trim($this->searchTerm);
        $this->validate(['searchTerm' => ['required', 'string', 'max:100']]);
        if (mb_strlen($this->searchTerm) < 3 && ! preg_match('/^#[1-9][0-9]{0,14}$/', $this->searchTerm)) {
            throw ValidationException::withMessages(['searchTerm' => __('Enter at least 3 characters of a name, or a player number such as #42.')]);
        }
        $key = 'friend-search:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, 30)) {
            throw ValidationException::withMessages(['searchTerm' => __('Please wait a minute before searching again.')]);
        }
        RateLimiter::hit($key, 60);
        $this->searchQuery = $this->searchTerm;
        $this->resetPage('searchPage');
        unset($this->searchResults, $this->searchStates);
    }

    #[Computed]
    public function searchResults(): LengthAwarePaginator
    {
        $query = User::query()->select(['id', 'name'])->whereNot('id', Auth::id())->whereNotNull('email_verified_at');
        if ($this->searchQuery === '') {
            $query->whereRaw('1 = 0');
        } elseif (preg_match('/^#([1-9][0-9]{0,14})$/', $this->searchQuery, $match)) {
            $query->whereKey((int) $match[1]);
        } else {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $this->searchQuery);
            $query->whereRaw("name LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
        }

        return $query->orderBy('name')->orderBy('id')->paginate(15, pageName: 'searchPage');
    }

    #[Computed]
    public function searchStates(): array
    {
        $ids = $this->searchResults->getCollection()->modelKeys();
        $states = [];
        $relationships = Auth::user()->friendships()->where(fn (Builder $query) => $query->whereIn('user_id', $ids)->orWhereIn('friend_id', $ids))->get();
        foreach ($relationships as $friendship) {
            $otherId = $friendship->user_id === Auth::id() ? $friendship->friend_id : $friendship->user_id;
            $states[$otherId] = $friendship->accepted_at !== null ? __('Friends') : ($friendship->requested_by === Auth::id() ? __('Request sent') : __('Incoming request'));
        }

        return $states;
    }

    #[Computed]
    public function relationships(): LengthAwarePaginator
    {
        $query = Auth::user()->friendships()->with(['firstUser:id,name', 'secondUser:id,name']);
        if (in_array($this->view, ['incoming', 'outgoing'], true)) {
            $query->whereNull('accepted_at')->where('requested_by', $this->view === 'outgoing' ? '=' : '!=', Auth::id());
        } else {
            $query->whereNotNull('accepted_at');
        }

        return $query->latest('id')->paginate(20);
    }

    #[Computed]
    public function incomingCount(): int
    {
        return Auth::user()->friendships()->whereNull('accepted_at')->where('requested_by', '!=', Auth::id())->count();
    }

    public function sendRequest(int $userId, ManageFriendships $friendships): void
    {
        $friendships->request(Auth::user(), $userId);
        $this->refreshLists();
        Flux::toast(text: __('Friend request sent. They can respond from their Friends page.'));
    }

    public function accept(int $friendshipId, ManageFriendships $friendships): void
    {
        $friendships->accept(Auth::user(), $friendshipId);
        $this->refreshLists();
        Flux::toast(text: __('Friend request accepted.'));
    }

    public function decline(int $friendshipId, ManageFriendships $friendships): void
    {
        $friendships->decline(Auth::user(), $friendshipId);
        $this->refreshLists();
        Flux::toast(text: __('Friend request declined.'));
    }

    public function cancel(int $friendshipId, ManageFriendships $friendships): void
    {
        $friendships->cancel(Auth::user(), $friendshipId);
        $this->refreshLists();
        Flux::toast(text: __('Friend request canceled.'));
    }

    public function remove(int $friendshipId, ManageFriendships $friendships): void
    {
        $friendships->remove(Auth::user(), $friendshipId);
        $this->refreshLists();
        Flux::toast(text: __('Friend removed. Your group memberships have not changed.'));
    }

    protected function refreshLists(): void
    {
        unset($this->relationships, $this->searchStates, $this->incomingCount);
        $this->resetPage();
        $this->resetValidation();
    }
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <div class="space-y-2">
        <flux:heading size="xl" level="1">{{ __('Friends') }}</flux:heading>
        <flux:text>{{ __('Your player number is #:number. Share it with a friend to help them find you.', ['number' => auth()->id()]) }}</flux:text>
        <flux:text>{{ __('Find players by name or player number. Email addresses stay private. Requests appear here; both players must agree to become friends.') }}</flux:text>
    </div>
    <flux:error name="friendship" />
    <flux:card class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3"><flux:heading size="lg" level="2">{{ __('Your connections') }}</flux:heading><flux:link :href="route('groups.index')" wire:navigate>{{ __('Manage gaming groups') }}</flux:link></div>
        <flux:select wire:model.live="view" :label="__('Show connections')"><flux:select.option value="friends">{{ __('Friends') }}</flux:select.option><flux:select.option value="incoming">{{ __('Incoming requests (:count)', ['count' => $this->incomingCount]) }}</flux:select.option><flux:select.option value="outgoing">{{ __('Sent requests') }}</flux:select.option></flux:select>
        <flux:text>{{ __('Invite accepted friends from a group’s page. Removing a friendship does not remove either player from existing groups.') }}</flux:text>
        @forelse ($this->relationships as $relationship)
            @php($other = $relationship->user_id === auth()->id() ? $relationship->secondUser : $relationship->firstUser)
            <div wire:key="friendship-{{ $relationship->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="min-w-0"><flux:heading class="break-words">{{ $other->name }}</flux:heading><flux:text>#{{ $other->id }}</flux:text></div>
                <div class="flex flex-wrap gap-2">
                    @if ($relationship->accepted_at)
                        <flux:button wire:click="remove({{ $relationship->id }})" wire:confirm="{{ __('Remove this friendship? Group memberships will stay unchanged.') }}">{{ __('Remove friend') }}</flux:button>
                    @elseif ($relationship->requested_by === auth()->id())
                        <flux:badge>{{ __('Awaiting response') }}</flux:badge><flux:button wire:click="cancel({{ $relationship->id }})">{{ __('Cancel request') }}</flux:button>
                    @else
                        <flux:button wire:click="accept({{ $relationship->id }})" variant="primary">{{ __('Accept request') }}</flux:button><flux:button wire:click="decline({{ $relationship->id }})">{{ __('Decline request') }}</flux:button>
                    @endif
                </div>
            </div>
        @empty
            <flux:text>{{ $view === 'incoming' ? __('No incoming requests.') : ($view === 'outgoing' ? __('No sent requests.') : __('No friends yet. Find your gaming friends below.')) }}</flux:text>
        @endforelse
        {{ $this->relationships->links() }}
    </flux:card>
    <flux:card class="space-y-5">
        <flux:heading size="lg" level="2">{{ __('Find players') }}</flux:heading>
        <form wire:submit="search" class="space-y-3"><flux:input wire:model="searchTerm" :label="__('Player name or #number')" :description="__('Use at least 3 characters of their name, or their exact player number.')" maxlength="100" /><flux:button type="submit" variant="primary">{{ __('Search players') }}</flux:button></form>
        @if ($searchQuery !== '')
            @forelse ($this->searchResults as $player)
                <div wire:key="found-player-{{ $player->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="min-w-0"><flux:heading class="break-words">{{ $player->name }}</flux:heading><flux:text>#{{ $player->id }}</flux:text></div>
                    @if (isset($this->searchStates[$player->id]))<flux:badge>{{ $this->searchStates[$player->id] }}</flux:badge>@else<flux:button wire:click="sendRequest({{ $player->id }})">{{ __('Send friend request') }}</flux:button>@endif
                </div>
            @empty
                <flux:text>{{ __('No players found. Ask your friend for their player number and make sure they have verified their account.') }}</flux:text>
            @endforelse
            {{ $this->searchResults->links() }}
        @endif
    </flux:card>
</section>
