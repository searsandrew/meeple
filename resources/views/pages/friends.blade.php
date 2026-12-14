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
        if (mb_strlen($this->searchTerm) < 3) {
            throw ValidationException::withMessages(['searchTerm' => __('Enter at least 3 characters of a name, or an exact player code such as K7MX4R9D.')]);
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
        $query = User::query()->select(['id', 'name', 'player_code', 'avatar_revision'])->whereNot('id', Auth::id())->whereNotNull('email_verified_at');
        if ($this->searchQuery === '') {
            $query->whereRaw('1 = 0');
        } elseif (preg_match('/^#?([A-HJ-NP-Z2-9]{8})$/i', $this->searchQuery, $match)) {
            $query->where(function (Builder $query) use ($match): void {
                $query->where('player_code', strtoupper($match[1]));
                if (! str_starts_with($this->searchQuery, '#')) {
                    $query->orWhere('name', 'like', '%'.$match[1].'%');
                }
            });
        } elseif (str_starts_with($this->searchQuery, '#')) {
            $query->whereRaw('1 = 0');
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
        $query = Auth::user()->friendships()->with(['firstUser:id,name,player_code,avatar_revision,email,email_verified_at,share_email_with_friends', 'secondUser:id,name,player_code,avatar_revision,email,email_verified_at,share_email_with_friends']);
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

    public function sendRequest(string $playerCode, ManageFriendships $friendships): void
    {
        $user = User::query()->where('player_code', strtoupper(trim($playerCode)))->firstOrFail();
        $friendships->request(Auth::user(), $user->id);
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

<section class="flex min-w-0 flex-col gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-xl space-y-2">
            <p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('GOOD GAMES START WITH GOOD COMPANY.') }}</p>
            <flux:heading size="xl" level="1">{{ __('Friends') }}</flux:heading>
            <flux:text>{{ __('Find your people, accept requests, and bring your friends into a gaming group.') }}</flux:text>
        </div>
        <div class="flex flex-wrap items-center gap-4"><flux:button href="#find-players" icon="magnifying-glass" class="min-h-11">{{ __('Find players') }}</flux:button><div class="rounded-2xl border border-amber-200 bg-amber-50 px-5 py-3 dark:border-amber-900 dark:bg-amber-950">
            <flux:input readonly copyable :label="__('Your player code')" :value="auth()->user()->player_code" class="font-mono tracking-widest" />
        </div></div>
    </div>
    <flux:error name="friendship" />
    <div class="grid items-start gap-6 lg:grid-cols-3">
    <flux:card class="min-w-0 space-y-5 rounded-2xl! lg:col-span-2">
        <div class="flex flex-wrap items-center justify-between gap-3"><flux:heading size="lg" level="2">{{ __('Your connections') }}</flux:heading><flux:link :href="route('groups.index')" wire:navigate>{{ __('Manage gaming groups') }}</flux:link></div>
        <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Show connections') }}">
            <flux:button wire:click="$set('view', 'friends')" :variant="$view === 'friends' ? 'primary' : 'outline'" :aria-pressed="$view === 'friends' ? 'true' : 'false'" class="min-h-11">{{ __('Friends') }}</flux:button>
            <flux:button wire:click="$set('view', 'incoming')" :variant="$view === 'incoming' ? 'primary' : 'outline'" :aria-pressed="$view === 'incoming' ? 'true' : 'false'" class="min-h-11">{{ __('Requests (:count)', ['count' => $this->incomingCount]) }}</flux:button>
            <flux:button wire:click="$set('view', 'outgoing')" :variant="$view === 'outgoing' ? 'primary' : 'outline'" :aria-pressed="$view === 'outgoing' ? 'true' : 'false'" class="min-h-11">{{ __('Sent') }}</flux:button>
        </div>
        <flux:text>{{ __('Add accepted friends directly from a group’s page. Removing a friendship does not remove either player from existing groups.') }}</flux:text>
        @forelse ($this->relationships as $relationship)
            @php
                $other = $relationship->user_id === auth()->id() ? $relationship->secondUser : $relationship->firstUser;
            @endphp
            <div wire:key="friendship-{{ $relationship->id }}" class="flex min-w-0 flex-col gap-4 rounded-xl border border-zinc-200 p-4 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700">
                <div class="flex min-w-0 items-center gap-3"><x-player-avatar :user="$other" class="size-11 shrink-0" /><div class="min-w-0"><flux:heading level="3" class="break-words">{{ $other->name }}</flux:heading><flux:text size="sm">{{ $other->player_code }}</flux:text>@if ($relationship->accepted_at && $other->share_email_with_friends && $other->hasVerifiedEmail())<flux:text size="sm" class="break-all"><a href="mailto:{{ $other->email }}" class="underline underline-offset-4">{{ $other->email }}</a></flux:text>@endif</div></div>
                <div class="flex flex-wrap gap-2">
                    @if ($relationship->accepted_at)
                        <flux:button variant="ghost" class="min-h-11" wire:click="remove({{ $relationship->id }})" wire:confirm="{{ __('Remove this friendship? Group memberships will stay unchanged.') }}">{{ __('Remove friend') }}</flux:button>
                    @elseif ($relationship->requested_by === auth()->id())
                        <flux:badge>{{ __('Awaiting response') }}</flux:badge><flux:button class="min-h-11" wire:click="cancel({{ $relationship->id }})">{{ __('Cancel request') }}</flux:button>
                    @else
                        <flux:button class="min-h-11" wire:click="accept({{ $relationship->id }})" variant="primary">{{ __('Accept request') }}</flux:button><flux:button class="min-h-11" wire:click="decline({{ $relationship->id }})">{{ __('Decline request') }}</flux:button>
                    @endif
                </div>
            </div>
        @empty
            <div class="rounded-xl bg-canvas p-5 dark:bg-zinc-800"><flux:text>{{ $view === 'incoming' ? __('No incoming requests.') : ($view === 'outgoing' ? __('No sent requests.') : __('No friends yet. Search for a player to get started.')) }}</flux:text></div>
        @endforelse
        {{ $this->relationships->links() }}
    </flux:card>
    <flux:card class="min-w-0 space-y-5 rounded-2xl! border-t-4! border-t-coral!" id="find-players">
        <div><flux:heading size="lg" level="2">{{ __('Find players') }}</flux:heading><flux:text size="sm" class="mt-2">{{ __('Share your player code with a friend. Email addresses stay private.') }}</flux:text></div>
        <form wire:submit="search" class="space-y-3"><flux:input wire:model="searchTerm" :label="__('Player name or code')" :description="__('Use at least 3 characters of their name, or their exact player code.')" maxlength="100" /><flux:button type="submit" variant="primary" class="min-h-11 w-full">{{ __('Search players') }}</flux:button></form>
        @if ($searchQuery !== '')
            @forelse ($this->searchResults as $player)
                <div wire:key="found-player-{{ $player->id }}" class="flex min-w-0 flex-col gap-4 rounded-xl border border-zinc-200 p-4 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700">
                    <div class="flex min-w-0 items-center gap-3"><x-player-avatar :user="$player" class="shrink-0" /><div class="min-w-0"><flux:heading class="break-words">{{ $player->name }}</flux:heading><flux:text>{{ $player->player_code }}</flux:text></div></div>
                    @if (isset($this->searchStates[$player->id]))<flux:badge>{{ $this->searchStates[$player->id] }}</flux:badge>@else<flux:button class="min-h-11" wire:click="sendRequest('{{ $player->player_code }}')">{{ __('Send friend request') }}</flux:button>@endif
                </div>
            @empty
                <flux:text>{{ __('No players found. Ask your friend for their player code and make sure they have verified their account.') }}</flux:text>
            @endforelse
            {{ $this->searchResults->links() }}
        @endif
    </flux:card>
    </div>
</section>
