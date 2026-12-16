<?php

use App\Actions\ManageScorecards;
use App\Models\GameNight;
use App\Models\ScorecardTemplate;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public int $gameNightId;
    public string $layout = '';
    public string $designSearch = '';
    public array $userIds = [];
    public string $playedAt = '';
    public string $gameId = '';

    public function mount(GameNight $gameNight): void
    {
        $this->authorize('view', $gameNight);
        $this->gameNightId = $gameNight->id;
        $this->userIds = [$gameNight->host_id];
        $this->playedAt = now()->timezone($gameNight->timezone)->format('Y-m-d\TH:i');
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $event = GameNight::query()->with(['scorecards' => fn ($query) => $query->latest('id'), 'selectedGames'])->findOrFail($this->gameNightId);
        $this->authorize('view', $event);

        return $event;
    }

    #[Computed]
    public function templates(): \Illuminate\Database\Eloquent\Collection
    {
        $search = mb_substr(trim($this->designSearch), 0, 150);

        return ScorecardTemplate::query()->availableTo(Auth::user(), $this->gameNight->group_id)
            ->whereDoesntHave('hiddenBy', fn ($query) => $query->where('users.id', Auth::id()))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('game_name', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%')))
            ->orderBy('game_name')->orderBy('name')->orderBy('id')->limit(50)->get(['id', 'name', 'game_name', 'published_at']);
    }

    #[Computed]
    public function players(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->gameNight->eligiblePlayers();
    }

    public function updatedDesignSearch(): void
    {
        $this->layout = '';
    }

    public function customize(): void
    {
        $this->authorize('logPlays', $this->gameNight);
        $this->redirectRoute('scorecard-designs.create', navigate: true);
    }

    public function start(ManageScorecards $cards): void
    {
        $card = $cards->create($this->gameNight, Auth::user(), $this->layout, $this->userIds, $this->playedAt, filled($this->gameId) ? (int) $this->gameId : null);
        $this->redirectRoute('scorecards.show', ['scorecard' => $card], navigate: true);
    }
}; ?>

<flux:card class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3"><flux:heading size="lg" level="2">{{ __('Digital scorecards') }}</flux:heading><flux:link :href="route('scorecard-designs.index')" wire:navigate>{{ __('Browse scorecard directory') }}</flux:link></div>
    <flux:text>{{ __('Choose a reusable design. Players enter points or counts as requested, and the scoring rules calculate totals and winners. The host reviews and finalizes results for play history and group stats.') }}</flux:text>
    @foreach ($this->gameNight->scorecards as $card)
        <div wire:key="event-scorecard-{{ $card->id }}" class="flex flex-wrap items-center gap-3">
            <flux:link :href="route('scorecards.show', $card)" wire:navigate>{{ $card->game_name }} · {{ $card->definition['name'] }}</flux:link>
            <flux:badge size="sm">{{ $card->finalized_at ? __('Finalized') : __('Draft') }}</flux:badge>
        </div>
    @endforeach
    @can('logPlays', $this->gameNight)
        <flux:separator />
        <flux:input wire:model.live.debounce.300ms="designSearch" :label="__('Find a scorecard design')" :description="__('Search by game or design name. Up to 50 matching shared, personal, or group designs are shown.')" maxlength="150" />
        <form wire:submit="start" class="space-y-4">
            <flux:select wire:model="layout" :label="__('Scorecard design')"><flux:select.option value="">{{ __('Choose a design') }}</flux:select.option>
                @foreach ($this->templates as $template)<flux:select.option :value="'saved:'.$template->id" wire:key="template-{{ $template->id }}">{{ $template->game_name }} · {{ $template->name }}</flux:select.option>@endforeach
            </flux:select>
            <flux:button type="button" wire:click="customize">{{ __('Create a new design') }}</flux:button>
            <flux:select wire:model="gameId" :label="__('Link a planned BGG game (optional)')"><flux:select.option value="">{{ __('Use the design’s game name') }}</flux:select.option>
                @foreach ($this->gameNight->selectedGames as $game)<flux:select.option :value="$game->id" wire:key="scorecard-game-{{ $game->id }}">{{ $game->name }}</flux:select.option>@endforeach
            </flux:select>
            <flux:input wire:model="playedAt" type="datetime-local" :label="__('Played at (:timezone)', ['timezone' => $this->gameNight->timezone])" />
            <flux:checkbox.group wire:model="userIds" :label="__('Who played?')">
                @foreach ($this->players as $player)<flux:checkbox :value="$player->id" :label="$player->name" wire:key="scorecard-player-{{ $player->id }}" />@endforeach
            </flux:checkbox.group>
            <flux:error name="userIds.*" /><flux:error name="scorecard" />
            <flux:button type="submit" variant="primary">{{ __('Start scorecard') }}</flux:button>
        </form>
    @else
        <flux:text>{{ __('The host can start scorecards after the game night begins.') }}</flux:text>
    @endcan
</flux:card>
