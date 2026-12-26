@extends('layouts.app')
@section('title', __('Courses').' | '.site_name())
@section('meta_description', __('Explore English courses for levels B1 to C2 at Yazd Zaban.'))
@section('content')
<section class="section container">
    <div class="section-title">
        <div><span class="eyebrow">{{ __('Courses') }}</span><h1>{{ __('Explore Courses') }}</h1><p>{{ __('Self-paced video courses with exercises, vocabulary and teacher-reviewed tasks.') }}</p></div>
    </div>
    <form method="GET" class="filters" role="search">
        <div class="field grow"><label for="q">{{ __('Search courses') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
        <div class="field"><label for="level">{{ __('Level') }}</label><select id="level" name="level"><option value="">{{ __('All levels') }}</option>@foreach(config('yazd.public_levels') as $lv)<option value="{{ $lv }}" @selected(request('level') === $lv)>{{ $lv }}</option>@endforeach</select></div>
        <div class="field"><label for="category">{{ __('Category') }}</label><select id="category" name="category"><option value="">{{ __('All categories') }}</option>@foreach($categories as $category)<option value="{{ $category->slug }}" @selected(request('category') === $category->slug)>{{ $category->name() }}</option>@endforeach</select></div>
        <div class="field"><label for="type">{{ __('Type') }}</label><select id="type" name="type"><option value="">{{ __('All types') }}</option><option value="free" @selected(request('type') === 'free')>{{ __('Free') }}</option><option value="paid" @selected(request('type') === 'paid')>{{ __('Paid') }}</option></select></div>
        <div class="field"><label for="teacher">{{ __('Instructor') }}</label><select id="teacher" name="teacher"><option value="">{{ __('All') }}</option>@foreach($teachers as $teacher)<option value="{{ $teacher->id }}" @selected((string) request('teacher') === (string) $teacher->id)>{{ $teacher->name }}</option>@endforeach</select></div>
        <div class="field"><label for="rating">{{ __('Rating') }}</label><select id="rating" name="rating"><option value="">{{ __('All') }}</option>@foreach([4, 3, 2] as $r)<option value="{{ $r }}" @selected((string) request('rating') === (string) $r)>{{ $r }}+ ★</option>@endforeach</select></div>
        <div class="field"><label for="price_min">{{ __('Price from') }}</label><input id="price_min" type="number" name="price_min" min="0" value="{{ request('price_min') }}"></div>
        <div class="field"><label for="price_max">{{ __('Price to') }}</label><input id="price_max" type="number" name="price_max" min="0" value="{{ request('price_max') }}"></div>
        <div class="field"><label for="sort">{{ __('Sort') }}</label><select id="sort" name="sort">
            <option value="">{{ __('Newest') }}</option>
            <option value="popular" @selected(request('sort') === 'popular')>{{ __('Most popular') }}</option>
            <option value="price_asc" @selected(request('sort') === 'price_asc')>{{ __('Price: low to high') }}</option>
            <option value="price_desc" @selected(request('sort') === 'price_desc')>{{ __('Price: high to low') }}</option>
            <option value="rating" @selected(request('sort') === 'rating')>{{ __('Highest rated') }}</option>
        </select></div>
        <button class="btn" type="submit">{{ __('Search') }}</button>
        <a class="btn btn-ghost" href="{{ route('courses.index') }}">{{ __('Clear filters') }}</a>
    </form>
    @if($courses->isEmpty())
        <div class="empty">{{ __('No results found.') }}</div>
    @else
        <div class="grid grid-3">
            @foreach($courses as $course)
                @include('layouts.partials.course-card', ['course' => $course])
            @endforeach
        </div>
        {{ $courses->links() }}
    @endif
</section>
@endsection
