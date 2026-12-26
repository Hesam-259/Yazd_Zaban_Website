@extends('admin.layout')
@section('title', __('Newsletter').' | '.__('Admin panel'))
@section('admin_content')
<div class="row-between" style="margin-bottom:1rem"><h1 style="margin:0">{{ __('Newsletter') }}</h1><a class="btn btn-outline" href="{{ route('admin.newsletter.export') }}">{{ __('Export CSV') }}</a></div>
<form method="GET" class="filters">
    <div class="field"><label for="q">{{ __('Search') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
    <div class="field"><label for="status">{{ __('Status') }}</label><select id="status" name="status"><option value="">{{ __('All') }}</option><option value="active" @selected(request('status') === 'active')>{{ __('Active') }}</option><option value="unsubscribed" @selected(request('status') === 'unsubscribed')>{{ __('Unsubscribed') }}</option></select></div>
    <button class="btn" type="submit">{{ __('Search') }}</button>
</form>
@if($subscribers->isEmpty())
    <div class="empty">{{ __('No results found.') }}</div>
@else
    <div class="table-wrap">
        <table>
            <thead><tr><th>{{ __('Email') }}</th><th>{{ __('Language') }}</th><th>{{ __('Consented at') }}</th><th>{{ __('Status') }}</th></tr></thead>
            <tbody>
            @foreach($subscribers as $subscriber)
                <tr>
                    <td class="ltr">{{ $subscriber->email }}</td>
                    <td>{{ $subscriber->locale }}</td>
                    <td>{{ locale_date($subscriber->consented_at, 'Y-m-d H:i') }}</td>
                    <td><span class="badge {{ $subscriber->unsubscribed_at ? 'badge-err' : 'badge-ok' }}">{{ $subscriber->unsubscribed_at ? __('Unsubscribed') : __('Active') }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    {{ $subscribers->links() }}
@endif
@endsection
