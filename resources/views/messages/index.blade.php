@extends('layouts.app')
@section('title', __('Messages').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Messages') }}</span><h1>{{ __('Messages') }}</h1><p class="muted" style="margin:0">{{ __('Private messages between you and your teachers.') }}</p></div></div>
    @auth @if(auth()->user()->hasRole('student'))@include('student._nav')@endif @endauth
    @if($errors->any())<div class="alert alert-error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    @if($teachers->isNotEmpty())
        <details class="card" style="margin-bottom:1rem">
            <summary><strong>{{ __('New message') }}</strong></summary>
            <form method="POST" action="{{ route('messages.start') }}" class="form-grid" style="margin-top:.8rem">
                @csrf
                <div class="field"><label for="teacher_id">{{ __('Instructor') }}</label><select id="teacher_id" name="teacher_id">@foreach($teachers as $teacher)<option value="{{ $teacher->id }}">{{ $teacher->name }}</option>@endforeach</select></div>
                <div class="field"><label for="subject">{{ __('Subject') }}</label><input id="subject" name="subject" maxlength="150"></div>
                <div class="field"><label for="body">{{ __('Message') }}</label><textarea id="body" name="body" maxlength="5000"></textarea></div>
                <button class="btn" type="submit">{{ __('Send') }}</button>
            </form>
        </details>
    @endif
    <div class="card">
        @forelse($conversations as $conversation)
            @php($other = $conversation->student_id === auth()->id() ? $conversation->teacher : $conversation->student)
            <a class="list-item" href="{{ route('messages.show', $conversation) }}" style="color:var(--text)">
                <div>
                    <strong>{{ $other?->name ?? '—' }}</strong>
                    <span class="small muted">{{ $conversation->subject }}</span>
                    @if(($conversation->unread_count ?? 0) > 0)<span class="badge badge-warn">{{ display_number($conversation->unread_count) }}</span>@endif
                    <div class="small muted">{{ \Illuminate\Support\Str::limit($conversation->latestMessage?->body, 80) }}</div>
                </div>
                <span class="small muted">{{ locale_date($conversation->last_message_at ?? $conversation->updated_at, 'Y-m-d H:i') }}</span>
            </a>
        @empty
            <p class="small muted">{{ __('No items yet.') }}</p>
        @endforelse
    </div>
    {{ $conversations->links() }}
</section>
@endsection
