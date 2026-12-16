<?php

namespace App\Actions;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type ScoringRule array{type: 'points'|'count'|'threshold'|'sets', inputs: non-empty-list<string>, factor: string, divisor: int, thresholds: list<array{minimum: int, points: string}>, squares: bool}
 * @phpstan-type Layout array{name: string, gameName: string, categories: list<string>, direction: string, tieLabel: string, tieDirection: string, version?: int, rules?: list<ScoringRule>}
 */
class ScorecardLayouts
{
    /** @return Layout */
    public function blank(): array
    {
        return ['name' => 'My scorecard', 'gameName' => '', 'categories' => ['Points'], 'direction' => 'highest', 'tieLabel' => '', 'tieDirection' => 'highest'];
    }

    /** @return ScoringRule */
    public function direct(string $label): array
    {
        return ['type' => 'points', 'inputs' => [$label], 'factor' => '1', 'divisor' => 1, 'thresholds' => [], 'squares' => false];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Layout
     */
    public function validate(array $data): array
    {
        foreach (['name', 'gameName', 'tieLabel'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        if (isset($data['categories']) && is_array($data['categories'])) {
            $data['categories'] = array_map(fn ($label) => is_string($label) ? trim($label) : $label, $data['categories']);
        }
        if (isset($data['version']) && ! isset($data['rules'])) {
            throw ValidationException::withMessages(['rules' => __('Each category needs exactly one scoring rule.')]);
        }
        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:150'], 'gameName' => ['required', 'string', 'max:255'],
            'categories' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'categories.*' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'direction' => ['required', Rule::in(['highest', 'lowest'])],
            'tieLabel' => ['present', 'nullable', 'string', 'max:100'],
            'tieDirection' => ['required', Rule::in(['highest', 'lowest'])],
            'version' => ['sometimes', 'integer', 'in:2'],
            'rules' => ['required_with:version', 'sometimes', 'array', 'list', 'min:1', 'max:30'],
            'rules.*' => ['required', 'array:type,inputs,factor,divisor,thresholds,squares'],
            'rules.*.type' => ['required', Rule::in(['points', 'count', 'threshold', 'sets'])],
            'rules.*.inputs' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'rules.*.inputs.*' => ['required', 'string', 'max:100'],
            'rules.*.factor' => ['required', 'numeric', 'decimal:0,2', 'between:-1000,1000'],
            'rules.*.divisor' => ['required', 'integer', 'between:1,1000000'],
            'rules.*.thresholds' => ['present', 'array', 'list', 'max:50'],
            'rules.*.thresholds.*' => ['array:minimum,points'],
            'rules.*.thresholds.*.minimum' => ['required', 'integer', 'between:0,1000000'],
            'rules.*.thresholds.*.points' => ['required', 'numeric', 'decimal:0,2', 'between:-1000000,1000000'],
            'rules.*.squares' => ['required', 'boolean'],
        ]);
        $validator->validate();
        $validated = $validator->validated();
        $validated['tieLabel'] = trim($validated['tieLabel'] ?? '');
        /** @var Layout $data */
        $data = $validated;
        $data['name'] = trim($data['name']);
        $data['gameName'] = trim($data['gameName']);
        $data['categories'] = array_map(trim(...), $data['categories']);
        if ($data['name'] === '' || $data['gameName'] === '' || in_array('', $data['categories'], true) || count(array_unique(array_map(mb_strtolower(...), $data['categories']))) !== count($data['categories'])) {
            throw ValidationException::withMessages(['categories' => __('Use nonempty names and unique category labels.')]);
        }
        if (isset($data['rules'])) {
            if (count($data['rules']) !== count($data['categories'])) {
                throw ValidationException::withMessages(['rules' => __('Each category needs exactly one scoring rule.')]);
            }
            foreach ($data['rules'] as $index => $rule) {
                $minimums = array_column($rule['thresholds'], 'minimum');
                if (($rule['type'] !== 'sets' && count($rule['inputs']) !== 1)
                    || ($rule['type'] === 'threshold' && ($minimums === [] || (int) $minimums[0] !== 0 || count(array_unique($minimums)) !== count($minimums) || $minimums !== array_values(collect($minimums)->sort()->all())))) {
                    throw ValidationException::withMessages(['rules.'.$index => __('Use one input per rule, or multiple for sets. Thresholds must start at zero and increase without duplicates.')]);
                }
                $data['rules'][$index]['factor'] = (string) $rule['factor'];
                $data['rules'][$index]['divisor'] = (int) $rule['divisor'];
                $data['rules'][$index]['squares'] = (bool) $rule['squares'];
                $data['rules'][$index]['thresholds'] = array_map(fn (array $threshold): array => ['minimum' => (int) $threshold['minimum'], 'points' => (string) $threshold['points']], $rule['thresholds']);
                $data['rules'][$index]['inputs'] = array_map(trim(...), $rule['inputs']);
                if (in_array('', $data['rules'][$index]['inputs'], true) || count(array_unique(array_map(mb_strtolower(...), $data['rules'][$index]['inputs']))) !== count($data['rules'][$index]['inputs'])) {
                    throw ValidationException::withMessages(['rules.'.$index => __('Use nonempty, unique input labels within each category.')]);
                }
            }
            $data['version'] = 2;
        }

        return $data;
    }

    /** @param Layout $definition
     * @return list<ScoringRule>
     */
    public function rules(array $definition): array
    {
        return $definition['rules'] ?? array_map($this->direct(...), $definition['categories']);
    }

    /** @param Layout $definition
     * @return list<array{label: string, category: string, integer: bool}>
     */
    public function inputs(array $definition): array
    {
        $inputs = [];
        foreach ($this->rules($definition) as $index => $rule) {
            foreach ($rule['inputs'] as $label) {
                $inputs[] = ['label' => $label, 'category' => $definition['categories'][$index], 'integer' => $rule['type'] !== 'points'];
            }
        }

        return $inputs;
    }

    /**
     * @param  Layout  $definition
     * @param  list<string>  $values
     * @return list<string>
     */
    public function score(array $definition, array $values): array
    {
        $inputs = $this->inputs($definition);
        $rules = ['scores' => ['required', 'array', 'list', 'size:'.count($inputs)]];
        foreach ($inputs as $index => $input) {
            $rules['scores.'.$index] = $input['integer']
                ? ['required', 'integer', 'between:0,1000000']
                : ['required', 'numeric', 'decimal:0,2', 'between:-1000000,1000000'];
        }
        Validator::make(['scores' => $values], $rules)->validate();
        $offset = 0;
        $scores = [];
        foreach ($this->rules($definition) as $rule) {
            $raw = array_slice($values, $offset, count($rule['inputs']));
            $offset += count($raw);
            $count = (int) $raw[0];
            $points = match ($rule['type']) {
                'points' => $this->cents($raw[0]),
                'count' => intdiv($count, $rule['divisor']) * $this->cents($rule['factor']),
                'threshold' => $this->threshold($rule, $count),
                'sets' => $this->sets($rule, $raw, $count),
            };
            $scores[] = $this->points($points);
        }
        if (abs(array_sum(array_map($this->cents(...), $scores))) > 999999999999) {
            throw ValidationException::withMessages(['scores' => __('The total exceeds the supported score range.')]);
        }

        return $scores;
    }

    /**
     * @param  Layout  $definition
     * @param  list<string>  $values
     * @return array{scores: list<string|null>, total: string|null, subtotal: string|null, completed: int, count: int}
     */
    public function previewScores(array $definition, array $values): array
    {
        $scores = [];
        $offset = 0;
        foreach ($this->rules($definition) as $index => $rule) {
            $raw = [];
            foreach (array_keys($rule['inputs']) as $inputIndex) {
                $raw[] = $values[$offset + $inputIndex] ?? '';
            }
            $offset += count($rule['inputs']);
            $category = array_replace($definition, ['categories' => [$definition['categories'][$index]], 'rules' => [$rule]]);
            try {
                $scores[] = $this->score($category, $raw)[0];
            } catch (ValidationException) {
                $scores[] = null;
            }
        }
        $completed = count(array_filter($scores, is_string(...)));
        $subtotal = array_sum(array_map(fn (?string $score): int => $score === null ? 0 : $this->cents($score), $scores));
        $total = null;
        if ($completed === count($scores)) {
            try {
                $completeScores = $this->score($definition, $values);
                $total = $this->points(array_sum(array_map($this->cents(...), $completeScores)));
            } catch (ValidationException) {
                $total = null;
            }
        }

        return ['scores' => $scores, 'total' => $total, 'subtotal' => abs($subtotal) > 999999999999 ? null : $this->points($subtotal), 'completed' => $completed, 'count' => count($scores)];
    }

    /**
     * @param  ScoringRule  $rule
     * @param  list<string>  $values
     */
    private function sets(array $rule, array $values, int $count): int
    {
        $squares = 0;
        foreach ($values as $value) {
            $count = min($count, (int) $value);
            $squares += (int) $value ** 2 * 100;
        }

        return $count * $this->cents($rule['factor']) + ($rule['squares'] ? $squares : 0);
    }

    /** @param ScoringRule $rule */
    private function threshold(array $rule, int $count): int
    {
        $points = 0;
        foreach ($rule['thresholds'] as $threshold) {
            if ($count >= $threshold['minimum']) {
                $points = $this->cents($threshold['points']);
            }
        }

        return $points;
    }

    public function cents(string $points): int
    {
        $negative = str_starts_with($points, '-');
        $parts = explode('.', ltrim($points, '+-'), 2);
        $value = (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');

        return $negative ? -$value : $value;
    }

    public function points(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }
}
