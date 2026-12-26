@php($confirmed = $session->confirmed_count ?? $session->confirmedCount())
@php($left = max(0, $session->capacity - $confirmed))
<article class="card stack" style="gap:.6rem">
    <div class="row-between">
        <span class="badge badge-primary">{{ $session->level }}</span>
        <span class="badge">{{ $session->format === 'online' ? __('Online') : __('In person') }}</span>
    </div>
    <h3 style="margin:0"><a href="{{ route('discussion.show', $session->slug) }}" style="color:var(--text)">{{ $session->title }}</a></h3>
    @if($session->topic)<p class="small muted" style="margin:0">{{ __('Topic') }}: {{ $session->topic }}</p>@endif
    <div class="small muted">
        {{ locale_date($session->starts_at, 'Y-m-d H:i') }} · {{ __('Instructor') }}: {{ $session->teacher?->name ?? '—' }}
    </div>
    <div class="row-between">
        <span class="small">{{ $left > 0 ? __('Seats left').': '.display_number($left) : __('Full') }}</span>
        <span class="price">{{ $session->isFree() ? __('Free') : money_format_toman($session->finalPrice()) }}</span>
    </div>
</article>
