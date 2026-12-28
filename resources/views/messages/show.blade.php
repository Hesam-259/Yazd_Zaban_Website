@extends('layouts.app')
@section('title', __('Messages').' | '.site_name())
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('messages.index') }}">{{ __('Messages') }}</a></nav>
    @php($other = $conversation->student_id === auth()->id() ? $conversation->teacher : $conversation->student)
    <h1>{{ $other?->name ?? '—' }} @if($conversation->subject)<span class="small muted">· {{ $conversation->subject }}</span>@endif</h1>
    <div class="card stack" style="margin-bottom:1rem">
        @forelse($messages as $message)
            <div class="bubble {{ $message->sender_id === auth()->id() ? 'mine' : '' }}">
                <div class="small muted">{{ $message->sender?->name }} · {{ locale_date($message->created_at, 'Y-m-d H:i') }}</div>
                <div style="white-space:pre-line">{{ $message->body }}</div>
            </div>
        @empty
            <p class="small muted">{{ __('No items yet.') }}</p>
        @endforelse
    </div>
    {{ $messages->links() }}
    <form method="POST" action="{{ route('messages.store', $conversation) }}" class="card form-grid">
        @csrf
        <div class="field"><label for="body">{{ __('Message') }}</label><textarea id="body" name="body" rows="3" maxlength="5000" required></textarea></div>
        <button class="btn" type="submit">{{ __('Send') }}</button>
    </form>
</section>
@endsection
