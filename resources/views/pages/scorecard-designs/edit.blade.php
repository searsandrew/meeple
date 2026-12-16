<?php

use App\Actions\ManageScorecardDesigns;
use App\Actions\ScorecardLayouts;
use App\Models\ScorecardTemplate;
use App\Models\Game;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Scorecard designer')] class extends Component {
    #[Locked]
    public ?int $templateId = null;
    #[Locked]
    public ?int $gameId = null;
    #[Locked]
    public ?int $revision = null;
    #[Locked]
    public bool $sharedWithGroup = false;
    public string $name = '';
    public string $gameName = '';
    public string $description = '';
    public bool $publish = false;
    public string $direction = 'highest';
    public string $tieLabel = '';
    public string $tieDirection = 'highest';
    #[Locked]
    public array $rowKeys = [];
    public array $rows = [];
    #[Locked]
    public ?string $activeRowKey = null;
    #[Locked]
    public string $builderStatus = '';
    public array $thresholdValues = [];
    public array $previewValues = [];
    public array $previewScores = [];
    protected ScorecardLayouts $layouts;

    public function boot(ScorecardLayouts $layouts): void
    {
        $this->layouts = $layouts;
    }

    public function mount(?ScorecardTemplate $template = null): void
    {
        if ($template?->exists) {
            $this->authorize('update', $template);
            $this->templateId = $template->id;
            $this->gameId = $template->game_id;
            $this->revision = $template->revision;
            $this->sharedWithGroup = $template->group_id !== null;
            $definition = $template->definition;
            $this->name = $definition['name'];
            $this->gameName = $definition['gameName'];
            $this->description = $template->description ?? '';
            $this->publish = $template->published_at !== null;
            $this->direction = $definition['direction'];
            $this->tieLabel = $definition['tieLabel'];
            $this->tieDirection = $definition['tieDirection'];
            foreach ($this->layouts->rules($definition) as $index => $rule) {
                $this->rowKeys[] = (string) Str::uuid();
                $this->rows[] = ['label' => $definition['categories'][$index], 'type' => $rule['type'], 'inputsText' => implode("\n", $rule['inputs']),
                    'factor' => $rule['factor'], 'divisor' => $rule['divisor'], 'squares' => $rule['squares'],
                    'thresholdText' => implode("\n", array_map(fn (array $item): string => $item['minimum'].': '.$item['points'], $rule['thresholds']))];
            }
            foreach ($this->rowKeys as $index => $key) {
                $this->thresholdValues[$key] = $this->thresholdPairs($index);
            }
            $this->activeRowKey = $this->rowKeys[0] ?? null;
        } else {
            $selected = request()->query('game');
            if ($selected !== null) {
                Validator::make(['game' => $selected], ['game' => ['required', 'integer', 'min:1']])->validate();
                $game = Game::query()->availableTo(Auth::user())->findOrFail($selected);
                $this->gameId = $game->id;
                $this->gameName = $game->name;
            } elseif (request()->has('gameName')) {
                $data = Validator::make(['gameName' => request()->query('gameName')], ['gameName' => ['required', 'string', 'max:255']])->validate();
                $this->gameName = Str::squish($data['gameName']);
            }
            $this->addCategory();
        }
    }

    public function updatedGameName(): void
    {
        $this->gameId = null;
    }

    public function updatedRows(mixed $value, ?string $key = null): void
    {
        $this->previewScores = [];
        if ($key !== null && preg_match('/^(\d+)\.thresholdText$/', $key, $matches)) {
            $index = (int) $matches[1];
            $this->thresholdValues[$this->rowKeys[$index]] = $this->thresholdPairs($index);
        }
        if ($key !== null && (str_ends_with($key, '.type') || str_ends_with($key, '.inputsText'))) {
            $this->previewValues = [];
        }
    }

    public function updatedPreviewValues(): void
    {
        $this->previewScores = [];
    }

    public function addCategory(string $type = 'points'): void
    {
        Validator::make(['type' => $type], ['type' => ['required', 'in:points,count,threshold,sets']])->validate();
        if (count($this->rows) < 30) {
            $this->rowKeys[] = (string) Str::uuid();
            $this->rows[] = ['label' => '', 'type' => $type, 'inputsText' => '', 'factor' => '1', 'divisor' => 1, 'thresholdText' => "0: -1\n1: 1\n2: 2\n3: 3\n4: 4", 'squares' => false];
            $index = array_key_last($this->rowKeys);
            $this->activeRowKey = $this->rowKeys[$index];
            $this->thresholdValues[$this->activeRowKey] = $this->thresholdPairs($index);
            $this->builderStatus = __('Category added. Give it a name and choose how it scores.');
        }
        $this->previewScores = [];
    }

    public function selectCategory(string $key): void
    {
        if (in_array($key, $this->rowKeys, true)) {
            $this->activeRowKey = $this->activeRowKey === $key ? null : $key;
        }
    }

    public function removeCategory(int $index): void
    {
        if (count($this->rows) <= 1 || ! isset($this->rows[$index])) {
            return;
        }
        $removedKey = $this->rowKeys[$index];
        unset($this->thresholdValues[$removedKey]);
        unset($this->rows[$index], $this->rowKeys[$index]);
        $this->rows = array_values($this->rows);
        $this->rowKeys = array_values($this->rowKeys);
        if ($this->activeRowKey === $removedKey) {
            $this->activeRowKey = $this->rowKeys[min($index, count($this->rowKeys) - 1)];
        }
        $this->builderStatus = __('Category removed.');
        $this->resetValidation();
        $this->previewScores = [];
        $this->previewValues = [];
    }

    public function moveCategory(int $index, int $offset): void
    {
        $target = $index + $offset;
        if (! in_array($offset, [-1, 1], true) || ! isset($this->rows[$index], $this->rows[$target])) {
            return;
        }
        $this->reorderCategory($this->rowKeys[$index], $target);
    }

    public function reorderCategory(string $key, int $position): void
    {
        $index = array_search($key, $this->rowKeys, true);
        if ($index === false || $position < 0 || $position >= count($this->rows) || $index === $position) {
            return;
        }
        $groups = [];
        $start = 0;
        $values = array_pad($this->previewValues, count($this->testInputs), '');
        foreach ($this->rows as $row) {
            $count = filled($row['inputsText']) ? count(explode("\n", trim($row['inputsText']))) : 1;
            $groups[] = array_slice($values, $start, $count);
            $start += $count;
        }
        foreach (['rows', 'rowKeys'] as $property) {
            $item = array_splice($this->{$property}, $index, 1);
            array_splice($this->{$property}, $position, 0, $item);
        }
        $group = array_splice($groups, $index, 1);
        array_splice($groups, $position, 0, $group);
        $this->previewValues = array_merge(...$groups);
        $this->previewScores = [];
        $this->builderStatus = __('Category moved to position :position.', ['position' => $position + 1]);
        $this->resetValidation();
        unset($this->testInputs, $this->livePreview);
    }

    /** @return list<array{minimum: string, points: string}> */
    public function thresholdPairs(int $index): array
    {
        return array_map(function (string $line): array {
            $parts = explode(':', $line, 2);
            return ['minimum' => trim($parts[0]), 'points' => trim($parts[1] ?? '')];
        }, explode("\n", trim($this->rows[$index]['thresholdText'])));
    }

    public function updatedThresholdValues(mixed $value, ?string $path = null): void
    {
        $keys = $path === null ? array_keys($this->thresholdValues) : [explode('.', $path)[0]];
        foreach ($keys as $key) {
            $index = array_search($key, $this->rowKeys, true);
            if ($index === false || $this->rows[$index]['type'] !== 'threshold') {
                continue;
            }
            $data = Validator::make(['pairs' => $this->thresholdValues[$key]], [
                'pairs' => ['required', 'array', 'list', 'min:1', 'max:50'],
                'pairs.*' => ['required', 'array:minimum,points'],
                'pairs.*.minimum' => ['present', 'nullable', 'string', 'max:32'],
                'pairs.*.points' => ['present', 'nullable', 'string', 'max:32'],
            ])->validate();
            $pairs = array_map(fn (array $pair): array => ['minimum' => $pair['minimum'] ?? '', 'points' => $pair['points'] ?? ''], $data['pairs']);
            $this->storeThresholdPairs($index, $pairs);
        }
    }

    public function addThreshold(string $key): void
    {
        $index = array_search($key, $this->rowKeys, true);
        if ($index === false || $this->rows[$index]['type'] !== 'threshold') {
            return;
        }
        $pairs = $this->thresholdPairs($index);
        if (count($pairs) >= 50) {
            return;
        }
        $last = $pairs[array_key_last($pairs)];
        $pairs[] = ['minimum' => (string) ((int) $last['minimum'] + 1), 'points' => $last['points']];
        $this->storeThresholdPairs($index, $pairs);
    }

    public function removeThreshold(string $key, int $position): void
    {
        $index = array_search($key, $this->rowKeys, true);
        if ($index === false || $this->rows[$index]['type'] !== 'threshold') {
            return;
        }
        $pairs = $this->thresholdPairs($index);
        if (count($pairs) <= 1 || $position <= 0 || ! isset($pairs[$position])) {
            return;
        }
        array_splice($pairs, $position, 1);
        $this->storeThresholdPairs($index, $pairs);
    }

    /** @param list<array{minimum: string, points: string}> $pairs */
    protected function storeThresholdPairs(int $index, array $pairs): void
    {
        $this->thresholdValues[$this->rowKeys[$index]] = $pairs;
        $this->rows[$index]['thresholdText'] = implode("\n", array_map(fn (array $pair): string => $pair['minimum'].': '.$pair['points'], $pairs));
        $this->previewScores = [];
        $this->resetValidation('rows.'.$index.'.thresholdText');
        unset($this->livePreview);
    }

    /** @return array{scores: list<string>, total: string|null, message: string|null} */
    #[Computed]
    public function livePreview(): array
    {
        try {
            $definition = $this->definition(forPreview: true);
        } catch (ValidationException) {
            return ['scores' => [], 'total' => null, 'message' => __('Finish each category’s name and rule settings to preview the design.')];
        }
        try {
            $scores = $this->layouts->score($definition, $this->previewValues);
        } catch (ValidationException) {
            return ['scores' => [], 'total' => null, 'message' => __('Enter valid sample values for every input to calculate a total.')];
        }

        return ['scores' => $scores, 'total' => $this->layouts->points(array_sum(array_map($this->layouts->cents(...), $scores))), 'message' => null];
    }

    protected function definition(bool $forPreview = false): array
    {
        Validator::make(['rows' => $this->rows], [
            'rows' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'rows.*' => ['required', 'array:label,type,inputsText,factor,divisor,thresholdText,squares'],
            'rows.*.type' => ['required', 'string', 'in:points,count,threshold,sets'],
            'rows.*.factor' => ['required', 'numeric', 'decimal:0,2'],
            'rows.*.divisor' => ['required', 'integer'],
            'rows.*.squares' => ['required', 'boolean'],
            'rows.*.label' => ['required', 'string', 'max:100'],
            'rows.*.inputsText' => ['nullable', 'string', 'max:1010'],
            'rows.*.thresholdText' => ['nullable', 'string', 'max:2000'],
        ])->validate();
        $rules = [];
        foreach ($this->rows as $index => $row) {
            $thresholds = [];
            if ($row['type'] === 'threshold') {
                foreach (explode("\n", trim($row['thresholdText'])) as $line) {
                    if (! preg_match('/^\s*(\d+)\s*:\s*(-?\d+(?:\.\d{1,2})?)\s*$/', $line, $match)) {
                        throw ValidationException::withMessages(['rows.'.$index.'.thresholdText' => __('Use minimum count: points, one per line, starting at zero.')]);
                    }
                    $thresholds[] = ['minimum' => (int) $match[1], 'points' => $match[2]];
                }
            }
            $rules[] = ['type' => $row['type'], 'inputs' => filled($row['inputsText']) ? array_map(trim(...), explode("\n", trim($row['inputsText']))) : [$row['label']],
                'factor' => (string) $row['factor'], 'divisor' => $row['divisor'], 'thresholds' => $thresholds, 'squares' => $row['squares']];
        }

        return $this->layouts->validate(['version' => 2, 'name' => $forPreview && blank($this->name) ? 'Sample design' : $this->name, 'gameName' => $forPreview && blank($this->gameName) ? 'Sample game' : $this->gameName, 'categories' => array_column($this->rows, 'label'),
            'rules' => $rules, 'direction' => $this->direction, 'tieLabel' => $this->tieLabel, 'tieDirection' => $this->tieDirection]);
    }

    #[Computed]
    public function testInputs(): array
    {
        $inputs = [];
        foreach ($this->rows as $row) {
            foreach (filled($row['inputsText'] ?? '') ? explode("\n", trim($row['inputsText'])) : [$row['label'] ?? ''] as $label) {
                $inputs[] = ['label' => $label, 'integer' => ($row['type'] ?? 'points') !== 'points'];
            }
        }

        return $inputs;
    }

    public function preview(): void
    {
        $this->previewScores = [];
        $this->previewScores = $this->layouts->score($this->definition(), $this->previewValues);
    }

    public function save(ManageScorecardDesigns $designs): void
    {
        $template = $this->templateId === null ? null : ScorecardTemplate::query()->findOrFail($this->templateId);
        try {
            $saved = $designs->save(Auth::user(), $this->definition(), $this->description, $this->publish, $template, $this->revision, $this->gameId);
        } catch (ValidationException $exception) {
            foreach (array_keys($exception->errors()) as $field) {
                if (preg_match('/^(?:rows|rules|categories)\.(\d+)/', $field, $matches)) {
                    $this->activeRowKey = $this->rowKeys[(int) $matches[1]] ?? $this->activeRowKey;
                    break;
                }
            }
            throw $exception;
        }
        Flux::toast(text: __('Scorecard design saved.'));
        $this->redirectRoute('scorecard-designs.show', ['template' => $saved], navigate: true);
    }
}; ?>

