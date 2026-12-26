@extends('layouts.app')
@section('title', __('Free Discussion').' | '.__('Teacher panel'))
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Teacher panel') }}</span><h1>{{ __('Free Discussion') }}</h1></div></div>
    @include('teacher._nav')
    @if($sessions->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        <div class="table-wrap">
            <table>
                <thead><tr><th>{{ __('Title') }}</th><th>{{ __('Level') }}</th><th>{{ __('Date') }}</th><th>{{ __('Status') }}</th><th>{{ __('Participants') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($sessions as $session)
                    <tr>
                        <td>{{ $session->title }}</td>
                        <td>{{ $session->level }}</td>
                        <td>{{ locale_date($session->starts_at) }}</td>
                        <td><span class="badge {{ $session->is_published ? 'badge-ok' : 'badge-warn' }}">{{ $session->is_published ? __('Published') : __('Draft') }}</span></td>
                        <td>{{ display_number($session->confirmed_count) }} / {{ display_number($session->capacity) }}</td>
                        <td><a class="btn btn-sm btn-outline" href="{{ route('teacher.session', $session) }}">{{ __('Manage') }}</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $sessions->links() }}
    @endif
</section>
@endsection
