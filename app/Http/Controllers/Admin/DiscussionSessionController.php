<?php

namespace App\Http\Controllers\Admin;

use App\Models\DiscussionSession;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\AuditService;
use App\Services\SchedulingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DiscussionSessionController extends CrudController
{
    protected function model(): string
    {
        return DiscussionSession::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.discussion-sessions';
    }

    protected function title(): string
    {
        return __('Free Discussion');
    }

    protected function searchable(): array
    {
        return ['title', 'topic', 'topic_category'];
    }

    protected function with(): array
    {
        return ['teacher'];
    }

    protected function withCount(): array
    {
        return [];
    }

    protected function indexFilters(): array
    {
        return ['status' => 'status', 'level' => 'level', 'format' => 'format'];
    }

    protected function orderBy(): array
    {
        return ['starts_at', 'desc'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Title'), 'value' => fn ($s) => $s->title],
            ['label' => __('Level'), 'value' => fn ($s) => $s->level],
            ['label' => __('Instructor'), 'value' => fn ($s) => $s->teacher?->name ?? '—'],
            ['label' => 'Starts', 'value' => fn ($s) => locale_date($s->starts_at)],
            ['label' => 'Seats', 'value' => fn ($s) => $s->confirmedCount().' / '.$s->capacity],
            ['label' => __('Price'), 'value' => fn ($s) => $s->isFree() ? __('Free') : number_format($s->finalPrice())],
            ['label' => __('Status'), 'value' => fn ($s) => $s->is_published ? __(ucfirst($s->status)) : __('Draft')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'title', 'label' => __('Title'), 'type' => 'text', 'required' => true],
            ['name' => 'slug', 'label' => 'Slug (optional)', 'type' => 'text'],
            ['name' => 'teacher_id', 'label' => __('Instructor'), 'type' => 'select', 'options' => fn () => User::where('role', 'teacher')->orderBy('name')->pluck('name', 'id')->all()],
            ['name' => 'description', 'label' => __('Description'), 'type' => 'textarea', 'rows' => 8, 'required' => true],
            ['name' => 'topic', 'label' => __('Topic'), 'type' => 'text'],
            ['name' => 'topic_category', 'label' => 'Topic category', 'type' => 'text', 'hint' => 'e.g. daily-life, work, travel, technology, exams'],
            ['name' => 'level', 'label' => __('Level'), 'type' => 'select', 'options' => array_combine(config('yazd.public_levels'), config('yazd.public_levels'))],
            ['name' => 'starts_at', 'label' => 'Starts at (site time)', 'type' => 'datetime-local', 'required' => true],
            ['name' => 'ends_at', 'label' => 'Ends at (site time)', 'type' => 'datetime-local', 'required' => true],
            ['name' => 'format', 'label' => __('Format'), 'type' => 'select', 'options' => ['online' => __('Online'), 'in_person' => __('In person')]],
            ['name' => 'meeting_url', 'label' => 'Meeting URL', 'type' => 'url', 'hint' => 'External meeting link, shown to registered students only'],
            ['name' => 'location', 'label' => 'Location', 'type' => 'text'],
            ['name' => 'capacity', 'label' => __('Capacity'), 'type' => 'number', 'required' => true],
            ['name' => 'price', 'label' => __('Price').' (Toman)', 'type' => 'number'],
            ['name' => 'sale_price', 'label' => 'Sale price (Toman)', 'type' => 'number'],
            ['name' => 'registration_deadline', 'label' => 'Registration deadline (site time)', 'type' => 'datetime-local'],
            ['name' => 'cancellation_hours', 'label' => 'Cancellation hours', 'type' => 'number'],
            ['name' => 'status', 'label' => __('Status'), 'type' => 'select', 'options' => ['scheduled' => __('Scheduled'), 'open' => __('Open'), 'cancelled' => __('Cancelled'), 'completed' => 'Completed']],
            ['name' => 'is_published', 'label' => __('Published'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'slug' => ['nullable', 'string', 'max:200', 'regex:/^[a-z0-9-]+$/', Rule::unique('discussion_sessions', 'slug')->ignore($record?->id)],
            'teacher_id' => ['nullable', Rule::exists('users', 'id')->where(fn ($q) => $q->where('role', 'teacher')->where(fn ($x) => $x->where('is_active', true)->orWhere('id', $record?->teacher_id)))],
            'description' => ['required', 'string', 'max:10000'],
            'topic' => ['nullable', 'string', 'max:200'],
            'topic_category' => ['nullable', 'string', 'max:60'],
            'level' => ['required', 'in:'.implode(',', config('yazd.public_levels'))],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'format' => ['required', 'in:online,in_person'],
            'meeting_url' => ['nullable', 'url:http,https', 'max:500'],
            'location' => ['nullable', 'string', 'max:255'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
            'price' => ['nullable', 'integer', 'min:0'],
            'sale_price' => ['nullable', 'integer', 'min:0'],
            'registration_deadline' => ['nullable', 'date'],
            'cancellation_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'status' => ['required', 'in:scheduled,open,cancelled,completed'],
            'is_published' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        if (empty($data['slug'])) {
            $data['slug'] = $this->uniqueSlug(DiscussionSession::class, $data['title'], fn ($s) => $s, $record?->id);
        }
        $data['price'] = $data['price'] ?? 0;
        $data['capacity'] = $data['capacity'] ?? 8;
        $data['created_by'] = $data['created_by'] ?? auth()->id();

        return $data;
    }

    public function store(Request $request)
    {
        $data = $this->normalize($request->validate($this->rules(null)), null, $request);
        try {
            $record = app(SchedulingService::class)->createDiscussionSession($data, false, false);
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
            $record = app(SchedulingService::class)->updateDiscussionSession($existing, $data, false, false);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['record' => $e->getMessage()]);
        }
        AuditService::log($this->routePrefix().'.update', $record);

        return redirect()->route($this->routePrefix().'.index')->with('status', __('Saved.'));
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->registrations()->exists() || $record->records()->exists()
            || Order::query()->where('orderable_type', DiscussionSession::class)->where('orderable_id', $record->id)->exists()
            || Payment::query()->whereHas('order', fn ($q) => $q->where('orderable_type', DiscussionSession::class)->where('orderable_id', $record->id))->exists()) {
            throw new \RuntimeException(__('This session has booking or payment history and cannot be deleted.'));
        }
    }
}
