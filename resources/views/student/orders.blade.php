@extends('layouts.app')
@section('title', __('My orders').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('My orders') }}</span><h1>{{ __('My orders') }}</h1></div></div>
    @include('student._nav')
    @if($orders->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        <div class="table-wrap">
            <table>
                <thead><tr><th>#</th><th>{{ __('Description') }}</th><th>{{ __('Amount') }} ({{ __('Toman') }})</th><th>{{ __('Status') }}</th><th>{{ __('Date') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($orders as $order)
                    <tr>
                        <td>{{ display_number($order->id) }}</td>
                        <td>{{ $order->description }}</td>
                        <td>{{ display_number(number_format($order->total_amount)) }}</td>
                        <td><span class="badge {{ $order->status === 'paid' ? 'badge-ok' : ($order->status === 'pending' ? 'badge-warn' : '') }}">{{ $order->status }}</span></td>
                        <td>{{ locale_date($order->created_at, 'Y-m-d H:i') }}</td>
                        <td><a class="btn btn-sm btn-ghost" href="{{ route('orders.show', $order) }}">{{ __('View') }}</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $orders->links() }}
    @endif
</section>
@endsection
