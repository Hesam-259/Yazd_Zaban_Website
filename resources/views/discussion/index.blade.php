@extends('layouts.app')
@section('title', __('Free Discussion').' | '.site_name())
@section('meta_description', __('Free Discussion sessions: learner-chosen topics, English conversation practice at B1 to C2 with instructor guidance and correction.'))
@section('content')
<section class="hero">
    <div class="container narrow" style="text-align:center">
        <span class="eyebrow">{{ __('Free Discussion') }}</span>
        <h1>{{ __('Free Discussion is not about free classes.') }}</h1>
        <p class="lead" style="margin-inline:auto">{{ __('Free Discussion sessions focus on speaking. You bring the topic you want to talk about, at your level, and the instructor listens, guides and corrects mistakes. Each session has its own price and can be free only when explicitly configured.') }}</p>
        <a class="btn" href="#sessions">{{ __('Upcoming sessions') }}</a>
    </div>
</section>
<section class="section container" id="sessions">
    <div class="section-title"><div><span class="eyebrow">{{ __('How it works') }}</span><h2>{{ __('Upcoming sessions') }}</h2><p>{{ __('Choose a topic and level. The instructor helps you speak more accurately and confidently.') }}</p></div></div>
    <form method="GET" class="filters">
        <div class="field"><label for="level">{{ __('Level') }}</label><select id="level" name="level"><option value="">{{ __('All levels') }}</option>@foreach(config('yazd.public_levels') as $lv)<option value="{{ $lv }}" @selected(request('level') === $lv)>{{ $lv }}</option>@endforeach</select></div>
        <div class="field"><label for="topic">{{ __('Topic') }}</label><select id="topic" name="topic"><option value="">{{ __('All') }}</option>@foreach($topicCategories as $cat)<option value="{{ $cat }}" @selected(request('topic') === $cat)>{{ $cat }}</option>@endforeach</select></div>
        <div class="field"><label for="format">{{ __('Format') }}</label><select id="format" name="format"><option value="">{{ __('All types') }}</option><option value="online" @selected(request('format') === 'online')>{{ __('Online') }}</option><option value="in_person" @selected(request('format') === 'in_person')>{{ __('In person') }}</option></select></div>
        <button class="btn" type="submit">{{ __('Search') }}</button>
        <a class="btn btn-ghost" href="{{ route('discussion.index') }}">{{ __('Clear filters') }}</a>
    </form>
    @if($sessions->isEmpty())
        <div class="empty">{{ __('No upcoming sessions yet.') }}</div>
    @else
        <div class="grid grid-3">
            @foreach($sessions as $session)
                @include('layouts.partials.session-card', ['session' => $session])
            @endforeach
        </div>
        {{ $sessions->links() }}
    @endif
</section>
<section class="section band">
    <div class="container">
        <div class="section-title"><div><span class="eyebrow">{{ __('FAQ') }}</span><h2>{{ __('Frequently asked questions') }}</h2></div></div>
        <div class="curriculum">
            <details open><summary>{{ __('How does a session work?') }}</summary><div class="details-body muted">{{ __('Learners join a small group at their CEFR level. Each learner picks a topic. The instructor observes, joins when useful, corrects mistakes and writes feedback for each learner after the session.') }}</div></details>
            <details><summary>{{ __('Is Free Discussion free of charge?') }}</summary><div class="details-body muted">{{ __('No. "Free" means the topic is chosen freely by learners. Each session has a configurable price, and a session is free only when the administrator sets its price to zero.') }}</div></details>
            <details><summary>{{ __('What happens if a session is full?') }}</summary><div class="details-body muted">{{ __('If the waiting list is enabled, you join the waiting list. When a learner cancels, the first person on the list gets the seat and must complete payment if the session is paid.') }}</div></details>
            @foreach($faqs as $faq)
                <details><summary>{{ $faq->question }}</summary><div class="details-body muted">{{ $faq->answer }}</div></details>
            @endforeach
        </div>
    </div>
</section>
@endsection
