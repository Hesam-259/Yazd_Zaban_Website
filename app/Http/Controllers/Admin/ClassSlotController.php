<?php

namespace App\Http\Controllers\Admin;

use App\Models\ClassSlot;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\AuditService;
use App\Services\SchedulingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClassSlotController extends CrudController
{
    protected function model(): string
    {
        return ClassSlot::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.class-slots';
    }

    protected function title(): string
    {
        return __('Classes');
    }

    protected function searchable(): array
    {
        return ['title', 'location'];
    }

    protected function with(): array
    {
        return ['teacher'];
    }

    protected function orderBy(): array
    {
        return ['starts_at', 'desc'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Title'), 'value' => fn ($s) => $s->title],
            ['label' => __('Instructor'), 'value' => fn ($s) => $s->teacher?->name ?? '—'],
            ['label' => __('Type'), 'value' => fn ($s) => __(ucfirst($s->type))],
            ['label' => 'Starts', 'value' => fn ($s) => locale_date($s->starts_at)],
            ['label' => 'Seats', 'value' => fn ($s) => $s->confirmedCount().' / '.$s->capacity],
            ['label' => __('Price'), 'value' => fn ($s) => $s->isFree() ? __('Free') : number_format($s->price)],
            ['label' => __('Status'), 'value' => fn ($s) => $s->is_published ? __('Published') : __('Draft')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'teacher_id', 'label' => __('Instructor'), 'type' => 'select', 'options' => fn () => User::where('role', 'teacher')->orderBy('name')->pluck('name', 'id')->all(), 'required' => true],
            ['name' => 'title', 'label' => __('Title'), 'type' => 'text', 'required' => true],
            ['name' => 'type', 'label' => __('Type'), 'type' => 'select', 'options' => ['private' => __('Private'), 'group' => __('Group')]],
            ['name' => 'level', 'label' => __('Level'), 'type' => 'select', 'options' => ['' => '—'] + array_combine(config('yazd.levels'), config('yazd.levels'))],
            ['name' => 'format', 'label' => __('Format'), 'type' => 'select', 'options' => ['online' => __('Online'), 'in_person' => __('In person')]],
            ['name' => 'starts_at', 'label' => 'Starts at (site time)', 'type' => 'datetime-local', 'required' => true],
            ['name' => 'ends_at', 'label' => 'Ends at (site time)', 'type' => 'datetime-local', 'required' => true],
            ['name' => 'capacity', 'label' => __('Capacity'), 'type' => 'number', 'required' => true],
            ['name' => 'price', 'label' => __('Price').' (Toman)', 'type' => 'number'],
            ['name' => 'location', 'label' => 'Location', 'type' => 'text'],
            ['name' => 'meeting_url', 'label' => 'Meeting URL', 'type' => 'url'],
            ['name' => 'is_published', 'label' => __('Published'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'teacher_id' => ['required', Rule::exists('users', 'id')->where(fn ($q) => $q->where('role', 'teacher')->where(fn ($x) => $x->where('is_active', true)->orWhere('id', $record?->teacher_id)))],
            'title' => ['required', 'string', 'max:150'],
            'type' => ['required', 'in:private,group'],
            'level' => ['nullable', 'in:'.implode(',', config('yazd.levels'))],
            'format' => ['required', 'in:online,in_person'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
            'price' => ['nullable', 'integer', 'min:0'],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_url' => ['nullable', 'url:http,https', 'max:500'],
            'is_published' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        $data['price'] = $data['price'] ?? 0;

        return $data;
    }

    public function store(Request $request)
    {
        $data = $this->normalize($request->validate($this->rules(null)), null, $request);
        try {
            $record = app(SchedulingService::class)->createClassSlot($data, false, false);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['record' => $e->getMessage()]);
        }
        AuditService::log($this->routePrefix().'.create', $record);

        return redirect()->route($this->routePrefix().'.index')->with('status', __('Saved.'));
    }

    public function update(Request $request, string $id)
    {
        $existing = $this->model()::query()->findOrFail($id);
        $data = $this->normalize($request->validate($this->rules($existing)), $existing, $request);
        try {
            $record = app(SchedulingService::class)->updateClassSlot($existing, $data, false);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['record' => $e->getMessage()]);
        }
        AuditService::log($this->routePrefix().'.update', $record);

        return redirect()->route($this->routePrefix().'.index')->with('status', __('Saved.'));
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->bookings()->exists()
            || Order::query()->where('orderable_type', ClassSlot::class)->where('orderable_id', $record->id)->exists()
            || Payment::query()->whereHas('order', fn ($q) => $q->where('orderable_type', ClassSlot::class)->where('orderable_id', $record->id))->exists()) {
            throw new \RuntimeException(__('This class has booking or payment history and cannot be deleted.'));
        }
    }
}
