@extends('layouts.app')
@section('title', __('Submit').' | '.site_name())
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('submissions.index') }}">{{ __('Submissions') }}</a></nav>
    <h1>{{ $type === 'writing' ? __('Writing practice') : __('Speaking practice') }}</h1>
    @if($exercise)<div class="alert">{{ $exercise->instructions ?: $exercise->title }}</div>@endif
    <form method="POST" action="{{ route('submissions.store') }}" enctype="multipart/form-data" class="card form-grid">
        @csrf
        <input type="hidden" name="type" value="{{ $type }}">
        @if($exercise)<input type="hidden" name="exercise_id" value="{{ $exercise->id }}">@endif
        <div class="field"><label for="prompt">{{ __('Prompt') }}</label><textarea id="prompt" name="prompt" placeholder="{{ __('Write your prompt or what you want to practise') }}">{{ old('prompt', $exercise->passage ?? '') }}</textarea></div>
        @if($type === 'writing')
            <div class="field"><label for="text_content">{{ __('Your answer') }}</label><textarea id="text_content" name="text_content" rows="10" dir="ltr" required>{{ old('text_content') }}</textarea></div>
        @else
            <div class="field">
                <label for="audio-input">{{ __('Audio file') }} (mp3, wav, ogg, m4a, webm)</label>
                <input id="audio-input" type="file" name="audio" accept="audio/*" required>
                <audio id="audio-preview" controls hidden style="margin-top:.5rem"></audio>
                <div class="btn-row"><button class="btn btn-outline btn-sm" type="button" data-recorder-start>{{ __('Record audio') }}</button><button class="btn btn-sm" type="button" data-recorder-stop disabled>{{ __('Stop recording') }}</button><span id="recorder-status" class="small muted" data-recorder-status></span></div>
                <p class="small muted">{{ __('Pronunciation is reviewed by an instructor from your recording. No automatic pronunciation analysis is used.') }}</p>
            </div>
        @endif
        <button class="btn" type="submit">{{ $type === 'writing' ? __('Submit writing') : __('Submit recording') }}</button>
    </form>
</section>
@endsection
