@extends('layouts.app')
@section('title', site_setting('seo_title'))
@section('content')
@php($s = fn ($key) => $sections->get($key))
@php($user = auth()->user())

<section class="hero">
    <div class="container hero-grid">
        <div>
            <span class="eyebrow">{{ __('Learning path') }} · B1 — C2</span>
            <h1>{{ $s('hero')?->title ?: 'انگلیسی را جدی‌تر یاد بگیرید، از همان سطحی که هستید.' }}</h1>
            <p class="lead">{{ $s('hero')?->subtitle ?: 'یزد زبان یک پلتفرم یادگیری برای فارسی‌زبانانی است که می‌خواهند از سطح متوسط به سطح پیشرفته برسند: دوره‌های ساخت‌یافته، تمرین تعاملی، لغت با مرور منظم و مکالمه آزاد با راهنمایی مدرس.' }}</p>
            <div class="btn-row">
                @if(feature_enabled('courses'))<a class="btn btn-lg" href="{{ route('courses.index') }}">{{ __('Explore Courses') }}</a>@endif
                @if(feature_enabled('placement'))<a class="btn btn-outline btn-lg" href="{{ route('placement.index') }}">{{ __('Start Placement Test') }}</a>@endif
            </div>
            <div class="hero-stats">
                <div><strong>B1 – C2</strong><span>{{ __('Level') }}</span></div>
                <div><strong>{{ __('Free Discussion') }}</strong><span>{{ __('Speaking practice') }}</span></div>
                <div><strong>{{ __('Self-paced') }}</strong><span>{{ __('Recorded video') }}</span></div>
            </div>
        </div>
        <div class="hero-panel" aria-label="{{ __('Level') }}">
            @foreach([['B1', 'پایه‌های محکم برای مکالمه روزمره'], ['B2', 'روانی بیشتر در کار و تحصیل'], ['C1', 'بیان دقیق و آکادمیک'], ['C2', 'تسلط نزدیک به زبان مادری']] as [$lv, $desc])
                <div class="level-pill">
                    <div><strong>{{ $lv }}</strong> <small>{{ $desc }}</small></div>
                    @if(feature_enabled('courses'))<a class="btn btn-sm btn-ghost" href="{{ route('courses.index', ['level' => $lv]) }}">{{ __('View all') }}</a>@endif
                </div>
            @endforeach
        </div>
    </div>
</section>

@if(feature_enabled('courses') && ($featuredCourses->isNotEmpty() || $latestCourses->isNotEmpty()))
<section class="section container">
    <div class="section-title">
        <div><span class="eyebrow">{{ __('Courses') }}</span><h2>{{ $s('hero')?->link_label ?: __('Featured English courses') }}</h2><p>{{ __('Sample courses are demonstration content and can be edited by administrators.') }}</p></div>
        <a class="btn btn-outline" href="{{ route('courses.index') }}">{{ __('View all') }}</a>
    </div>
    <div class="grid grid-4">
        @foreach(($featuredCourses->isNotEmpty() ? $featuredCourses : $latestCourses->take(4)) as $course)
            @include('layouts.partials.course-card', ['course' => $course])
        @endforeach
    </div>
</section>
@endif

@if(feature_enabled('discussion'))
<section class="section band">
    <div class="container">
        <div class="section-title">
            <div><span class="eyebrow">{{ __('Free Discussion') }}</span><h2>{{ $s('discussion')?->title ?: 'مکالمه آزاد؛ جایی که واقعاً حرف می‌زنید' }}</h2><p>{{ __('Free Discussion is not about free classes.') }} {{ $s('discussion')?->subtitle ?: 'در جلسه‌های مکالمه آزاد، موضوع را خودتان انتخاب می‌کنید و مدرس فقط راهنمایی و اصلاح می‌کند.' }}</p></div>
            <a class="btn btn-outline" href="{{ route('discussion.index') }}">{{ __('View all') }}</a>
        </div>
        @if($upcomingSessions->isNotEmpty())
            <div class="grid grid-3">
                @foreach($upcomingSessions as $session)
                    @include('layouts.partials.session-card', ['session' => $session])
                @endforeach
            </div>
        @else
            <div class="empty">{{ __('No upcoming sessions yet.') }}</div>
        @endif
    </div>
</section>
@endif

<section class="section container">
    <div class="split">
        <div>
            <span class="eyebrow">{{ __('Teaching method') }}</span>
            <h2>{{ $s('method')?->title ?: 'یادگیری فعال، نه فقط تماشا' }}</h2>
            <p class="muted">{{ $s('method')?->body ?: 'هر درس با یک هدف روشن شروع می‌شود. بعد از هر بخش تمرین می‌کنید، اشتباه‌ها را می‌بینید و با مرور لغت آن‌ها را به حافظه بلندمدت می‌برید. نوشته و صدای شما را مدرس بررسی می‌کند.' }}</p>
            <div class="stack">
                <div class="feature"><span class="feature-icon">۱</span><div><h3>{{ __('Lesson') }}</h3><p>{{ __('Watch or read a short focused lesson, then check your understanding.') }}</p></div></div>
                <div class="feature"><span class="feature-icon">۲</span><div><h3>{{ __('Exercises') }}</h3><p>{{ __('Practice with instant feedback. Writing and speaking tasks get teacher review.') }}</p></div></div>
                <div class="feature"><span class="feature-icon">۳</span><div><h3>{{ __('Vocabulary review') }}</h3><p>{{ __('Review words on a spaced schedule so they stay in memory.') }}</p></div></div>
                <div class="feature"><span class="feature-icon">۴</span><div><h3>{{ __('Free Discussion') }}</h3><p>{{ __('Use what you learned in a real conversation with feedback.') }}</p></div></div>
            </div>
        </div>
        <div class="card">
            <h3>{{ __('Why Yazd Zaban') }}</h3>
            <ul class="list-tight">
                <li>{{ __('Built for Persian-speaking learners, with RTL interface and Persian explanations where useful.') }}</li>
                <li>{{ __('CEFR-based levels B1 to C2, with a placement test that suggests a starting level.') }}</li>
                <li>{{ __('A real learning path: progress tracking, certificates and teacher feedback.') }}</li>
                <li>{{ __('Three themes: light, dark and the Yazd Zaban brand theme.') }}</li>
                <li>{{ __('Administrators can hide or change modules without code changes.') }}</li>
            </ul>
            <div class="divider"></div>
            <p class="small muted">{{ __('All demonstration content is marked and editable by administrators.') }}</p>
        </div>
    </div>
