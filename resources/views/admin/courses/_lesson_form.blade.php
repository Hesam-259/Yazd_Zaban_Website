@php($chapters = $course->chapters)
<form method="POST" action="{{ route('admin.courses.lessons.store', $course) }}" class="form-grid" style="margin-top:.8rem">
    @csrf
    <div class="field"><label>{{ __('Title') }}</label><input name="title" required></div>
    <div class="field"><label>{{ __('Type') }}</label><select name="type">@foreach(\App\Models\Lesson::TYPES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
    <div class="field"><label>{{ __('Duration') }} ({{ __('minutes') }})</label><input type="number" name="duration_minutes" min="0" max="600" value="10" required></div>
    <div class="field"><label>{{ __('Media URL') }}</label><input name="media_url" dir="ltr"></div>
    <div class="field"><label>{{ __('Content') }}</label><textarea name="content" rows="4"></textarea></div>
    <div class="field"><label>{{ __('Objectives') }}</label><textarea name="objectives" rows="2"></textarea></div>
    @if($chapters->isNotEmpty())
        <div class="field"><label>{{ __('Chapter') }}</label><select name="chapter_id"><option value="">{{ __('None') }}</option>@foreach($chapters as $ch)<option value="{{ $ch->id }}" @selected($chapter && $chapter->id === $ch->id)>{{ $ch->title }}</option>@endforeach</select></div>
    @endif
    <label class="option"><input type="checkbox" name="is_free_preview" value="1"> <span>{{ __('Free preview') }}</span></label>
    <label class="option"><input type="checkbox" name="downloadable" value="1"> <span>{{ __('Downloadable') }}</span></label>
    <button class="btn" type="submit">{{ __('Save') }}</button>
</form>
