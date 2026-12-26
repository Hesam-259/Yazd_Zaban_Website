@extends('layouts.app')
@section('title', __('Schedule').' | '.__('Teacher panel'))
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Teacher panel') }}</span><h1>{{ __('Schedule') }}</h1></div></div>
    @include('teacher._nav')
    @if(session('status'))<div class="alert">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="alert alert-error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <div class="two-col">
        <div class="stack">
            <div class="card">
                <h2>{{ __('Upcoming sessions') }}</h2>
                @forelse($sessions as $session)
                    <div class="list-item"><span>{{ $session->title }} <span class="small muted">· {{ locale_date($session->starts_at) }}</span></span><span class="badge">{{ $session->level }}</span></div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }}</p>
                @endforelse
            </div>
            <div class="card">
                <h2>{{ __('Class slots') }}</h2>
                @forelse($slots as $slot)
                    <div class="list-item">
                        <span>{{ $slot->title }} <span class="small muted">· {{ locale_date($slot->starts_at) }} · {{ display_number($slot->bookings_count) }}/{{ display_number($slot->capacity) }} · {{ display_number($slot->price) }} {{ __('Toman') }}</span></span>
                        <form method="POST" action="{{ route('teacher.slot.destroy', $slot) }}">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" type="submit">{{ __('Delete') }}</button></form>
                    </div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }}</p>
                @endforelse
                <details style="margin-top:.8rem">
                    <summary class="btn btn-sm btn-outline" style="display:inline-flex">{{ __('Add class slot') }}</summary>
                    <form method="POST" action="{{ route('teacher.slot.store') }}" class="form-grid" style="margin-top:.8rem">
                        @csrf
                        <div class="field"><label for="slot_title">{{ __('Title') }}</label><input id="slot_title" name="title" required></div>
                        <div class="field"><label for="slot_type">{{ __('Type') }}</label><select id="slot_type" name="type"><option value="private">{{ __('Private') }}</option><option value="group">{{ __('Group') }}</option></select></div>
                        <div class="field"><label for="slot_level">{{ __('Level') }}</label><select id="slot_level" name="level"><option value="">{{ __('All levels') }}</option>@foreach(config('yazd.levels') as $lv)<option value="{{ $lv }}">{{ $lv }}</option>@endforeach</select></div>
                        <div class="field"><label for="slot_format">{{ __('Format') }}</label><select id="slot_format" name="format"><option value="online">{{ __('Online') }}</option><option value="in_person">{{ __('In person') }}</option></select></div>
                        <div class="field"><label for="slot_start">{{ __('Start') }}</label><input id="slot_start" type="datetime-local" name="starts_at" required></div>
                        <div class="field"><label for="slot_end">{{ __('End') }}</label><input id="slot_end" type="datetime-local" name="ends_at" required></div>
                        <div class="field"><label for="slot_capacity">{{ __('Capacity') }}</label><input id="slot_capacity" type="number" name="capacity" min="1" max="100" value="1" required></div>
                        <div class="field"><label for="slot_price">{{ __('Price') }} ({{ __('Toman') }})</label><input id="slot_price" type="number" name="price" min="0" value="0" required></div>
                        <div class="field"><label for="slot_location">{{ __('Location') }}</label><input id="slot_location" name="location"></div>
                        <div class="field"><label for="slot_url">{{ __('Meeting URL') }}</label><input id="slot_url" type="url" name="meeting_url" dir="ltr"></div>
                        <button class="btn" type="submit">{{ __('Save') }}</button>
                    </form>
                </details>
            </div>
        </div>
        <div class="card">
            <h2>{{ __('Weekly availability') }}</h2>
            @forelse($availabilities as $availability)
                <div class="list-item"><span>{{ ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'][$availability->weekday] ?? $availability->weekday }} · <span class="ltr">{{ $availability->start_time }}–{{ $availability->end_time }}</span></span>
                    <form method="POST" action="{{ route('teacher.availability.destroy', $availability) }}">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" type="submit">{{ __('Delete') }}</button></form>
                </div>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
            <form method="POST" action="{{ route('teacher.availability.store') }}" class="form-grid" style="margin-top:.8rem">
                @csrf
                <div class="field"><label for="weekday">{{ __('Weekday') }}</label><select id="weekday" name="weekday">@foreach(['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'] as $i => $day)<option value="{{ $i }}">{{ $day }}</option>@endforeach</select></div>
                <div class="field"><label for="start_time">{{ __('Start') }}</label><input id="start_time" type="time" name="start_time" required></div>
                <div class="field"><label for="end_time">{{ __('End') }}</label><input id="end_time" type="time" name="end_time" required></div>
                <button class="btn" type="submit">{{ __('Save') }}</button>
            </form>
        </div>
    </div>
</section>
@endsection