</section>

@if(feature_enabled('classes'))
<section class="section band">
    <div class="container">
        <div class="section-title">
            <div><span class="eyebrow">{{ __('Classes') }}</span><h2>{{ $s('classes')?->title ?: 'کلاس خصوصی و گروهی، آنلاین یا حضوری' }}</h2><p>{{ __('Private and group classes are scheduled by teachers. Only real published schedules are shown.') }}</p></div>
            <a class="btn btn-outline" href="{{ route('classes.index') }}">{{ __('View all') }}</a>
        </div>
        <div class="grid grid-3">
            <div class="card"><h3>{{ __('Private') }}</h3><p class="muted">{{ __('One-to-one lessons focused on your goals, level and schedule.') }}</p></div>
            <div class="card"><h3>{{ __('Group') }}</h3><p class="muted">{{ __('Small groups for speaking and exam preparation at your CEFR level.') }}</p></div>
            <div class="card"><h3>{{ __('Free Discussion') }}</h3><p class="muted">{{ __('Speaking-focused sessions where learners choose the topics.') }}</p></div>
        </div>
    </div>
</section>
@endif

@if(feature_enabled('resources') && $resources->isNotEmpty())
<section class="section container">
    <div class="section-title">
        <div><span class="eyebrow">{{ __('Resources') }}</span><h2>{{ $s('resources')?->title ?: __('Free resources for every level') }}</h2></div>
        <a class="btn btn-outline" href="{{ route('resources.index') }}">{{ __('View all') }}</a>
    </div>
    <div class="grid grid-3">
        @foreach($resources as $resource)
            <article class="card stack" style="gap:.5rem">
                <div class="row-between"><span class="badge badge-primary">{{ $resource->level ?? '—' }}</span><span class="chip">{{ \App\Models\LearningResource::TYPES[$resource->type] ?? $resource->type }}</span></div>
                <h3 style="margin:0"><a href="{{ route('resources.show', $resource->slug) }}" style="color:var(--text)">{{ $resource->title }}</a></h3>
                <p class="small muted" style="margin:0">{{ \Illuminate\Support\Str::limit($resource->summary, 110) }}</p>
            </article>
        @endforeach
    </div>
</section>
@endif

@if(feature_enabled('blog') && $articles->isNotEmpty())
<section class="section band">
    <div class="container">
        <div class="section-title">
            <div><span class="eyebrow">{{ __('Blog') }}</span><h2>{{ $s('articles')?->title ?: __('Featured articles') }}</h2></div>
            <a class="btn btn-outline" href="{{ route('blog.index') }}">{{ __('View all') }}</a>
        </div>
        <div class="grid grid-3">
            @foreach($articles as $article)
                <article class="card stack" style="gap:.5rem">
                    <span class="small muted">{{ $article->category?->name() }} · {{ display_number($article->reading_minutes) }} {{ __('minutes read') }}</span>
                    <h3 style="margin:0"><a href="{{ route('blog.show', $article->slug) }}" style="color:var(--text)">{{ $article->title }}</a></h3>
                    <p class="small muted" style="margin:0">{{ \Illuminate\Support\Str::limit($article->excerpt, 120) }}</p>
                </article>
            @endforeach
        </div>
    </div>
</section>
@endif

@if($faqs->isNotEmpty())
<section class="section container narrow">
    <div class="section-title"><div><span class="eyebrow">{{ __('FAQ') }}</span><h2>{{ __('Frequently asked questions') }}</h2></div><a class="btn btn-outline btn-sm" href="{{ route('faq') }}">{{ __('View all') }}</a></div>
    <div class="curriculum">
        @foreach($faqs as $faq)
            <details><summary>{{ $faq->question }}</summary><div class="details-body muted">{{ $faq->answer }}</div></details>
        @endforeach
    </div>
</section>
@endif

@if(feature_enabled('newsletter'))
<section class="section band">
    <div class="container narrow center">
        <span class="eyebrow">{{ __('Newsletter') }}</span>
        <h2>{{ $s('newsletter')?->title ?: 'خبرنامه یزد زبان' }}</h2>
        <p class="muted">{{ $s('newsletter')?->body ?: 'هر چند وقت یک‌بار مقاله‌ها، منابع رایگان و جلسه‌های مکالمه آزاد را برایتان می‌فرستیم. با اجازه خودتان و با امکان لغو عضویت در هر زمان.' }}</p>
        <form method="POST" action="{{ route('newsletter.subscribe') }}" class="form-grid" style="max-width:460px;margin-inline:auto;text-align:start">
            @csrf
            <div class="field"><label for="home-email">{{ __('Email address') }}</label><input id="home-email" type="email" name="email" required></div>
            <label class="check small"><input type="checkbox" name="consent" value="1" required> {{ __('I agree to receive the newsletter.') }}</label>
            <button class="btn" type="submit">{{ __('Subscribe') }}</button>
        </form>
    </div>
</section>
@endif
@endsection
