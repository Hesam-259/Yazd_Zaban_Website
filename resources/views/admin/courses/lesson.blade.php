@extends('admin.layout')
@section('title', __('Edit lesson').' | '.$course->title)
@section('admin_content')
<nav class="small muted"><a href="{{ route('admin.courses.index') }}">{{ __('Courses') }}</a> / <a href="{{ route('admin.courses.content', $course) }}">{{ $course->title }}</a></nav>
<h1>{{ __('Edit lesson') }}: {{ $lesson->title }}</h1>
<form method="POST" action="{{ route('admin.courses.lessons.update', [$course, $lesson]) }}" class="card form-grid">
    @csrf @method('PUT')
    <div class="field"><label for="title">{{ __('Title') }}</label><input id="title" name="title" value="{{ old('title', $lesson->title) }}" required></div>
    <div class="field"><label for="type">{{ __('Type') }}</label><select id="type" name="type">@foreach(\App\Models\Lesson::TYPES as $key => $label)<option value="{{ $key }}" @selected(old('type', $lesson->type) === $key)>{{ $label }}</option>@endforeach</select></div>
    <div class="field"><label for="chapter_id">{{ __('Chapter') }}</label><select id="chapter_id" name="chapter_id"><option value="">{{ __('None') }}</option>@foreach($course->chapters as $chapter)<option value="{{ $chapter->id }}" @selected((string) old('chapter_id', $lesson->chapter_id) === (string) $chapter->id)>{{ $chapter->title }}</option>@endforeach</select></div>
    <div class="field"><label for="duration_minutes">{{ __('Duration') }} ({{ __('minutes') }})</label><input id="duration_minutes" type="number" name="duration_minutes" min="0" max="600" value="{{ old('duration_minutes', $lesson->duration_minutes) }}" required></div>
    <div class="field"><label for="media_url">{{ __('Media URL') }}</label><input id="media_url" name="media_url" dir="ltr" value="{{ old('media_url', $lesson->media_url) }}"></div>
    <div class="field"><label for="attachment_path">{{ __('Attachment path') }}</label><input id="attachment_path" name="attachment_path" dir="ltr" value="{{ old('attachment_path', $lesson->attachment_path) }}"></div>
    <div class="field"><label for="objectives">{{ __('Objectives') }}</label><textarea id="objectives" name="objectives">{{ old('objectives', $lesson->objectives) }}</textarea></div>
    <div class="field"><label for="content">{{ __('Content') }}</label><textarea id="content" name="content" rows="12">{{ old('content', $lesson->content) }}</textarea></div>
    <label class="option"><input type="checkbox" name="is_free_preview" value="1" @checked(old('is_free_preview', $lesson->is_free_preview))> <span>{{ __('Free preview') }}</span></label>
    <label class="option"><input type="checkbox" name="downloadable" value="1" @checked(old('downloadable', $lesson->downloadable))> <span>{{ __('Downloadable') }}</span></label>
    <div class="btn-row"><button class="btn" type="submit">{{ __('Save') }}</button><a class="btn btn-ghost" href="{{ route('admin.courses.content', $course) }}">{{ __('Cancel') }}</a></div>
</form>
@endsection
