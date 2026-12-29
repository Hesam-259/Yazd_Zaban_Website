@extends('layouts.app')
@section('title', $course->title.' | '.site_name())
@section('meta_description', \Illuminate\Support\Str::limit(strip_tags($course->description), 155))
@section('og_type', 'article')
@push('meta')
<script type="application/ld+json" nonce="{{ csp_nonce() }}">{!! json_encode(['@context' => 'https://schema.org', '@type' => 'Course', 'name' => $course->title, 'description' => \Illuminate\Support\Str::limit(strip_tags($course->description), 200), 'provider' => ['@type' => 'Organization', 'name' => 'Yazd Zaban'], 'educationalLevel' => $course->level], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endpush
@section('content')
<section class="section container">
    <nav class="small muted" aria-label="Breadcrumb"><a href="{{ route('home') }}">{{ __('Home') }}</a> / <a href="{{ route('courses.index') }}">{{ __('Courses') }}</a> / {{ $course->title }}</nav>
    <div class="detail-grid" style="margin-top:1rem">
        <div>
            <div class="row-between">
                <span class="badge badge-primary">{{ __('Level') }} {{ $course->level }}</span>
                @if($course->category)<span class="chip">{{ $course->category->name() }}</span>@endif
            </div>
            <h1 style="margin-top:.8rem">{{ $course->title }}</h1>
            @if($course->subtitle)<p class="lead muted" style="font-size:1.1rem">{{ $course->subtitle }}</p>@endif
            <div class="row-between small muted">
                <span>{{ __('Instructor') }}: {{ $course->teacher?->name ?? '—' }}</span>
                <span>{{ display_number($course->students_count) }} {{ __('Students') }} · {{ display_number($course->duration_minutes) }} {{ __('minutes') }} · {{ display_number($course->lessons->count()) }} {{ __('Lessons') }}</span>
                @if($rating)<span class="rating">★ {{ $rating }} ({{ display_number($reviewsCount) }})</span>@endif
            </div>

            <div class="card" style="margin-top:1.5rem">
                <h2>{{ __('Overview') }}</h2>
                <div class="prose prose-flow">{!! nl2br(e($course->description)) !!}</div>
            </div>

            @if($course->objectives)
                <div class="card" style="margin-top:1.2rem">
                    <h2>{{ __('What you will learn') }}</h2>
                    <ul class="list-tight">@foreach($course->objectives as $objective)<li>{{ $objective }}</li>@endforeach</ul>
                </div>
            @endif

            @if($course->prerequisites)
                <div class="card" style="margin-top:1.2rem">
                    <h2>{{ __('Prerequisites') }}</h2>
                    <p class="muted" style="margin:0">{{ $course->prerequisites }}</p>
                </div>
            @endif

            <div class="card curriculum" style="margin-top:1.2rem">
                <h2>{{ __('Curriculum') }}</h2>
                @forelse($course->chapters as $chapter)
                    <details open>
                        <summary><span>{{ $chapter->title }}</span><span class="small muted">{{ display_number($chapter->lessons->count()) }} {{ __('Lessons') }}</span></summary>
                        @foreach($chapter->lessons as $lesson)
                            <div class="lesson-row">
                                <span class="idx">{{ display_number($loop->iteration) }}</span>
                                <div class="grow">
                                    @if($hasAccess || $lesson->is_free_preview)
                                        <a href="{{ $hasAccess ? route('learn.lesson', [$course->slug, $lesson->id]) : '#' }}">{{ $lesson->title }}</a>
                                    @else
                                        <span>{{ $lesson->title }}</span>
                                    @endif
                                    @if($lesson->is_free_preview && ! $hasAccess)<span class="badge badge-ok">{{ __('Free preview') }}</span>@endif
                                </div>
                                <span class="small muted">{{ display_number($lesson->duration_minutes) }} {{ __('minutes') }}</span>
                                @if($hasAccess && isset($progressMap[$lesson->id]) && $progressMap[$lesson->id]->completed_at)<span class="check-dot done" aria-label="{{ __('Completed') }}"></span>@endif
                            </div>
                        @endforeach
                    </details>
                @empty
                    @foreach($course->lessons as $lesson)
                        <div class="lesson-row">
                            <span class="idx">{{ display_number($loop->iteration) }}</span>
                            <div class="grow">
                                @if($hasAccess || $lesson->is_free_preview)<a href="{{ $hasAccess ? route('learn.lesson', [$course->slug, $lesson->id]) : '#' }}">{{ $lesson->title }}</a>@else<span>{{ $lesson->title }}</span>@endif
                            </div>
                            <span class="small muted">{{ display_number($lesson->duration_minutes) }} {{ __('minutes') }}</span>
                        </div>
                    @endforeach
                @endforelse
            </div>

            @if($exercises->isNotEmpty())
                <div class="card" style="margin-top:1.2rem">
                    <h2>{{ __('Exercises for this course') }}</h2>
                    <ul class="list-tight">
                        @foreach($exercises as $exercise)
                            <li><a href="{{ auth()->check() ? route('exercises.show', $exercise->slug) : route('login') }}">{{ $exercise->title }}</a> <span class="small muted">({{ \App\Models\Exercise::TYPES[$exercise->type] ?? $exercise->type }})</span></li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="card" style="margin-top:1.2rem" id="reviews">
                <div class="row-between"><h2 style="margin:0">{{ __('Reviews') }}</h2>@if($rating)<span class="rating">★ {{ $rating }} / 5</span>@endif</div>
                @forelse($reviews as $review)
                    <div class="list-item" style="align-items:flex-start">
                        <div><strong>{{ $review->user->name }}</strong> <span class="rating">@for($i = 0; $i < $review->rating; $i++)★@endfor</span><div class="muted small">{{ $review->comment }}</div></div>
                        <span class="small muted">{{ locale_date($review->created_at, 'Y-m-d') }}</span>
                    </div>
                @empty
                    <p class="muted">{{ __('No approved reviews yet.') }}</p>
                @endforelse
                @auth
                    @if($isEnrolled)
                        <div class="divider"></div>
                        <h3>{{ $userReview ? __('Edit your review') : __('Write a review') }}</h3>
                        <p class="small muted">{{ __('Only enrolled students can review. Reviews are checked before publishing.') }}</p>
                        <form method="POST" action="{{ route('reviews.store', $course->slug) }}" class="form-grid two">
                            @csrf
                            <div class="field"><label for="rating">{{ __('Rating') }}</label><select id="rating" name="rating" required>@for($i = 5; $i >= 1; $i--)<option value="{{ $i }}" @selected(($userReview->rating ?? 5) == $i)>{{ $i }} ★</option>@endfor</select></div>
                            <div class="field" style="grid-column:1/-1"><label for="comment">{{ __('Comment') }}</label><textarea id="comment" name="comment" maxlength="2000">{{ old('comment', $userReview->comment ?? '') }}</textarea></div>
                            <button class="btn" type="submit">{{ __('Send') }}</button>
                        </form>
                    @endif
                @endauth
            </div>
        </div>

        <aside class="card sticky-card stack">
            <div>
                @if($course->isFree())
                    <div class="stat"><div class="num">{{ __('Free') }}</div><div class="lbl">{{ __('Course') }}</div></div>
                @else
                    <div class="stat">
                        <div class="num">{{ money_format_toman($course->finalPrice()) }}</div>
                        @if($course->discountPercent() > 0)
                            <div class="lbl"><del>{{ money_format_toman($course->price) }}</del> · {{ display_number($course->discountPercent()) }}% {{ __('Discount') }}</div>
                        @endif
                    </div>
                @endif
            </div>
            @if($hasAccess)
                <div class="alert alert-success" style="margin:0">{{ __('You are enrolled in this course.') }}</div>
                @if($progress)<div><div class="row-between small"><span>{{ __('Progress') }}</span><strong>{{ display_number($progress['percent']) }}%</strong></div><div class="progress"><span style="width:{{ $progress['percent'] }}%"></span></div></div>@endif
                <a class="btn btn-block" href="{{ route('learn.course', $course->slug) }}">{{ __('Continue learning') }}</a>
            @else
                @auth
                    <form method="POST" action="{{ route('courses.enroll', $course->slug) }}" class="stack" style="gap:.6rem">
                        @csrf
                        @unless($course->isFree())
                            <div class="field"><label for="coupon">{{ __('Coupon code') }}</label><input id="coupon" type="text" name="coupon" value="{{ old('coupon') }}" placeholder="{{ __('Coupon code') }}"></div>
                            <p class="small muted">{{ __('Enrollment is confirmed only after server-side payment verification.') }}</p>
                            @if(! $paymentConfigured)
                                <div class="alert"><strong>{{ __('Payment pending configuration') }}</strong><br><span class="small">{{ site_setting('payment_note') }}</span></div>
                            @endif
                        @endunless
                        <button class="btn btn-block" type="submit">{{ $course->isFree() ? __('Enroll now') : __('Pay now') }}</button>
                    </form>
                @else
                    <a class="btn btn-block" href="{{ route('login', ['redirect' => url()->current()]) }}">{{ __('Login to enroll') }}</a>
                @endauth
            @endif
            <ul class="list-tight small muted">
                <li>{{ __('Level') }} {{ $course->level }}</li>
                <li>{{ display_number($course->lessons->count()) }} {{ __('Lessons') }} · {{ display_number($course->duration_minutes) }} {{ __('minutes') }}</li>
                <li>{{ __('Certificate') }}: {{ $course->certificate_enabled ? __('Yes, after completion') : '—' }}</li>
                <li>{{ __('Certificate disclaimer') }}</li>
            </ul>
        </aside>
    </div>

    @if($related->isNotEmpty())
        <div class="section-title" style="margin-top:3rem"><div><span class="eyebrow">{{ __('Related Courses') }}</span><h2>{{ __('Related Courses') }}</h2></div></div>
        <div class="grid grid-3">
            @foreach($related as $relatedCourse)
                @include('layouts.partials.course-card', ['course' => $relatedCourse])
            @endforeach
        </div>
    @endif
</section>
@endsection
