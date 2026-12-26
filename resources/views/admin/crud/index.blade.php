@extends('admin.layout')
@section('title', $title.' | '.__('Admin panel'))
@section('admin_content')
<div class="row-between" style="margin-bottom:1rem">
    <h1 style="margin:0">{{ $title }}</h1>
    <a class="btn" href="{{ route($prefix.'.create') }}">{{ __('Create') }}</a>
</div>
@if($searchable)
    <form method="GET" class="filters">
        <div class="field"><label for="q">{{ __('Search') }}</label><input id="q" type="search" name="q" value="{{ $q }}"></div>
        <button class="btn" type="submit">{{ __('Search') }}</button>
    </form>
@endif
@if($items->isEmpty())
    <div class="empty">{{ __('No results found.') }}</div>
@else
    <div class="table-wrap">
        <table>
            <thead><tr>@foreach($columns as $column)<th>{{ $column['label'] }}</th>@endforeach<th></th></tr></thead>
            <tbody>
            @foreach($items as $item)
                <tr>
                    @foreach($columns as $column)@php($value = ($column['value'])($item))<td>{!! is_string($value) ? e($value) : e((string) $value) !!}</td>@endforeach
                    <td>
                        <div class="btn-row">
                            <a class="btn btn-sm btn-outline" href="{{ route($prefix.'.edit', $item) }}">{{ __('Edit') }}</a>
                            <form method="POST" action="{{ route($prefix.'.destroy', $item) }}" data-confirm="{{ __('Are you sure?') }}">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" type="submit">{{ __('Delete') }}</button></form>
                        </div>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    {{ $items->links() }}
@endif
@endsection
