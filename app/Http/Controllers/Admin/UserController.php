<?php

namespace App\Http\Controllers\Admin;

use App\Models\ExerciseAttempt;
use App\Models\Refund;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends CrudController
{
    protected function model(): string
    {
        return User::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.users';
    }

    protected function title(): string
    {
        return __('Users');
    }

    protected function searchable(): array
    {
        return ['name', 'phone', 'email'];
    }

    protected function indexFilters(): array
    {
        return ['role' => 'role', 'status' => 'is_active'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Name'), 'value' => fn ($u) => $u->name],
            ['label' => __('Phone'), 'value' => fn ($u) => $u->phone ?? '—'],
            ['label' => __('Role'), 'value' => fn ($u) => __(ucfirst($u->role))],
            ['label' => __('Status'), 'value' => fn ($u) => $u->is_active ? __('Active') : __('Inactive')],
            ['label' => __('Level'), 'value' => fn ($u) => $u->cefr_level ?? '—'],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'type' => 'text', 'required' => true],
            ['name' => 'phone', 'label' => __('Phone number'), 'type' => 'text'],
            ['name' => 'email', 'label' => __('Email'), 'type' => 'email'],
            ['name' => 'role', 'label' => __('Role'), 'type' => 'select', 'options' => ['student' => __('Student'), 'teacher' => __('Teacher'), 'admin' => __('Administrator')]],
            ['name' => 'cefr_level', 'label' => __('Level'), 'type' => 'select', 'options' => ['' => '—'] + array_combine(config('yazd.levels'), config('yazd.levels'))],
            ['name' => 'locale', 'label' => __('Language'), 'type' => 'select', 'options' => ['fa' => __('Persian'), 'en' => __('English')]],
            ['name' => 'theme', 'label' => __('Theme'), 'type' => 'select', 'options' => ['system' => __('System'), 'light' => __('Light'), 'dark' => __('Dark'), 'brand' => __('Brand')]],
            ['name' => 'headline', 'label' => __('Title'), 'type' => 'text'],
            ['name' => 'bio', 'label' => __('Description'), 'type' => 'textarea'],
            ['name' => 'is_active', 'label' => __('Active'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        $id = $record?->id;

        return [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^09\d{9}$/', Rule::unique('users', 'phone')->ignore($id)],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('users', 'email')->ignore($id)],
            'role' => ['required', 'in:admin,teacher,student'],
            'cefr_level' => ['nullable', 'in:'.implode(',', config('yazd.levels'))],
            'locale' => ['required', 'in:fa,en'],
            'theme' => ['required', 'in:light,dark,brand,system'],
            'headline' => ['nullable', 'string', 'max:150'],
            'bio' => ['nullable', 'string', 'max:1500'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        if (empty($data['phone'])) {
            $data['phone'] = null;
        }
        if (empty($data['email'])) {
            $data['email'] = null;
        }

        return $data;
    }

    /** Keep at least one active administrator. Runs inside the update transaction with a row lock. */
    protected function beforeUpdate(Model $record, array $data): array
    {
        $wasActiveAdmin = $record->role === 'admin' && $record->is_active;
        $staysActiveAdmin = ($data['role'] ?? $record->role) === 'admin' && (bool) ($data['is_active'] ?? $record->is_active);
        if ($wasActiveAdmin && ! $staysActiveAdmin) {
            // Lock all active administrators in one transaction so concurrent demotions
            // cannot each see another admin and remove the last active administrator.
            $activeAdminIds = User::query()
                ->where('role', 'admin')->where('is_active', true)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $otherActiveAdmins = $activeAdminIds->contains(fn ($id) => (int) $id !== (int) $record->id);
            if (! $otherActiveAdmins) {
                throw new \RuntimeException(__('The last active administrator cannot be deactivated or changed to another role.'));
            }
        }
        if (($data['role'] ?? null) !== null && $data['role'] !== $record->role) {
            AuditService::log('admin.user.role.change', $record, ['from' => $record->role, 'to' => $data['role']]);
        }

        return $data;
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->id === auth()->id()) {
            throw new \RuntimeException(__('You cannot delete your own account.'));
        }
        if ($record->role === 'admin' && $record->is_active) {
            $activeAdminIds = User::query()
                ->where('role', 'admin')->where('is_active', true)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $otherActiveAdmins = $activeAdminIds->contains(fn ($id) => (int) $id !== (int) $record->id);
            if (! $otherActiveAdmins) {
                throw new \RuntimeException(__('The last active administrator cannot be deleted.'));
            }
        }
        $hasHistory = $record->orders()->exists()
            || $record->enrollments()->exists()
            || $record->certificates()->exists()
            || $record->submissions()->exists()
            || ExerciseAttempt::query()->where('user_id', $record->id)->exists()
            || Refund::query()->where('requested_by', $record->id)->orWhere('processed_by', $record->id)->exists();
        if ($hasHistory) {
            throw new \RuntimeException(__('This user has financial, learning or academic history and cannot be deleted. Deactivate the account instead.'));
        }
    }

    protected function afterSave(Model $record, bool $created): void
    {
        if ($created && empty($record->referral_code)) {
            $record->update(['referral_code' => strtoupper(Str::random(8))]);
        }
    }
}
