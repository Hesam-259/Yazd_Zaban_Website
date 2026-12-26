@extends('admin.layout')
@section('title', __('Course content').' | '.$course->title)
@section('admin_content')
<nav class="small muted"><a href="{{ route('admin.courses.index') }}">{{ __('Courses') }}</a> / {{ $course->title }}</nav>
<div class="row-between" style="margin:.6rem 0 1rem"><h1 style="margin:0">{{ __('Course content') }}: {{ $course->title }}</h1><a class="btn btn-outline" href="{{ route('admin.courses.edit', $course) }}">{{ __('Edit') }}</a></div>
@if($errors->any())<div class="alert alert-error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<div class="two-col">
    <div class="stack">
        @forelse($course->chapters as $chapter)
            <div class="card">
                <div class="row-between">
                    <form method="POST" action="{{ route('admin.courses.chapters.update', [$course, $chapter]) }}" class="btn-row">@csrf @method('PUT')<input name="title" value="{{ $chapter->title }}" aria-label="{{ __('Title') }}" required><button class="btn btn-sm btn-outline" type="submit">{{ __('Save') }}</button></form>
                    <div class="btn-row">
                        <form method="POST" action="{{ route('admin.courses.chapters.move', [$course, $chapter, 'up']) }}">@csrf<button class="btn btn-sm btn-ghost" type="submit">↑</button></form>
                        <form method="POST" action="{{ route('admin.courses.chapters.move', [$course, $chapter, 'down']) }}">@csrf<button class="btn btn-sm btn-ghost" type="submit">↓</button></form>
                        <form method="POST" action="{{ route('admin.courses.chapters.destroy', [$course, $chapter]) }}" data-confirm="{{ __('Are you sure?') }}">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" type="submit">{{ __('Delete') }}</button></form>
                    </div>
                </div>
                @foreach($chapter->lessons as $lesson)
                    <div class="lesson-row">
                        <div class="grow"><strong>{{ $lesson->title }}</strong><div class="small muted">{{ \App\Models\Lesson::TYPES[$lesson->type] ?? $lesson->type }} · {{ display_number($lesson->duration_minutes) }} {{ __('minutes') }} @if($lesson->is_free_preview)· <span class="badge">{{ __('Free preview') }}</span>@endif</div></div>
                        <div class="btn-row">
                            <form method="POST" action="{{ route('admin.courses.lessons.move', [$course, $lesson, 'up']) }}">@csrf<button class="btn btn-sm btn-ghost" type="submit">↑</button></form>
                            <form method="POST" action="{{ route('admin.courses.lessons.move', [$course, $lesson, 'down']) }}">@csrf<button class="btn btn-sm btn-ghost" type="submit">↓</button></form>
                            <a class="btn btn-sm btn-outline" href="{{ route('admin.courses.lessons.edit', [$course, $lesson]) }}">{{ __('Edit') }}</a>
                            <form method="POST" action="{{ route('admin.courses.lessons.destroy', [$course, $lesson]) }}" data-confirm="{{ __('Are you sure?') }}">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" type="submit">{{ __('Delete') }}</button></form>
                        </div>
                    </div>
                @endforeach
                <details style="margin-top:.8rem">
                    <summary class="btn btn-sm btn-outline" style="display:inline-flex">{{ __('Add lesson') }} — {{ $chapter->title }}</summary>
                    @include('admin.courses._lesson_form', ['chapter' => $chapter])
                </details>
            </div>
        @empty
            <div class="empty">{{ __('No items yet.') }}</div>
        @endforelse
        @if($course->lessons->whereNull('chapter_id')->isNotEmpty())
            <div class="card">
                <h2>{{ __('Uncategorised lessons') }}</h2>
                @foreach($course->lessons->whereNull('chapter_id') as $lesson)
                    <div class="lesson-row">
                        <div class="grow"><strong>{{ $lesson->title }}</strong></div>
                        <div class="btn-row">
                            <a class="btn btn-sm btn-outline" href="{{ route('admin.courses.lessons.edit', [$course, $lesson]) }}">{{ __('Edit') }}</a>
                            <form method="POST" action="{{ route('admin.courses.lessons.destroy', [$course, $lesson]) }}" data-confirm="{{ __('Are you sure?') }}">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" type="submit">{{ __('Delete') }}</button></form>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
    <aside class="stack">
        <div class="card">
            <h2>{{ __('Add chapter') }}</h2>
            <form method="POST" action="{{ route('admin.courses.chapters.store', $course) }}" class="form-grid">@csrf<div class="field"><label for="chapter_title">{{ __('Title') }}</label><input id="chapter_title" name="title" required></div><button class="btn" type="submit">{{ __('Save') }}</button></form>
        </div>
        <div class="card">
            <h2>{{ __('Add lesson') }}</h2>
            @include('admin.courses._lesson_form', ['chapter' => null])
        </div>
    </aside>
</div>
@endsection
