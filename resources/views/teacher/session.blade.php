@extends('layouts.app')
@section('title', $session->title.' | '.__('Teacher panel'))
@section('content')
<section class="section container">
    <div class="dash-head"><div><nav class="small muted"><a href="{{ route('teacher.sessions') }}">{{ __('Free Discussion') }}</a></nav><h1 style="margin:.3rem 0">{{ $session->title }}</h1><p class="muted" style="margin:0">{{ locale_date($session->starts_at) }} · {{ $session->level }} · {{ __('Capacity') }}: {{ display_number($session->capacity) }}</p></div></div>
    @include('teacher._nav')
    @if(session('status'))<div class="alert">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="alert alert-error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    @if($registrations->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        @foreach($registrations as $registration)
            @php($record = $records[$registration->user_id] ?? null)
            @php($uid = 'u'.$registration->user_id)
            <div class="card stack" style="margin-bottom:1rem">
                <div class="row-between"><div><strong>{{ $registration->user->name }}</strong> <span class="small muted ltr">{{ $registration->user->phone }}</span></div><span class="badge {{ $registration->status === 'attended' ? 'badge-ok' : '' }}">{{ $registration->status }}</span></div>
                <details @if(! $record) open @endif>
                    <summary class="btn btn-sm btn-outline" style="display:inline-flex">{{ $record ? __('Edit record') : __('Add record') }}</summary>
                    <form method="POST" action="{{ route('teacher.session.record', $session) }}" class="form-grid" style="margin-top:.8rem">
                        @csrf
                        <input type="hidden" name="user_id" value="{{ $registration->user_id }}">
                        <div class="field"><label for="attendance_{{ $uid }}">{{ __('Attendance') }}</label><select id="attendance_{{ $uid }}" name="attendance">@foreach(['present' => __('Present'), 'absent' => __('Absent'), 'late' => __('Late')] as $key => $label)<option value="{{ $key }}" @selected(($record->attendance ?? 'present') === $key)>{{ $label }}</option>@endforeach</select></div>
                        <div class="field"><label for="summary_{{ $uid }}">{{ __('Session summary') }}</label><textarea id="summary_{{ $uid }}" name="summary">{{ $record->summary ?? '' }}</textarea></div>
                        <div class="field"><label for="public_feedback_{{ $uid }}">{{ __('Public feedback') }}</label><textarea id="public_feedback_{{ $uid }}" name="public_feedback">{{ $record->public_feedback ?? '' }}</textarea></div>
                        <div class="field"><label for="common_mistakes_{{ $uid }}">{{ __('Common mistakes') }}</label><textarea id="common_mistakes_{{ $uid }}" name="common_mistakes">{{ $record->common_mistakes ?? '' }}</textarea></div>
                        <div class="field"><label for="follow_up_{{ $uid }}">{{ __('Follow-up exercise') }}</label><select id="follow_up_{{ $uid }}" name="follow_up_exercise_id"><option value="">{{ __('None') }}</option>@foreach($exercises as $exercise)<option value="{{ $exercise->id }}" @selected(($record->follow_up_exercise_id ?? null) === $exercise->id)>{{ $exercise->title }} ({{ $exercise->level }})</option>@endforeach</select></div>
                        <div class="field"><label for="notes_{{ $uid }}">{{ __('Private notes') }} ({{ __('Only visible to teachers and admins') }})</label><textarea id="notes_{{ $uid }}" name="private_notes">{{ $record->private_notes ?? '' }}</textarea></div>
                        <button class="btn" type="submit">{{ __('Save') }}</button>
                    </form>
                </details>
            </div>
        @endforeach
    @endif
</section>
@endsection
