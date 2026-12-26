@extends('layouts.app')
@section('title', __('Submission history').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Submissions') }}</span><h1>{{ __('Submission history') }}</h1></div><div class="btn-row"><a class="btn" href="{{ route('submissions.create', ['type' => 'writing']) }}">{{ __('Writing practice') }}</a><a class="btn btn-outline" href="{{ route('submissions.create', ['type' => 'speaking']) }}">{{ __('Speaking practice') }}</a></div></div>
    @include('student._nav')
    @if($submissions->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        <div class="table-wrap">
            <table>
                <thead><tr><th>{{ __('Type') }}</th><th>{{ __('Exercises') }}</th><th>{{ __('Date') }}</th><th>{{ __('Status') }}</th><th>{{ __('Score') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($submissions as $submission)
                    <tr>
                        <td>{{ $submission->type === 'writing' ? __('Writing practice') : __('Speaking practice') }}</td>
                        <td>{{ $submission->exercise?->title ?? '—' }}</td>
                        <td>{{ locale_date($submission->created_at, 'Y-m-d H:i') }}</td>
                        <td><span class="badge {{ $submission->status === 'graded' ? 'badge-ok' : 'badge-warn' }}">{{ $submission->status === 'graded' ? __('Graded') : __('Pending review') }}</span></td>
                        <td>{{ $submission->score !== null ? display_number($submission->score) : '—' }}</td>
                        <td><a class="btn btn-sm btn-ghost" href="{{ route('submissions.show', $submission) }}">{{ __('View') }}</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $submissions->links() }}
    @endif
</section>
@endsection
