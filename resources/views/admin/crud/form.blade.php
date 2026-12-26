@extends('admin.layout')
@section('title', $title.' | '.__('Admin panel'))
@section('admin_content')
<nav class="small muted"><a href="{{ route($prefix.'.index') }}">{{ $title }}</a></nav>
<h1>{{ $record ? __('Edit') : __('Create') }} — {{ $title }}</h1>
<form method="POST" action="{{ $record ? route($prefix.'.update', $record) : route($prefix.'.store') }}" class="card form-grid">
    @csrf
    @if($record) @method('PUT') @endif
    @foreach($fields as $field)
        @php($type = $field['type'] ?? 'text')
        @php($name = $field['name'])
        @php($raw = old($name, $record ? $record->{$name} : null))
        @php($value = isset($field['from_model']) ? ($field['from_model'])($raw) : $raw)
        @php($options = isset($field['options']) ? (is_callable($field['options']) && ! is_array($field['options']) ? ($field['options'])() : $field['options']) : [])
        @if($type === 'checkbox')
            <label class="option"><input type="checkbox" name="{{ $name }}" value="1" @checked(old($name, $record ? (bool) $record->{$name} : false))> <span>{{ $field['label'] }}</span></label>
        @else
            <div class="field">
                <label for="{{ $name }}">{{ $field['label'] }}@if(! empty($field['required'])) *@endif</label>
                @if($type === 'textarea')
                    <textarea id="{{ $name }}" name="{{ $name }}" rows="{{ $field['rows'] ?? 4 }}" @if(! empty($field['required'])) required @endif>{{ $value }}</textarea>
                @elseif($type === 'select')
                    <select id="{{ $name }}" name="{{ $name }}">
                        @foreach($options as $optValue => $optLabel)
                            <option value="{{ $optValue }}" @selected((string) old($name, $record ? $record->{$name} : '') === (string) $optValue)>{{ $optLabel }}</option>
                        @endforeach
                    </select>
                @elseif($type === 'datetime-local')
                    <input id="{{ $name }}" type="datetime-local" name="{{ $name }}" value="{{ $value ? \Illuminate\Support\Carbon::parse($value)->format('Y-m-d\TH:i') : '' }}">
                @else
                    <input id="{{ $name }}" type="{{ in_array($type, ['number', 'email', 'url'], true) ? $type : 'text' }}" name="{{ $name }}" value="{{ $value }}" @if($type === 'number') step="any" @endif @if(! empty($field['required'])) required @endif>
                @endif
                @if(! empty($field['hint']))<span class="small muted">{{ $field['hint'] }}</span>@endif
            </div>
        @endif
    @endforeach
    <div class="btn-row">
        <button class="btn" type="submit">{{ __('Save') }}</button>
        <a class="btn btn-ghost" href="{{ route($prefix.'.index') }}">{{ __('Cancel') }}</a>
    </div>
</form>
@endsection
