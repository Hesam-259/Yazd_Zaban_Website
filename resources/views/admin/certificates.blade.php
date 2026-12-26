@extends('admin.layout')
@section('title', __('Certificates').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Certificates') }}</h1>
<form method="GET" class="filters">
    <div class="field"><label for="q">{{ __('Search') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
    <button class="btn" type="submit">{{ __('Search') }}</button>
</form>
@if($certificates->isEmpty())
    <div class="empty">{{ __('No results found.') }}</div>
@else
    <div class="table-wrap">
        <table>
            <thead><tr><th>{{ __('Certificate code') }}</th><th>{{ __('Student') }}</th><th>{{ __('Courses') }}</th><th>{{ __('Issued at') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($certificates as $certificate)
                <tr>
                    <td class="ltr">{{ $certificate->code }}</td>
                    <td>{{ $certificate->user?->name }}</td>
                    <td>{{ $certificate->course?->title }}</td>
                    <td>{{ locale_date($certificate->issued_at, 'Y-m-d') }}</td>
                    <td><span class="badge {{ $certificate->revoked_at ? 'badge-err' : 'badge-ok' }}">{{ $certificate->revoked_at ? __('Revoked') : __('Valid') }}</span></td>
                    <td>
                        @if($certificate->revoked_at)
                            <form method="POST" action="{{ route('admin.certificates.restore', $certificate) }}">@csrf<button class="btn btn-sm btn-outline" type="submit">{{ __('Restore') }}</button></form>
                        @else
                            <form method="POST" action="{{ route('admin.certificates.revoke', $certificate) }}" class="btn-row">@csrf<input name="reason" placeholder="{{ __('Reason') }}" required><button class="btn btn-sm btn-ghost" type="submit">{{ __('Revoke') }}</button></form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    {{ $certificates->links() }}
@endif
@endsection
