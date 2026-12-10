<?php

use App\Actions\ManageScorecardDesigns;
use App\Actions\ScorecardLayouts;
use App\Models\ScorecardTemplate;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Scorecard designer')] class extends Component {
    #[Locked]
    public ?int $templateId = null;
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
                $this->rows[] = ['label' => $definition['categories'][$index], 'type' => $rule['type'], 'inputsText' => implode("\n", $rule['inputs']),
                    'factor' => $rule['factor'], 'divisor' => $rule['divisor'], 'squares' => $rule['squares'],
                    'thresholdText' => implode("\n", array_map(fn (array $item): string => $item['minimum'].': '.$item['points'], $rule['thresholds']))];
            }
        } else {
            $this->addCategory();
        }
    }

    public function updatedRows(): void
    {
        $this->previewScores = [];
    }

    public function updatedPreviewValues(): void
    {
        $this->previewScores = [];
    }

    public function addCategory(): void
    {
        if (count($this->rows) < 30) {
            $this->rows[] = ['label' => '', 'type' => 'points', 'inputsText' => '', 'factor' => '1', 'divisor' => 1, 'thresholdText' => "0: -1\n1: 1\n2: 2\n3: 3\n4: 4", 'squares' => false];
        }
        $this->previewScores = [];
    }

    public function removeCategory(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
        $this->previewScores = [];
        $this->previewValues = [];
    }

    protected function definition(): array
    {
        $this->validate([
            'rows' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'rows.*' => ['required', 'array:label,type,inputsText,factor,divisor,thresholdText,squares'],
            'rows.*.type' => ['required', 'string', 'in:points,count,threshold,sets'],
            'rows.*.factor' => ['required', 'numeric', 'decimal:0,2'],
            'rows.*.divisor' => ['required', 'integer'],
            'rows.*.squares' => ['required', 'boolean'],
            'rows.*.label' => ['required', 'string', 'max:100'],
            'rows.*.inputsText' => ['nullable', 'string', 'max:1010'],
            'rows.*.thresholdText' => ['nullable', 'string', 'max:2000'],
        ]);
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

        return $this->layouts->validate(['version' => 2, 'name' => $this->name, 'gameName' => $this->gameName, 'categories' => array_column($this->rows, 'label'),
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
        $saved = $designs->save(Auth::user(), $this->definition(), $this->description, $this->publish, $template, $this->revision);
        Flux::toast(text: __('Scorecard design saved.'));
        $this->redirectRoute('scorecard-designs.show', ['template' => $saved], navigate: true);
    }
}; ?>

<section class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <flux:breadcrumbs><flux:breadcrumbs.item :href="route('scorecard-designs.index')" wire:navigate>{{ __('Scorecard directory') }}</flux:breadcrumbs.item><flux:breadcrumbs.item>{{ __('Designer') }}</flux:breadcrumbs.item></flux:breadcrumbs>
    <flux:heading level="1" size="xl">{{ $templateId ? __('Edit your scorecard design') : __('Create a scorecard design') }}</flux:heading>
    <flux:text>{{ __('Build scoring rules once, then reuse the design for any group. Published designs can be used and copied by everyone with an account. Saved games keep their original rules.') }}</flux:text>
    <form wire:submit="save" class="space-y-6">
        <flux:card class="space-y-4">
            <flux:input wire:model="name" :label="__('Design name / edition')" maxlength="150" />
            <flux:input wire:model="gameName" :label="__('Game name')" maxlength="255" />
            <flux:textarea wire:model="description" :label="__('Instructions and edition notes')" maxlength="3000" />
            <flux:checkbox wire:model="publish" :label="__('Publish to the shared directory')" :description="$sharedWithGroup ? __('This existing design is also available to its original group. Publishing makes it available to everyone.') : __('Leave unchecked to keep this design private. Copies start private.')" />
            <flux:select wire:model="direction" :label="__('Winning total')"><flux:select.option value="highest">{{ __('Highest wins') }}</flux:select.option><flux:select.option value="lowest">{{ __('Lowest wins') }}</flux:select.option></flux:select>
            <flux:input wire:model="tieLabel" :label="__('Tie-breaker count label (optional)')" :description="__('Players enter a separate count. Leave blank for shared victories.')" maxlength="100" />
            <flux:select wire:model="tieDirection" :label="__('Tie-breaker rule')"><flux:select.option value="highest">{{ __('Most wins') }}</flux:select.option><flux:select.option value="lowest">{{ __('Fewest wins') }}</flux:select.option></flux:select>
        </flux:card>
        <flux:heading level="2" size="lg">{{ __('Scoring categories') }}</flux:heading>
        <flux:text>{{ __('Use direct points for printed bonuses or scores you calculate at the table. Counts can become points or penalties. Sets award points for each complete set of the listed types, with optional squares of each count.') }}</flux:text>
        @foreach ($rows as $index => $row)
            <flux:card wire:key="design-category-{{ $index }}" class="space-y-4">
                <flux:input wire:model.blur="rows.{{ $index }}.label" :label="__('Category :number', ['number' => $index + 1])" maxlength="100" />
                <flux:select wire:model.live="rows.{{ $index }}.type" :label="__('Scoring rule')"><flux:select.option value="points">{{ __('Direct points (signed decimals)') }}</flux:select.option><flux:select.option value="count">{{ __('Points per count / group of items') }}</flux:select.option><flux:select.option value="threshold">{{ __('Threshold table') }}</flux:select.option><flux:select.option value="sets">{{ __('Matching sets / squares') }}</flux:select.option></flux:select>
                <flux:textarea wire:model.blur="rows.{{ $index }}.inputsText" :label="__('Input labels')" :description="$row['type'] === 'sets' ? __('One type per line, such as tablets, compasses, gears. A set contains one of each.') : __('One label; leave blank to use the category name.')" rows="2" />
                @if (in_array($row['type'], ['count', 'sets']))
                    <flux:input wire:model="rows.{{ $index }}.factor" type="number" step="0.01" :label="$row['type'] === 'sets' ? __('Points per complete set') : __('Points per group (negative for penalties)')" />
                @endif
                @if ($row['type'] === 'count')<flux:input wire:model="rows.{{ $index }}.divisor" type="number" min="1" step="1" :label="__('Items per group')" :description="__('Only complete groups score: 8 coins in groups of 3 score twice.')" />@endif
                @if ($row['type'] === 'threshold')<flux:textarea wire:model="rows.{{ $index }}.thresholdText" :label="__('Thresholds: minimum count: points')" :description="__('Start at 0 and increase. The last reached threshold determines the points; the final row also covers all larger counts.')" rows="6" />@endif
                @if ($row['type'] === 'sets')<flux:checkbox wire:model="rows.{{ $index }}.squares" :label="__('Also add the square of each type’s count')" />@endif
                <flux:error :name="'rules.'.$index" /><flux:error :name="'rules.'.$index.'.*'" />
                <flux:button type="button" wire:click="removeCategory({{ $index }})">{{ __('Remove category') }}</flux:button>
            </flux:card>
        @endforeach
        <flux:button type="button" wire:click="addCategory">{{ __('Add category') }}</flux:button>
        <flux:error name="categories" /><flux:error name="categories.*" /><flux:error name="rules" /><flux:error name="design" />
        <flux:card class="space-y-4">
            <flux:heading level="2">{{ __('Try the scoring rules') }}</flux:heading>
            <flux:text>{{ __('Enter a sample player’s values and calculate before sharing your design.') }}</flux:text>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($this->testInputs as $index => $input)<flux:input wire:model="previewValues.{{ $index }}" type="number" :step="$input['integer'] ? '1' : '0.01'" :label="$input['label'] ?: __('Sample value')" wire:key="preview-input-{{ $index }}" />@endforeach
            </div>
            <flux:error name="scores" /><flux:error name="scores.*" />
            <flux:button type="button" wire:click="preview">{{ __('Calculate sample') }}</flux:button>
            @foreach ($previewScores as $index => $score)<flux:text wire:key="preview-score-{{ $index }}">{{ $rows[$index]['label'] }}: {{ $score }}</flux:text>@endforeach
        </flux:card>
        <flux:button variant="primary" type="submit">{{ __('Save scorecard design') }}</flux:button>
    </form>
</section>
