<?php

namespace App\Http\Controllers\Admin;

use App\Models\PlacementQuestion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PlacementQuestionController extends CrudController
{
    protected function model(): string
    {
        return PlacementQuestion::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.placement-questions';
    }

    protected function title(): string
    {
        return __('Placement test');
    }

    protected function orderBy(): array
    {
        return ['position', 'asc'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Questions'), 'value' => fn ($q) => Str::limit($q->question, 90)],
            ['label' => __('Level'), 'value' => fn ($q) => $q->level],
            ['label' => 'Answer', 'value' => fn ($q) => $q->correct_answer],
            ['label' => 'Points', 'value' => fn ($q) => $q->points],
            ['label' => __('Status'), 'value' => fn ($q) => $q->is_active ? __('Active') : __('Inactive')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'level', 'label' => __('Level'), 'type' => 'select', 'options' => array_combine(config('yazd.levels'), config('yazd.levels'))],
            ['name' => 'type', 'label' => __('Type'), 'type' => 'select', 'options' => ['multiple_choice' => 'Multiple choice', 'fill_blank' => 'Fill in the blank']],
            ['name' => 'question', 'label' => __('Questions'), 'type' => 'textarea', 'required' => true],
            ['name' => 'options', 'label' => 'Options (one per line)', 'type' => 'textarea',
                'from_model' => fn ($v) => implode("\n", (array) ($v ?? [])),
                'to_model' => fn ($v) => array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $v))))],
            ['name' => 'correct_answer', 'label' => 'Correct answer', 'type' => 'text', 'required' => true],
            ['name' => 'explanation', 'label' => __('Explanation'), 'type' => 'textarea'],
            ['name' => 'points', 'label' => 'Points', 'type' => 'number'],
            ['name' => 'position', 'label' => 'Position', 'type' => 'number'],
            ['name' => 'is_active', 'label' => __('Active'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'level' => ['required', 'in:'.implode(',', config('yazd.levels'))],
            'type' => ['required', 'in:multiple_choice,fill_blank'],
            'question' => ['required', 'string', 'max:3000'],
            'options' => ['nullable', 'string', 'max:3000'],
            'correct_answer' => ['required', 'string', 'max:500'],
            'explanation' => ['nullable', 'string', 'max:2000'],
            'points' => ['nullable', 'integer', 'min:1', 'max:100'],
            'position' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        $data['points'] = $data['points'] ?? 1;

        return $data;
    }
}
