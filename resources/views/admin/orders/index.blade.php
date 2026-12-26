@extends('admin.layout')
@section('title', __('Orders').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Orders') }}</h1>
<form method="GET" class="filters">
    <div class="field"><label for="q">{{ __('Search') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
    <div class="field"><label for="status">{{ __('Status') }}</label><select id="status" name="status"><option value="">{{ __('All') }}</option>@foreach(\App\Models\Order::STATUSES as $st)<option value="{{ $st }}" @selected(request('status') === $st)>{{ $st }}</option>@endforeach</select></div>
    <button class="btn" type="submit">{{ __('Search') }}</button>
</form>
@if($orders->isEmpty())
    <div class="empty">{{ __('No results found.') }}</div>
@else
    <div class="table-wrap">
        <table>
            <thead><tr><th>#</th><th>{{ __('User') }}</th><th>{{ __('Description') }}</th><th>{{ __('Total') }} ({{ __('Toman') }})</th><th>{{ __('Status') }}</th><th>{{ __('Date') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($orders as $order)
                <tr>
                    <td>{{ display_number($order->id) }}</td>
                    <td>{{ $order->user?->name }}</td>
                    <td>{{ $order->description }}</td>
                    <td>{{ display_number(number_format($order->total_amount)) }}</td>
                    <td><span class="badge {{ $order->status === 'paid' ? 'badge-ok' : ($order->status === 'pending' ? 'badge-warn' : '') }}">{{ $order->status }}</span></td>
                    <td>{{ locale_date($order->created_at, 'Y-m-d H:i') }}</td>
                    <td><a class="btn btn-sm btn-outline" href="{{ route('admin.orders.show', $order) }}">{{ __('View') }}</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    {{ $orders->links() }}
@endif
@endsection
