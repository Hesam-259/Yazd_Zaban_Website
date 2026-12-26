@extends('layouts.app')
@section('title', __('Submissions').' | '.__('Teacher panel'))
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Teacher panel') }}</span><h1>{{ __('Submissions') }}</h1></div></div>
    @include('teacher._nav')
    @if($submissions->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        <div class="table-wrap">
            <table>
                <thead><tr><th>{{ __('Student') }}</th><th>{{ __('Type') }}</th><th>{{ __('Course') }}</th><th>{{ __('Date') }}</th><th>{{ __('Status') }}</th><th>{{ __('Score') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($submissions as $submission)
                    <tr>
                        <td>{{ $submission->user->name }}</td>
                        <td>{{ $submission->type === 'writing' ? __('Writing practice') : __('Speaking practice') }}</td>
                        <td>{{ $submission->course?->title ?? '—' }}</td>
                        <td>{{ locale_date($submission->created_at, 'Y-m-d H:i') }}</td>
                        <td><span class="badge {{ $submission->status === 'graded' ? 'badge-ok' : 'badge-warn' }}">{{ $submission->status === 'graded' ? __('Graded') : __('Pending review') }}</span></td>
                        <td>{{ $submission->score !== null ? display_number($submission->score) : '—' }}</td>
                        <td><a class="btn btn-sm btn-outline" href="{{ route('teacher.submission', $submission) }}">{{ $submission->status === 'graded' ? __('View') : __('Review') }}</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $submissions->links() }}
    @endif
</section>
@endsection
