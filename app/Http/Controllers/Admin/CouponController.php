<?php

namespace App\Http\Controllers\Admin;

use App\Models\Coupon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CouponController extends CrudController
{
    protected function model(): string
    {
        return Coupon::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.coupons';
    }

    protected function title(): string
    {
        return __('Coupons');
    }

    protected function searchable(): array
    {
        return ['code'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Coupon code'), 'value' => fn ($c) => $c->code],
            ['label' => __('Type'), 'value' => fn ($c) => $c->type === 'percent' ? $c->value.'%' : number_format($c->value)],
            ['label' => 'Used', 'value' => fn ($c) => $c->used_count.($c->max_uses ? ' / '.$c->max_uses : '')],
            ['label' => 'Expires', 'value' => fn ($c) => locale_date($c->expires_at, 'Y-m-d')],
            ['label' => __('Status'), 'value' => fn ($c) => $c->is_active ? __('Active') : __('Inactive')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'code', 'label' => __('Coupon code'), 'type' => 'text', 'required' => true],
            ['name' => 'type', 'label' => __('Type'), 'type' => 'select', 'options' => ['percent' => 'Percent', 'fixed' => 'Fixed amount']],
            ['name' => 'value', 'label' => 'Value', 'type' => 'number', 'required' => true],
            ['name' => 'min_amount', 'label' => 'Minimum order', 'type' => 'number'],
            ['name' => 'max_uses', 'label' => 'Max uses (empty = unlimited)', 'type' => 'number'],
            ['name' => 'starts_at', 'label' => 'Starts at (UTC)', 'type' => 'datetime-local'],
            ['name' => 'expires_at', 'label' => 'Expires at (UTC)', 'type' => 'datetime-local'],
            ['name' => 'is_active', 'label' => __('Active'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('coupons', 'code')->ignore($record?->id)],
            'type' => ['required', 'in:percent,fixed'],
            'value' => ['required', 'integer', 'min:1', 'max:100000000'],
            'min_amount' => ['nullable', 'integer', 'min:0'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        $data['code'] = strtoupper($data['code']);
        if (($data['type'] ?? null) === 'percent' && (int) $data['value'] > 100) {
            throw new \RuntimeException('Percent coupons cannot exceed 100.');
        }

        return $data;
    }
}
