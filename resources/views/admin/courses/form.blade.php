@extends('admin.layout')
@section('title', ($course ? __('Edit') : __('Create')).' | '.__('Courses'))
@section('admin_content')
<nav class="small muted"><a href="{{ route('admin.courses.index') }}">{{ __('Courses') }}</a></nav>
<h1>{{ $course ? __('Edit') : __('Create') }} — {{ __('Courses') }}</h1>
<form method="POST" action="{{ $course ? route('admin.courses.update', $course) : route('admin.courses.store') }}" class="card form-grid">
    @csrf
    @if($course) @method('PUT') @endif
    <div class="field"><label for="title">{{ __('Title') }}</label><input id="title" name="title" value="{{ old('title', $course->title ?? '') }}" required></div>
    <div class="field"><label for="slug">Slug</label><input id="slug" name="slug" dir="ltr" value="{{ old('slug', $course->slug ?? '') }}" placeholder="auto"></div>
    <div class="field"><label for="subtitle">Subtitle</label><input id="subtitle" name="subtitle" value="{{ old('subtitle', $course->subtitle ?? '') }}"></div>
    <div class="field"><label for="description">{{ __('Description') }}</label><textarea id="description" name="description" rows="6" required>{{ old('description', $course->description ?? '') }}</textarea></div>
    <div class="field"><label for="level">{{ __('Level') }}</label><select id="level" name="level">@foreach($levels as $lv)<option value="{{ $lv }}" @selected(old('level', $course->level ?? 'B1') === $lv)>{{ $lv }}</option>@endforeach</select></div>
    <div class="field"><label for="category_id">{{ __('Category') }}</label><select id="category_id" name="category_id"><option value="">—</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected((string) old('category_id', $course->category_id ?? '') === (string) $category->id)>{{ $category->name() }}</option>@endforeach</select></div>
    <div class="field"><label for="teacher_id">{{ __('Instructor') }}</label><select id="teacher_id" name="teacher_id"><option value="">—</option>@foreach($teachers as $teacher)<option value="{{ $teacher->id }}" @selected((string) old('teacher_id', $course->teacher_id ?? '') === (string) $teacher->id)>{{ $teacher->name }}</option>@endforeach</select></div>
    <div class="field"><label for="price">{{ __('Price') }} ({{ __('Toman') }})</label><input id="price" type="number" name="price" min="0" value="{{ old('price', $course->price ?? 0) }}" required></div>
    <div class="field"><label for="sale_price">{{ __('Sale price') }} ({{ __('Toman') }})</label><input id="sale_price" type="number" name="sale_price" min="0" value="{{ old('sale_price', $course->sale_price ?? '') }}"></div>
    <div class="field"><label for="thumbnail">{{ __('Thumbnail') }} URL</label><input id="thumbnail" name="thumbnail" dir="ltr" value="{{ old('thumbnail', $course->thumbnail ?? '') }}"></div>
    <div class="field"><label for="objectives">{{ __('Objectives') }} ({{ __('one per line') }})</label><textarea id="objectives" name="objectives">{{ old('objectives', implode("\n", (array) ($course->objectives ?? []))) }}</textarea></div>
    <div class="field"><label for="prerequisites">{{ __('Prerequisites') }}</label><textarea id="prerequisites" name="prerequisites">{{ old('prerequisites', $course->prerequisites ?? '') }}</textarea></div>
    <div class="field"><label for="status">{{ __('Status') }}</label><select id="status" name="status">@foreach($statuses as $st)<option value="{{ $st }}" @selected(old('status', $course->status ?? 'draft') === $st)>{{ $st }}</option>@endforeach</select></div>
    <div class="field"><label for="completion_min_watch_percent">{{ __('Completion watch percent') }} (%)</label><input id="completion_min_watch_percent" type="number" name="completion_min_watch_percent" min="1" max="100" value="{{ old('completion_min_watch_percent', $course->completion_min_watch_percent ?? 80) }}" required></div>
    <label class="option"><input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $course->is_featured ?? false))> <span>Featured</span></label>
    <label class="option"><input type="checkbox" name="completion_require_exercises" value="1" @checked(old('completion_require_exercises', $course->completion_require_exercises ?? false))> <span>{{ __('Required exercises') }}</span></label>
    <label class="option"><input type="checkbox" name="certificate_enabled" value="1" @checked(old('certificate_enabled', $course->certificate_enabled ?? true))> <span>{{ __('Certificate') }}</span></label>
    <div class="btn-row"><button class="btn" type="submit">{{ __('Save') }}</button><a class="btn btn-ghost" href="{{ route('admin.courses.index') }}">{{ __('Cancel') }}</a></div>
</form>
@endsection
