<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shared CRUD controller for admin resources. Subclasses describe fields, columns,
 * validation rules and small data hooks instead of duplicating boilerplate.
 */
abstract class CrudController extends Controller
{
    abstract protected function model(): string;

    /** Route name prefix, e.g. "admin.users". */
    abstract protected function routePrefix(): string;

    abstract protected function title(): string;

    /** @return array<int, array{label:string, value:callable}> */
    abstract protected function columns(): array;

    /** @return array<int, array<string, mixed>> */
    abstract protected function fields(): array;

    /** @return array<string, mixed> */
    protected function rules(?Model $record): array
    {
        return [];
    }

    protected function searchable(): array
    {
        return [];
    }

    protected function with(): array
    {
        return [];
    }

    /** @return array{0:string,1:string} */
    protected function orderBy(): array
    {
        return ['id', 'desc'];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        return $data;
    }

    protected function beforeDelete(Model $record): void {}

    /** Hook to validate or guard an update before it is written. Throw RuntimeException to reject. */
    /** Hook to adjust data or guard an update. Return the data to persist. */
    protected function beforeUpdate(Model $record, array $data): array
    {
        return $data;
    }

    protected function afterSave(Model $record, bool $created): void {}

    public function index(Request $request)
    {
        $query = $this->model()::query()->with($this->with());
        $q = trim((string) $request->input('q'));
        if ($q !== '' && $this->searchable()) {
            $query->where(function ($sub) use ($q) {
                foreach ($this->searchable() as $column) {
                    $sub->orWhere($column, 'like', "%{$q}%");
                }
            });
        }
        foreach ($this->indexFilters() as $param => $column) {
            if ($request->filled($param)) {
                $query->where($column, $request->input($param));
            }
        }
        [$column, $direction] = $this->orderBy();
        $items = $query->orderBy($column, $direction)->paginate(20)->withQueryString();

        return view('admin.crud.index', [
            'items' => $items,
            'columns' => $this->columns(),
            'prefix' => $this->routePrefix(),
            'title' => $this->title(),
            'q' => $q,
            'searchable' => (bool) $this->searchable(),
        ]);
    }

    /** Optional simple filters: query param => database column. */
    protected function indexFilters(): array
    {
        return [];
    }

    public function create()
    {
        return view('admin.crud.form', [
            'record' => null,
            'fields' => $this->fields(),
            'prefix' => $this->routePrefix(),
            'title' => $this->title(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->normalize($request->validate($this->rules(null)), null, $request);
        try {
            $record = DB::transaction(function () use ($data) {
                $record = $this->model()::create($data);
                $this->afterSave($record, true);

                return $record;
            });
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['record' => $e->getMessage()]);
        }
        AuditService::log($this->routePrefix().'.create', $record);

        return redirect()->route($this->routePrefix().'.index')->with('status', __('Saved.'));
    }

    public function edit(string $id)
    {
        $record = $this->model()::query()->findOrFail($id);

        return view('admin.crud.form', [
            'record' => $record,
            'fields' => $this->fields(),
            'prefix' => $this->routePrefix(),
            'title' => $this->title(),
        ]);
    }

    public function update(Request $request, string $id)
    {
        $data = $this->normalize($request->validate($this->rules($this->model()::query()->find($id) ?? new ($this->model())())), $this->model()::query()->find($id), $request);
        try {
            $record = DB::transaction(function () use ($id, $data) {
                $record = $this->model()::query()->lockForUpdate()->findOrFail($id);
                $data = $this->beforeUpdate($record, $data);
                $record->update($data);
                $this->afterSave($record, false);

                return $record;
            });
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['record' => $e->getMessage()]);
        }
        AuditService::log($this->routePrefix().'.update', $record);

        return redirect()->route($this->routePrefix().'.index')->with('status', __('Saved.'));
    }

    public function destroy(Request $request, string $id)
    {
        try {
            $record = DB::transaction(function () use ($id) {
                $record = $this->model()::query()->lockForUpdate()->findOrFail($id);
                $this->beforeDelete($record);
                $record->delete();

                return $record;
            });
        } catch (\RuntimeException $e) {
            return back()->withErrors(['record' => $e->getMessage()]);
        }
        AuditService::log($this->routePrefix().'.delete', $record, ['label' => (string) ($record->getAttributes()['title'] ?? $record->getAttributes()['name'] ?? $record->getKey())]);

        return redirect()->route($this->routePrefix().'.index')->with('status', __('Saved.'));
    }

    /** Apply checkbox/date/transformer handling from the field definitions. */
    protected function normalize(array $data, ?Model $record, Request $request): array
    {
        foreach ($this->fields() as $field) {
            $name = $field['name'];
            $type = $field['type'] ?? 'text';
            if ($type === 'checkbox') {
                $data[$name] = $request->boolean($name);
            } elseif (array_key_exists('to_model', $field)) {
                $data[$name] = ($field['to_model'])($data[$name] ?? null);
            } elseif ($type === 'datetime-local') {
                // Form input is in the site timezone; store UTC. utc_to_local_input reverses it for display.
                $value = $data[$name] ?? null;
                $data[$name] = ($value === null || $value === '') ? null : local_to_utc($value);
            } elseif ($type === 'password' && empty($data[$name])) {
                unset($data[$name]);
            } elseif ($type === 'file') {
                unset($data[$name]);
            }
        }

        return $this->prepareData($data, $record, $request);
    }

    protected function uniqueSlug(string $model, string $source, callable $transform, ?int $ignoreId = null): string
    {
        $base = Str::slug($source) ?: Str::lower(Str::random(6));
        $slug = $transform($base);
        $i = 2;
        while ($model::query()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $transform($base.'-'.$i++);
        }

        return $slug;
    }
}
