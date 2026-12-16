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
        if ($key !== null && (str_ends_with($key, '.type') || str_ends_with($key, '.inputsText'))) {
            $this->previewValues = [];
        }
    }

    public function updatedPreviewValues(): void
    {
        $this->previewScores = [];
    }

    public function addCategory(): void
    {
        if (count($this->rows) < 30) {
            $this->rowKeys[] = (string) Str::uuid();
            $this->rows[] = ['label' => '', 'type' => 'points', 'inputsText' => '', 'factor' => '1', 'divisor' => 1, 'thresholdText' => "0: -1\n1: 1\n2: 2\n3: 3\n4: 4", 'squares' => false];
        }
        $this->previewScores = [];
    }

    public function removeCategory(int $index): void
    {
        if (count($this->rows) <= 1 || ! isset($this->rows[$index])) {
            return;
        }
        unset($this->rows[$index], $this->rowKeys[$index]);
        $this->rows = array_values($this->rows);
        $this->rowKeys = array_values($this->rowKeys);
        $this->previewScores = [];
        $this->previewValues = [];
    }

    public function moveCategory(int $index, int $offset): void
    {
        $target = $index + $offset;
        if (! in_array($offset, [-1, 1], true) || ! isset($this->rows[$index], $this->rows[$target])) {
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
        [$this->rows[$index], $this->rows[$target]] = [$this->rows[$target], $this->rows[$index]];
        [$this->rowKeys[$index], $this->rowKeys[$target]] = [$this->rowKeys[$target], $this->rowKeys[$index]];
        [$groups[$index], $groups[$target]] = [$groups[$target], $groups[$index]];
        $this->previewValues = array_merge(...$groups);
        $this->previewScores = [];
        $this->resetValidation();
        unset($this->testInputs, $this->livePreview);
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
        $saved = $designs->save(Auth::user(), $this->definition(), $this->description, $this->publish, $template, $this->revision, $this->gameId);
        Flux::toast(text: __('Scorecard design saved.'));
        $this->redirectRoute('scorecard-designs.show', ['template' => $saved], navigate: true);
    }
}; ?>

