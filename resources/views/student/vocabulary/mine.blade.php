@extends('layouts.app')
@section('title', __('My words').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('My vocabulary') }}</span><h1>{{ __('My words') }}</h1></div><a class="btn" href="{{ route('vocabulary.study') }}">{{ __('Review now') }}</a></div>
    @include('student._nav')
    <div class="tabs">
        <a href="{{ route('vocabulary.mine') }}" class="{{ ! request('status') ? 'active' : '' }}">{{ __('All') }}</a>
        <a href="{{ route('vocabulary.mine', ['status' => 'learning']) }}" class="{{ request('status') === 'learning' ? 'active' : '' }}">{{ __('Learning') }}</a>
        <a href="{{ route('vocabulary.mine', ['status' => 'known']) }}" class="{{ request('status') === 'known' ? 'active' : '' }}">{{ __('Known') }}</a>
        <a href="{{ route('vocabulary.mine', ['status' => 'difficult']) }}" class="{{ request('status') === 'difficult' ? 'active' : '' }}">{{ __('Difficult') }}</a>
    </div>
    @if($entries->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        <div class="table-wrap">
            <table>
                <thead><tr><th>{{ __('Words') }}</th><th>Meaning</th><th>{{ __('Decks') }}</th><th>{{ __('Status') }}</th><th>Box</th><th>{{ __('Due now') }}</th></tr></thead>
                <tbody>
                @foreach($entries as $entry)
                    <tr>
                        <td dir="ltr"><strong>{{ $entry->word->word }}</strong></td>
                        <td>{{ $entry->word->meaning_fa ?? '—' }}</td>
                        <td>{{ $entry->word->deck?->title ?? '—' }}</td>
                        <td><span class="badge {{ $entry->status === 'known' ? 'badge-ok' : ($entry->status === 'difficult' ? 'badge-err' : '') }}">{{ __(ucfirst($entry->status)) }}</span></td>
                        <td>{{ display_number($entry->box) }}</td>
                        <td>{{ locale_date($entry->due_at, 'Y-m-d') }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $entries->links() }}
    @endif
</section>
@endsection