<section class="flex min-w-0 flex-col gap-6">
    <flux:link :href="route('scorecard-designs.index')" wire:navigate class="self-start">{{ __('← Scorecard directory') }}</flux:link>
    <header class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-2xl">
            <p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('BUILD THE WAY YOUR GAME SCORES') }}</p>
            <flux:heading level="1" size="xl" class="mt-2">{{ $templateId ? __('Edit your scorecard design') : __('Create a scorecard design') }}</flux:heading>
            <flux:text class="mt-2">{{ __('Name your scoring areas, choose how each one works, then try a sample score. Your rules become a sheet everyone can use.') }}</flux:text>
        </div>
        <flux:badge color="amber">{{ $templateId ? __('Editing saved design') : __('Unsaved design') }}</flux:badge>
    </header>
    @if (blank($gameName))
        <flux:callout color="teal">
            <flux:callout.heading>{{ __('Choose your game first') }}</flux:callout.heading>
            <flux:callout.text>{{ __('See existing scorecards and select a game before building your own variant.') }}</flux:callout.text>
            <x-slot name="actions"><flux:button :href="route('scorecard-designs.create')" wire:navigate>{{ __('Choose a game') }}</flux:button></x-slot>
        </flux:callout>
    @else
        <nav aria-label="{{ __('Builder sections') }}" class="grid grid-cols-3 gap-2 rounded-2xl border border-teal-900/10 bg-teal-50 p-2 text-sm dark:border-teal-200/10 dark:bg-teal-950">
            @foreach (['sheet-details' => __('Name it'), 'categories-heading' => __('Build rules'), 'sample-preview' => __('Try it')] as $anchor => $label)
                <a href="#{{ $anchor }}" class="flex min-h-11 flex-wrap items-center justify-center gap-2 rounded-xl px-2 py-2 font-medium text-teal-950 hover:bg-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700 dark:text-teal-100 dark:hover:bg-white/10"><span class="flex size-6 items-center justify-center rounded-full bg-white text-xs dark:bg-white/10">{{ $loop->iteration }}</span>{{ $label }}</a>
            @endforeach
        </nav>
    @endif
    <form wire:submit="save" class="space-y-6" @if (blank($gameName)) hidden @endif>
        @if ($errors->any())
            <flux:callout color="red" role="alert">
                <flux:callout.heading>{{ __('Your design needs a few changes before saving') }}</flux:callout.heading>
                <flux:callout.text><ul class="list-inside list-disc space-y-1">@foreach (array_unique($errors->all()) as $message)<li>{{ $message }}</li>@endforeach</ul></flux:callout.text>
            </flux:callout>
        @endif
        <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]">
            <div class="min-w-0 space-y-6">
                <flux:card id="sheet-details" class="scroll-mt-24 space-y-4 rounded-2xl!">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div><p class="text-xs font-semibold text-accent-content">{{ __('YOUR GAME') }}</p><flux:heading level="2" size="lg" class="mt-1 break-words">{{ $gameName }}</flux:heading></div>
                        @unless ($templateId)<flux:link :href="route('scorecard-designs.create')" wire:navigate>{{ __('Change game') }}</flux:link>@endunless
                    </div>
                    <flux:input wire:model.live.debounce.400ms="name" :label="__('Design name / edition')" placeholder="{{ __('e.g. Base game + expansion') }}" :description="__('Help players tell your version apart from other designs for this game.')" maxlength="150" />
                    @if ($templateId)<flux:input wire:model.live.debounce.400ms="gameName" :label="__('Game name')" maxlength="255" />@endif
                    <flux:textarea wire:model="description" :label="__('Instructions and edition notes')" :description="__('Which expansions, house rules, or special cases does this sheet cover?')" rows="2" maxlength="3000" />
                </flux:card>
                <section class="space-y-4" aria-labelledby="categories-heading">
                    <div class="flex items-start justify-between gap-3">
                        <div><flux:heading level="2" size="lg" id="categories-heading" class="scroll-mt-24">{{ __('Build your scoring areas') }}</flux:heading><flux:text size="sm" class="mt-1">{{ __('Drag the handles to reorder, or use the arrow buttons. Open a category to edit its rules.') }}</flux:text></div>
                        <flux:badge size="sm" class="shrink-0">{{ count($rows) }} / 30</flux:badge>
                    </div>
                    <p class="sr-only" role="status" aria-live="polite">{{ $builderStatus }}</p>
                    <div wire:sort="reorderCategory" class="space-y-3">
                        @foreach ($rows as $index => $row)
                            @php
                                $key = $rowKeys[$index];
                                $active = $activeRowKey === $key;
                                $hasErrors = $errors->has('rows.'.$index.'.*') || $errors->has('rules.'.$index) || $errors->has('rules.'.$index.'.*') || $errors->has('categories.'.$index);
                                $ruleLabels = ['points' => __('Direct points'), 'count' => __('Count & convert'), 'threshold' => __('Count → points'), 'sets' => __('Matching sets')];
                            @endphp
                            <article wire:key="design-category-{{ $key }}" wire:sort:item="{{ $key }}" @class(['min-w-0 overflow-hidden rounded-2xl border bg-white dark:bg-zinc-900', 'border-teal-600 shadow-sm dark:border-teal-400' => $active && ! $hasErrors, 'border-red-500' => $hasErrors, 'border-zinc-200 dark:border-zinc-700' => ! $active && ! $hasErrors])>
                                <div class="flex flex-wrap items-center gap-1 p-2 sm:p-3">
                                    <flux:button type="button" variant="ghost" icon="bars-3" wire:sort:handle class="min-h-11 min-w-11 touch-none cursor-grab active:cursor-grabbing" :aria-label="__('Drag category :number to reorder; use the adjacent arrows for keyboard ordering', ['number' => $index + 1])" />
                                    <button type="button" wire:sort:ignore wire:click="selectCategory('{{ $key }}')" aria-expanded="{{ $active ? 'true' : 'false' }}" aria-controls="category-editor-{{ $key }}" class="flex min-h-11 min-w-0 flex-1 items-center gap-3 rounded-lg px-1 text-left focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">
                                        <span class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-xs font-semibold text-amber-950 dark:bg-amber-950 dark:text-amber-200">{{ $index + 1 }}</span>
                                        <span class="min-w-0"><span class="block break-words text-sm font-semibold">{{ $row['label'] ?: __('New category') }}</span><span class="block text-xs text-zinc-500 dark:text-zinc-400">{{ $ruleLabels[$row['type']] ?? __('Choose a rule') }} @if ($hasErrors)<span class="text-red-600 dark:text-red-400">· {{ __('Needs attention') }}</span>@endif</span></span>
                                    </button>
                                    <div wire:sort:ignore class="ml-auto flex w-full items-center justify-end sm:w-auto">
                                        <flux:button type="button" variant="ghost" icon="arrow-up" wire:click="moveCategory({{ $index }}, -1)" :disabled="$index === 0" :aria-label="__('Move category :number up', ['number' => $index + 1])" class="min-h-11 min-w-11" />
                                        <flux:button type="button" variant="ghost" icon="arrow-down" wire:click="moveCategory({{ $index }}, 1)" :disabled="$index === count($rows) - 1" :aria-label="__('Move category :number down', ['number' => $index + 1])" class="min-h-11 min-w-11" />
                                        <flux:button type="button" variant="ghost" icon="trash" wire:click="removeCategory({{ $index }})" wire:confirm="{{ __('Remove this category? Sample values will be cleared.') }}" :disabled="count($rows) === 1" :aria-label="__('Remove category :number', ['number' => $index + 1])" class="min-h-11 min-w-11" />
                                    </div>
                                </div>
                                <div id="category-editor-{{ $key }}" @if (! $active) hidden @endif>
                                    @if ($active)
                                        <div wire:key="category-fields-{{ $key }}-{{ $index }}" wire:sort:ignore class="space-y-5 border-t border-zinc-100 p-4 sm:p-5 dark:border-zinc-800">
                                            <flux:input wire:model.live.debounce.400ms="rows.{{ $index }}.label" :label="__('Category :number', ['number' => $index + 1])" placeholder="{{ __('e.g. Coins, bonus cards, or wildlife') }}" maxlength="100" />
                                            <flux:radio.group wire:model.live="rows.{{ $index }}.type" :label="__('How does this category score?')" variant="cards" class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                                @foreach (['points' => __('Enter points already scored'), 'count' => __('Count items, groups, or penalties'), 'threshold' => __('Look up points from a count'), 'sets' => __('Collect one of each type')] as $type => $explanation)
                                                    <flux:radio :value="$type" class="min-w-0 p-3!" wire:key="rule-choice-{{ $key }}-{{ $type }}">
                                                        <div class="min-w-0 flex-1 space-y-2"><div class="flex items-center justify-between gap-2"><flux:heading>{{ $ruleLabels[$type] }}</flux:heading><flux:radio.indicator /></div><p class="text-xs text-zinc-600 dark:text-zinc-300">{{ $explanation }}</p><x-scorecard-rule-example :type="$type" class="text-xs" /></div>
                                                    </flux:radio>
                                                @endforeach
                                            </flux:radio.group>
                                            <div class="rounded-xl border border-teal-900/10 bg-teal-50 p-4 text-sm text-teal-950 dark:border-teal-200/10 dark:bg-teal-950 dark:text-teal-100">
                                                <p class="font-semibold">{{ __('What the player will do') }}</p>
                                                <p class="mt-1">@if ($row['type'] === 'points'){{ __('Enter points printed on a card or already counted at the table. Negative points and decimals work too.') }}@elseif ($row['type'] === 'count'){{ __('Enter an item count. You choose the group size and points per group. Leftover items do not score. Use negative points for penalties.') }}@elseif ($row['type'] === 'threshold'){{ __('Enter a count. The highest minimum they reach gives their points. The final row covers every larger count too.') }}@else{{ __('Enter a count for each type below. One of every type makes a complete set. You can also add the square of each type’s count.') }}@endif</p>
                                            </div>
                                            @if ($row['type'] === 'sets')
                                                <flux:textarea wire:model.blur="rows.{{ $index }}.inputsText" :label="__('Types in a set')" :description="__('One type per line. For example: tablets, compasses, gears. Each set needs one of each.')" rows="3" maxlength="1010" />
                                            @else
                                                <flux:input wire:model.blur="rows.{{ $index }}.inputsText" :label="__('Player input label (optional)')" :description="__('Leave blank to use the category name. Changing this label resets the sample values.')" maxlength="100" />
                                            @endif
                                            @if (in_array($row['type'], ['count', 'sets']))
                                                <div class="grid gap-4 sm:grid-cols-2">
                                                    @if ($row['type'] === 'count')<flux:input wire:model.live.debounce.400ms="rows.{{ $index }}.divisor" type="number" min="1" max="1000000" step="1" inputmode="numeric" :label="__('Items per group')" :description="__('Use 1 to score every item; use 3 for groups of three.')" />@endif
                                                    <flux:input wire:model.live.debounce.400ms="rows.{{ $index }}.factor" type="number" step="0.01" min="-1000" max="1000" inputmode="text" :label="$row['type'] === 'sets' ? __('Points per complete set') : __('Points per group')" :description="__('Negative values subtract points.')" />
                                                </div>
                                            @endif
                                            @if ($row['type'] === 'threshold')
                                                <div class="space-y-3">
                                                    <div><flux:heading level="3">{{ __('Count → points') }}</flux:heading><flux:text size="sm">{{ __('Start at zero, then add increasing minimums. Use negative points for penalties.') }}</flux:text></div>
                                                    <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_2.75rem] gap-2 text-xs font-medium text-zinc-600 dark:text-zinc-300"><span>{{ __('At least this many') }}</span><span>{{ __('Award points') }}</span><span class="sr-only">{{ __('Remove') }}</span></div>
                                                    @foreach ($this->thresholdPairs($index) as $position => $pair)
                                                        <div wire:key="threshold-pair-{{ $key }}-{{ $position }}" class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_2.75rem] items-start gap-2">
                                                            <flux:input wire:model.live.debounce.400ms="thresholdValues.{{ $key }}.{{ $position }}.minimum" type="number" min="0" step="1" inputmode="numeric" :aria-label="__('Minimum count for threshold :number', ['number' => $position + 1])" />
                                                            <flux:input wire:model.live.debounce.400ms="thresholdValues.{{ $key }}.{{ $position }}.points" type="number" step="0.01" inputmode="text" :aria-label="__('Points for threshold :number', ['number' => $position + 1])" />
                                                            <flux:button type="button" variant="ghost" icon="trash" wire:click="removeThreshold('{{ $key }}', {{ $position }})" :disabled="$position === 0" :aria-label="__('Remove threshold :number', ['number' => $position + 1])" class="min-h-11 min-w-11" />
                                                        </div>
                                                    @endforeach
                                                    <flux:button type="button" wire:click="addThreshold('{{ $key }}')" icon="plus" :disabled="count($this->thresholdPairs($index)) >= 50">{{ __('Add threshold') }}</flux:button>
                                                    <flux:error :name="'rows.'.$index.'.thresholdText'" />
                                                </div>
                                            @endif
                                            @if ($row['type'] === 'sets')<flux:checkbox wire:model.live="rows.{{ $index }}.squares" :label="__('Also add the square of each type’s count')" :description="__('For counts 2, 1, 1, add 4 + 1 + 1 as well as the complete-set points.')" />@endif
                                            <flux:error :name="'rules.'.$index" /><flux:error :name="'rules.'.$index.'.*'" />
                                        </div>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>
                    <flux:button type="button" wire:click="addCategory" icon="plus" :disabled="count($rows) >= 30" class="min-h-11 w-full border-dashed!">{{ __('Add scoring category') }}</flux:button>
                    <flux:error name="rows" /><flux:error name="categories" /><flux:error name="categories.*" /><flux:error name="rules" />
                </section>
                <flux:accordion transition>
                    <flux:accordion.item>
                        <flux:accordion.heading>{{ __('Winning, ties & sharing') }}</flux:accordion.heading>
                        <flux:accordion.content>
                            <div class="space-y-5 py-2">
                                <flux:select wire:model.live="direction" :label="__('Winning total')"><flux:select.option value="highest">{{ __('Highest wins') }}</flux:select.option><flux:select.option value="lowest">{{ __('Lowest wins') }}</flux:select.option></flux:select>
                                <flux:input wire:model.live.debounce.400ms="tieLabel" :label="__('Tie-breaker count label (optional)')" :description="__('A separate count, never added to the score. Leave blank for shared victories.')" maxlength="100" />
                                @if ($tieLabel !== '')<flux:select wire:model.live="tieDirection" :label="__('Tie-breaker rule')"><flux:select.option value="highest">{{ __('Most wins') }}</flux:select.option><flux:select.option value="lowest">{{ __('Fewest wins') }}</flux:select.option></flux:select>@endif
                                <flux:separator />
                                <flux:checkbox wire:model.live="publish" :label="__('Publish to the shared directory')" :description="$sharedWithGroup ? __('This existing design is also available to its original group. Publishing makes it available to everyone.') : __('Leave unchecked to keep this design private. Copies start private.')" />
                                <flux:text size="sm">{{ __('Published designs can be used and copied by everyone with an account. Existing game sheets keep their original rules when you edit this design.') }}</flux:text>
                            </div>
                        </flux:accordion.content>
                    </flux:accordion.item>
                </flux:accordion>
            </div>
            <aside id="sample-preview" class="min-w-0 scroll-mt-24 space-y-4 rounded-2xl border border-teal-900/10 bg-white p-4 sm:p-5 xl:sticky xl:top-24 dark:border-zinc-700 dark:bg-zinc-900 xl:max-h-[calc(100dvh-8rem)] xl:overflow-y-auto" aria-labelledby="preview-heading">
                <div><p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('TRY A SAMPLE PLAYER') }}</p><flux:heading level="2" size="lg" id="preview-heading" class="mt-2">{{ __('Live scoring preview') }}</flux:heading><flux:button href="#categories-heading" variant="ghost" class="mt-2 min-h-11 xl:hidden">{{ __('Back to categories') }}</flux:button><flux:text size="sm" class="mt-2">{{ __('Change a rule or sample value to recalculate. Nothing here records a play.') }}</flux:text></div>
                <div class="rounded-xl bg-teal-900 p-4 text-white dark:bg-teal-950" aria-live="polite"><p class="text-xs text-teal-200">{{ __('SAMPLE TOTAL') }}</p><p class="mt-1 text-3xl font-semibold tabular-nums">{{ $this->livePreview['total'] ?? '—' }}</p><p class="mt-2 text-sm text-teal-100">{{ $direction === 'highest' ? __('Highest total wins.') : __('Lowest total wins.') }}</p></div>
                @if ($this->livePreview['message'])<flux:text size="sm" role="status">{{ $this->livePreview['message'] }}</flux:text>@endif
                <div class="max-h-[50vh] space-y-4 overflow-y-auto p-1" role="region" aria-label="{{ __('Sample player inputs') }}" tabindex="0">
                    @foreach ($this->testInputs as $index => $input)
                        <div wire:key="preview-field-{{ $index }}-{{ md5($input['label']) }}"><flux:input wire:model.live.debounce.400ms="previewValues.{{ $index }}" type="number" :step="$input['integer'] ? '1' : '0.01'" :min="$input['integer'] ? '0' : '-1000000'" max="1000000" :inputmode="$input['integer'] ? 'numeric' : 'text'" :label="$input['label'] ?: __('Sample value :number', ['number' => $index + 1])" :description="$input['integer'] ? __('Whole count, including zero') : __('Points, including negative decimals')" class="[&_input]:min-h-12 [&_input]:text-lg!" /></div>
                    @endforeach
                </div>
                @if ($this->livePreview['scores'] !== [])
                    <dl class="space-y-2 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                        @foreach ($this->livePreview['scores'] as $index => $score)<div wire:key="preview-score-{{ $rowKeys[$index] }}" class="flex items-baseline justify-between gap-3 text-sm"><dt class="min-w-0 break-words">{{ $rows[$index]['label'] }}</dt><dd class="shrink-0 font-semibold tabular-nums">{{ $score }}</dd></div>@endforeach
                    </dl>
                @endif
                @if ($tieLabel !== '')<p class="break-words text-xs text-zinc-500 dark:text-zinc-400">{{ __('Tie-breaker: :label (:rule). This count is not added to the total.', ['label' => $tieLabel, 'rule' => $tieDirection === 'highest' ? __('most wins') : __('fewest wins')]) }}</p>@endif
                <flux:error name="scores" /><flux:error name="scores.*" />
            </aside>
        </div>
        <div role="alert"><flux:error name="design" /><flux:error name="name" /><flux:error name="gameName" /></div>
        <div class="sticky bottom-24 z-20 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-teal-900/10 bg-white/95 p-3 shadow-lg backdrop-blur lg:bottom-4 dark:border-zinc-700 dark:bg-zinc-900/95">
            <p class="hidden text-sm text-zinc-600 sm:block dark:text-zinc-300">{{ $publish ? __('Will publish to the directory') : __('Private design') }} · {{ trans_choice(':count category|:count categories', count($rows)) }}</p>
            <div class="flex flex-wrap gap-2"><flux:button href="#sample-preview" class="min-h-11 xl:hidden">{{ __('Try a score') }}</flux:button><flux:button variant="primary" type="submit" class="min-h-11">{{ __('Save design') }}</flux:button></div>
        </div>
    </form>
</section>
