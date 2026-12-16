<?php

use App\Models\GamePlay;
use App\Models\PlayOutcome;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('My plays')] class extends Component {
    use WithPagination;

    /** @return LengthAwarePaginator<int, GamePlay> */
    #[Computed]
    public function plays(): LengthAwarePaginator
    {
        return GamePlay::query()->whereHas('gameNight')->whereHas('participants', fn ($query) => $query->where('user_id', Auth::id()))
            ->with(['gameNight.group', 'participants' => fn ($query) => $query->where('user_id', Auth::id())])
            ->orderByDesc('played_at')->orderByDesc('id')->paginate(20);
    }
}; ?>

<section class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('My plays') }}</flux:heading>
        <flux:text class="mt-2">{{ __('Games you took part in, with your recorded scores and results. Your personal results stay here if you leave a group.') }}</flux:text>
    </div>
    @forelse ($this->plays as $play)
        <flux:card wire:key="personal-play-{{ $play->id }}" class="space-y-3">
            <flux:heading level="2" class="break-words">{{ $play->game_name }}</flux:heading>
            <flux:text>{{ $play->played_at->setTimezone($play->gameNight->timezone)->format('M j, Y · g:i A T') }} · {{ $play->gameNight->timezone }}</flux:text>
            <flux:badge>{{ $play->outcome->label() }}</flux:badge>
            @foreach ($play->participants as $participant)
                <div wire:key="personal-result-{{ $participant->id }}" class="flex flex-wrap items-center gap-3">
                    <flux:text>{{ $participant->score === null ? __('No score recorded') : __('Your score: :score', ['score' => $participant->score]) }}</flux:text>
                    @if ($play->outcome === PlayOutcome::Competitive && $participant->is_winner)
                        <flux:badge color="green">{{ __('Winner') }}</flux:badge>
                    @endif
                </div>
            @endforeach
            @can('view', $play->gameNight)
                <flux:link :href="route('game-nights.show', $play->gameNight)" wire:navigate>{{ __('View game night') }}</flux:link>
            @endcan
        </flux:card>
    @empty
        <flux:card><flux:text>{{ __('No plays recorded for you yet. Your host can log scores and results on the game night page after it starts.') }}</flux:text></flux:card>
    @endforelse
    @if ($this->plays->getCollection()->contains(fn ($play) => $play->game_id !== null))
        <x-bgg-attribution />
    @endif
    <flux:pagination :paginator="$this->plays" />
</section>
