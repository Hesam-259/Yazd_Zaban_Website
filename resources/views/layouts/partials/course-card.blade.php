@php($rating = $course->avg_rating ?? $course->averageRating())
<article class="card course-card">
    <div class="course-cover">
        @if($course->thumbnail)
            <img src="{{ $course->thumbnail }}" alt="{{ $course->title }}" loading="lazy" width="480" height="270">
        @else
            <span class="cover-art" aria-hidden="true">{{ $course->level }}</span>
        @endif
        <span class="badge cover-level">{{ $course->level }}</span>
    </div>
    <div class="course-body">
        <div class="row-between">
            @if($course->category)<span class="small muted">{{ $course->category->name() }}</span>@endif
            @if($course->isFree())<span class="badge badge-ok">{{ __('Free') }}</span>@endif
        </div>
        <h3><a href="{{ route('courses.show', $course->slug) }}">{{ $course->title }}</a></h3>
        @if($course->subtitle)<p class="muted small" style="margin:0">{{ \Illuminate\Support\Str::limit($course->subtitle, 90) }}</p>@endif
        <div class="course-meta">
            <span>{{ __('Instructor') }}: {{ $course->teacher?->name ?? '—' }}</span>
            <span>· {{ display_number($course->duration_minutes) }} {{ __('minutes') }}</span>
            @if($rating)<span class="rating">★ {{ $rating }}</span>@endif
            @unless($course->isFree())
                <span class="price" style="margin-inline-start:auto">
                    {{ money_format_toman($course->finalPrice()) }}
                    @if($course->sale_price !== null && $course->sale_price < $course->price)<del>{{ money_format_toman($course->price) }}</del>@endif
                </span>
            @endunless
        </div>
    </div>
</article>
