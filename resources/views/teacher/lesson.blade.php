@extends('layouts.app')
@section('title', $lesson->title.' | '.__('Teacher panel'))
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('teacher.courses') }}">{{ __('My courses') }}</a> / <a href="{{ route('teacher.course', $course) }}">{{ $course->title }}</a></nav>
    <h1>{{ __('Edit lesson') }}: {{ $lesson->title }}</h1>
    <form method="POST" action="{{ route('teacher.lesson.update', [$course, $lesson]) }}" class="card form-grid">
        @csrf @method('PUT')
        <div class="field"><label for="title">{{ __('Title') }}</label><input id="title" name="title" value="{{ old('title', $lesson->title) }}" required></div>
        <div class="field"><label for="type">{{ __('Type') }}</label><select id="type" name="type">@foreach(\App\Models\Lesson::TYPES as $key => $label)<option value="{{ $key }}" @selected(old('type', $lesson->type) === $key)>{{ $label }}</option>@endforeach</select></div>
        <div class="field"><label for="duration_minutes">{{ __('Duration') }} ({{ __('minutes') }})</label><input id="duration_minutes" type="number" min="0" max="600" name="duration_minutes" value="{{ old('duration_minutes', $lesson->duration_minutes) }}" required></div>
        <div class="field"><label for="media_url">{{ __('Media URL') }}</label><input id="media_url" type="url" name="media_url" dir="ltr" value="{{ old('media_url', $lesson->media_url) }}"></div>
        <div class="field"><label for="objectives">{{ __('Objectives') }}</label><textarea id="objectives" name="objectives">{{ old('objectives', $lesson->objectives) }}</textarea></div>
        <div class="field"><label for="content">{{ __('Content') }}</label><textarea id="content" name="content" rows="10">{{ old('content', $lesson->content) }}</textarea></div>
        <label class="option"><input type="checkbox" name="is_free_preview" value="1" @checked(old('is_free_preview', $lesson->is_free_preview))> <span>{{ __('Free preview') }}</span></label>
        <label class="option"><input type="checkbox" name="downloadable" value="1" @checked(old('downloadable', $lesson->downloadable))> <span>{{ __('Downloadable') }}</span></label>
        <button class="btn" type="submit">{{ __('Save') }}</button>
    </form>
</section>
@endsection