<section class="flex min-w-0 flex-col gap-6">
    <flux:link :href="route('scorecard-designs.index')" wire:navigate class="self-start">{{ __('← Scorecard directory') }}</flux:link>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-2xl"><p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('YOUR RULES. EVERYONE’S GAME NIGHT.') }}</p><flux:heading level="1" size="xl" class="mt-2">{{ $templateId ? __('Edit your scorecard design') : __('Create a scorecard design') }}</flux:heading><flux:text class="mt-2">{{ __('Turn counts, bonuses, and penalties into a reusable sheet. Try a sample player as you build.') }}</flux:text></div>
        <flux:badge color="amber">{{ $templateId ? __('Editing saved design') : __('Unsaved design') }}</flux:badge>
    </div>
    @if (blank($gameName))
        <flux:callout color="teal"><flux:callout.heading>{{ __('Choose your game first') }}</flux:callout.heading><flux:callout.text>{{ __('See existing scorecards and select a game before building your own variant.') }}</flux:callout.text><x-slot name="actions"><flux:button :href="route('scorecard-designs.create')" wire:navigate>{{ __('Choose a game') }}</flux:button></x-slot></flux:callout>
    @endif
    @if (filled($gameName))
    <flux:callout color="teal"><flux:callout.heading>{{ $gameName }}</flux:callout.heading><flux:callout.text>{{ __('Creating scoring rules for this game.') }} @unless ($templateId)<flux:link :href="route('scorecard-designs.create')" wire:navigate>{{ __('Choose a different game') }}</flux:link>@endunless</flux:callout.text></flux:callout>
    @endif
    <form wire:submit="save" class="space-y-6" @if (blank($gameName)) hidden @endif>
        <div class="grid items-start gap-6 lg:grid-cols-3">
            <div class="min-w-0 space-y-6 lg:col-span-2">
                <flux:card class="space-y-4 rounded-2xl!">
                    <div><flux:heading level="2" size="lg">{{ __('About this sheet') }}</flux:heading><flux:text size="sm" class="mt-1">{{ __('Give players a recognizable game and edition name.') }}</flux:text></div>
                    <div class="grid gap-4 sm:grid-cols-2"><flux:input wire:model.live.debounce.400ms="name" :label="__('Design name / edition')" placeholder="{{ __('Base game scoring') }}" maxlength="150" /><flux:input wire:model.live.debounce.400ms="gameName" :label="__('Game name')" :readonly="$templateId === null" maxlength="255" /></div>
                    <flux:textarea wire:model="description" :label="__('Instructions and edition notes')" :description="__('Explain expansions, house rules, or anything players should know.')" rows="3" maxlength="3000" />
                </flux:card>
                <section class="space-y-4" aria-labelledby="categories-heading">
                    <div class="flex flex-wrap items-center justify-between gap-3"><div><flux:heading level="2" size="lg" id="categories-heading">{{ __('Scoring categories') }}</flux:heading><flux:text size="sm" class="mt-1">{{ __('One category per scoring area. Move categories into the order players use at the table.') }}</flux:text></div><flux:badge size="sm">{{ count($rows) }} / 30</flux:badge></div>
                    @foreach ($rows as $index => $row)
                        <flux:card wire:key="design-category-{{ $rowKeys[$index] }}-{{ $index }}" class="min-w-0 space-y-4 rounded-2xl!">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex min-w-0 items-center gap-2"><span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-sm font-semibold text-amber-950 dark:bg-amber-950 dark:text-amber-200">{{ $index + 1 }}</span><flux:heading level="3" class="break-words">{{ $row['label'] ?: __('New category') }}</flux:heading></div>
                                <div class="flex items-center gap-1">
                                    <flux:button type="button" variant="ghost" icon="arrow-up" wire:click="moveCategory({{ $index }}, -1)" :disabled="$index === 0" :aria-label="__('Move category :number up', ['number' => $index + 1])" class="min-h-11 min-w-11" />
                                    <flux:button type="button" variant="ghost" icon="arrow-down" wire:click="moveCategory({{ $index }}, 1)" :disabled="$index === count($rows) - 1" :aria-label="__('Move category :number down', ['number' => $index + 1])" class="min-h-11 min-w-11" />
                                    <flux:button type="button" variant="ghost" icon="trash" wire:click="removeCategory({{ $index }})" wire:confirm="{{ __('Remove this category? Sample values will be cleared.') }}" :disabled="count($rows) === 1" :aria-label="__('Remove category :number', ['number' => $index + 1])" class="min-h-11 min-w-11" />
                                </div>
                            </div>
                            <flux:input wire:model.live.debounce.400ms="rows.{{ $index }}.label" :label="__('Category :number', ['number' => $index + 1])" placeholder="{{ __('e.g. Coins, bonus cards, or wildlife') }}" maxlength="100" />
                            <flux:select wire:model.live="rows.{{ $index }}.type" :label="__('Scoring rule')">
                                <flux:select.option value="points">{{ __('Direct points') }}</flux:select.option><flux:select.option value="count">{{ __('Count items or complete groups') }}</flux:select.option><flux:select.option value="threshold">{{ __('Points by threshold') }}</flux:select.option><flux:select.option value="sets">{{ __('Matching sets') }}</flux:select.option>
                            </flux:select>
                            <div class="rounded-xl bg-teal-50 p-3 text-sm text-teal-950 dark:bg-teal-950 dark:text-teal-100">
                                @if ($row['type'] === 'points'){{ __('Players enter the points printed on a card or counted at the table. Negative points and decimals are allowed.') }}
                                @elseif ($row['type'] === 'count'){{ __('Players enter an item count. Only complete groups score; use a negative value for penalties.') }}
                                @elseif ($row['type'] === 'threshold'){{ __('Players enter a count. The highest threshold they reach determines their points, including penalties.') }}
                                @else{{ __('Players count each type. One of every listed type makes a complete set. Optionally add the square of each type’s count.') }}
                                @endif
                            </div>
                            @if ($row['type'] === 'sets')
                                <flux:textarea wire:model.blur="rows.{{ $index }}.inputsText" :label="__('Types in a set')" :description="__('One type per line. For example: tablets, compasses, gears. Each set needs one of each.')" rows="3" maxlength="1010" />
                            @else
                                <flux:input wire:model.blur="rows.{{ $index }}.inputsText" :label="__('Player input label (optional)')" :description="__('Leave blank to use the category name. Changing this label resets the sample values.')" maxlength="100" />
                            @endif
                            @if (in_array($row['type'], ['count', 'sets']))
                                <div class="grid gap-4 sm:grid-cols-2">
                                    <flux:input wire:model.live.debounce.400ms="rows.{{ $index }}.factor" type="number" step="0.01" min="-1000" max="1000" inputmode="text" :label="$row['type'] === 'sets' ? __('Points per complete set') : __('Points per group (negative for penalties)')" />
                                    @if ($row['type'] === 'count')<flux:input wire:model.live.debounce.400ms="rows.{{ $index }}.divisor" type="number" min="1" max="1000000" step="1" inputmode="numeric" :label="__('Items per group')" :description="__('8 coins in groups of 3 score twice.')" />@endif
                                </div>
                            @endif
                            @if ($row['type'] === 'threshold')
                                <flux:textarea wire:model.live.debounce.500ms="rows.{{ $index }}.thresholdText" :label="__('Thresholds: minimum count: points')" :description="__('One pair per line, starting at 0 and increasing. For example, 0: -1 means no items scores a penalty. The final row covers all larger counts.')" rows="6" class="[&_textarea]:font-mono" maxlength="2000" />
                            @endif
                            @if ($row['type'] === 'sets')<flux:checkbox wire:model.live="rows.{{ $index }}.squares" :label="__('Also add the square of each type’s count')" :description="__('For counts 2, 1, 1, add 4 + 1 + 1 as well as the complete-set points.')" />@endif
                            <flux:error :name="'rules.'.$index" /><flux:error :name="'rules.'.$index.'.*'" />
                        </flux:card>
                    @endforeach
                    <flux:button type="button" wire:click="addCategory" icon="plus" :disabled="count($rows) >= 30" class="min-h-11 w-full">{{ __('Add category') }}</flux:button>
                    <flux:error name="rows" /><flux:error name="categories" /><flux:error name="categories.*" /><flux:error name="rules" />
                </section>
                <flux:card class="space-y-4 rounded-2xl!">
                    <flux:heading level="2" size="lg">{{ __('Winning & ties') }}</flux:heading>
                    <flux:select wire:model.live="direction" :label="__('Winning total')"><flux:select.option value="highest">{{ __('Highest wins') }}</flux:select.option><flux:select.option value="lowest">{{ __('Lowest wins') }}</flux:select.option></flux:select>
                    <flux:input wire:model.live.debounce.400ms="tieLabel" :label="__('Tie-breaker count label (optional)')" :description="__('A separate count, never added to the score. Leave blank for shared victories.')" maxlength="100" />
                    @if ($tieLabel !== '')<flux:select wire:model.live="tieDirection" :label="__('Tie-breaker rule')"><flux:select.option value="highest">{{ __('Most wins') }}</flux:select.option><flux:select.option value="lowest">{{ __('Fewest wins') }}</flux:select.option></flux:select>@endif
                </flux:card>
                <flux:card class="space-y-4 rounded-2xl! border-t-4! border-t-coral!">
                    <flux:heading level="2" size="lg">{{ __('Sharing') }}</flux:heading>
                    <flux:checkbox wire:model.live="publish" :label="__('Publish to the shared directory')" :description="$sharedWithGroup ? __('This existing design is also available to its original group. Publishing makes it available to everyone.') : __('Leave unchecked to keep this design private. Copies start private.')" />
                    <flux:text size="sm">{{ __('Published designs can be used and copied by everyone with an account. Existing game sheets keep their original rules when you edit this design.') }}</flux:text>
                </flux:card>
            </div>
            <aside id="sample-preview" class="min-w-0 scroll-mt-24 space-y-4 rounded-2xl border border-teal-900/10 bg-white p-4 sm:p-5 lg:sticky lg:top-24 dark:border-zinc-700 dark:bg-zinc-900 lg:max-h-[calc(100dvh-8rem)] lg:overflow-y-auto" aria-labelledby="preview-heading">
                <div><p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('TRY A SAMPLE PLAYER') }}</p><flux:heading level="2" size="lg" id="preview-heading" class="mt-2">{{ __('Live scoring preview') }}</flux:heading><flux:button href="#categories-heading" variant="ghost" class="mt-2 min-h-11 lg:hidden">{{ __('Back to categories') }}</flux:button><flux:text size="sm" class="mt-2">{{ __('Change a rule or sample value to recalculate. Nothing here records a play.') }}</flux:text></div>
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
            <p class="hidden text-sm text-zinc-600 sm:block dark:text-zinc-300">{{ $publish ? __('Will publish to the directory') : __('Private design') }}</p>
            <div class="flex flex-wrap gap-2"><flux:button href="#sample-preview" class="min-h-11 lg:hidden">{{ __('Preview') }}</flux:button><flux:button variant="primary" type="submit" class="min-h-11">{{ __('Save design') }}</flux:button></div>
        </div>
    </form>
</section>
