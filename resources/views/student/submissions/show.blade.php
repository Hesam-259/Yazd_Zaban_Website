@extends('layouts.app')
@section('title', __('Submission').' | '.site_name())
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('submissions.index') }}">{{ __('Submissions') }}</a></nav>
    <div class="row-between" style="margin-top:.8rem">
        <h1 style="margin:0">{{ $submission->type === 'writing' ? __('Writing practice') : __('Speaking practice') }}</h1>
        <span class="badge {{ $submission->status === 'graded' ? 'badge-ok' : 'badge-warn' }}">{{ $submission->status === 'graded' ? __('Graded') : __('Pending review') }}</span>
    </div>
    <div class="card stack" style="margin-top:1rem">
        @if($submission->prompt)<div><span class="muted small">{{ __('Prompt') }}</span><div style="white-space:pre-line">{{ $submission->prompt }}</div></div>@endif
        @if($submission->exercise)<div><span class="muted small">{{ __('Exercises') }}</span><div>{{ $submission->exercise->title }}</div></div>@endif
        <div class="small muted">{{ __('Student') }}: {{ $submission->user->name }} · {{ locale_date($submission->created_at) }}</div>
        @if($submission->text_content)<div class="prose" dir="ltr" style="white-space:pre-line">{{ $submission->text_content }}</div>@endif
        @if($submission->audio_path)<audio controls preload="none" style="width:100%" src="{{ route('submissions.audio', $submission) }}"></audio>@endif
    </div>
    @if($submission->status === 'graded')
        <div class="card stack" style="margin-top:1rem">
            <h2>{{ __('Feedback') }}</h2>
            <div><strong>{{ __('Score') }}:</strong> {{ display_number($submission->score) }} / 100</div>
            <div class="prose" style="white-space:pre-line">{{ $submission->feedback }}</div>
            @if($submission->rubric)
                <div><strong>{{ __('Rubric') }}</strong>
                    <ul class="list-tight">@foreach($submission->rubric as $key => $value)@if($value !== null && $value !== '')<li>{{ \App\Models\Submission::RUBRIC[$key] ?? $key }}: {{ display_number($value) }}</li>@endif @endforeach</ul>
                </div>
            @endif
            <div class="small muted">{{ __('Graded') }}: {{ $submission->grader?->name }} · {{ locale_date($submission->graded_at) }}</div>
        </div>
    @else
        <p class="alert" style="margin-top:1rem">{{ __('Your submission is waiting for teacher review.') }}</p>
    @endif
</section>
@endsection
