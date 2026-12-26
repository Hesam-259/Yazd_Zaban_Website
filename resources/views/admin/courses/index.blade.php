@extends('admin.layout')
@section('title', __('Courses').' | '.__('Admin panel'))
@section('admin_content')
<div class="row-between" style="margin-bottom:1rem"><h1 style="margin:0">{{ __('Courses') }}</h1><a class="btn" href="{{ route('admin.courses.create') }}">{{ __('Create') }}</a></div>
<form method="GET" class="filters">
    <div class="field"><label for="q">{{ __('Search') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
    <div class="field"><label for="status">{{ __('Status') }}</label><select id="status" name="status"><option value="">{{ __('All') }}</option>@foreach(\App\Models\Course::STATUSES as $st)<option value="{{ $st }}" @selected(request('status') === $st)>{{ $st }}</option>@endforeach</select></div>
    <button class="btn" type="submit">{{ __('Search') }}</button>
</form>
@if($courses->isEmpty())
    <div class="empty">{{ __('No results found.') }}</div>
@else
    <div class="table-wrap">
        <table>
            <thead><tr><th>{{ __('Title') }}</th><th>{{ __('Level') }}</th><th>{{ __('Instructor') }}</th><th>{{ __('Price') }} ({{ __('Toman') }})</th><th>{{ __('Students') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($courses as $course)
                <tr>
                    <td>{{ $course->title }}</td>
                    <td>{{ $course->level }}</td>
                    <td>{{ $course->teacher?->name ?? '—' }}</td>
                    <td>{{ display_number(number_format($course->finalPrice())) }}@if($course->sale_price)<span class="small muted"> ({{ display_number(number_format($course->price)) }})</span>@endif</td>
                    <td>{{ display_number($course->students_count) }}</td>
                    <td><span class="badge {{ $course->status === 'published' ? 'badge-ok' : 'badge-warn' }}">{{ $course->status }}</span></td>
                    <td>
                        <div class="btn-row">
                            <a class="btn btn-sm btn-outline" href="{{ route('admin.courses.content', $course) }}">{{ __('Course content') }}</a>
                            <a class="btn btn-sm btn-outline" href="{{ route('admin.courses.edit', $course) }}">{{ __('Edit') }}</a>
                            <form method="POST" action="{{ route('admin.courses.destroy', $course) }}" data-confirm="{{ __('Are you sure?') }}">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" type="submit">{{ __('Delete') }}</button></form>
                        </div>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    {{ $courses->links() }}
@endif
@endsection
