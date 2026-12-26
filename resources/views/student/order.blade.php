@extends('layouts.app')
@section('title', __('Order').' #'.display_number($order->id).' | '.site_name())
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('orders.index') }}">{{ __('My orders') }}</a></nav>
    <div class="row-between" style="margin-top:.8rem">
        <h1 style="margin:0">{{ __('Order') }} #{{ display_number($order->id) }}</h1>
        <span class="badge {{ $order->status === 'paid' ? 'badge-ok' : ($order->status === 'pending' ? 'badge-warn' : ($order->status === 'failed' ? 'badge-err' : '')) }}">{{ $order->status }}</span>
    </div>
    <div class="card stack" style="margin-top:1rem">
        <div class="list-item"><span>{{ __('Description') }}</span><strong>{{ $order->description }}</strong></div>
        <div class="list-item"><span>{{ __('Amount') }}</span><span>{{ display_number(number_format($order->amount)) }} {{ __('Toman') }}</span></div>
        @if($order->discount_amount > 0)<div class="list-item"><span>{{ __('Discount') }} @if($order->coupon)({{ $order->coupon->code }})@endif</span><span>− {{ display_number(number_format($order->discount_amount)) }} {{ __('Toman') }}</span></div>@endif
        <div class="list-item"><span><strong>{{ __('Total') }}</strong></span><strong>{{ display_number(number_format($order->total_amount)) }} {{ __('Toman') }}</strong></div>
        <div class="list-item"><span>{{ __('Date') }}</span><span>{{ locale_date($order->created_at, 'Y-m-d H:i') }}</span></div>
        @if($order->reference)<div class="list-item"><span>{{ __('Reference') }}</span><span dir="ltr">{{ $order->reference }}</span></div>@endif
    </div>
    @if($order->status === 'pending')
        <div class="card" style="margin-top:1rem">
            @if($paymentConfigured)
                <form method="POST" action="{{ route('orders.pay', $order) }}">@csrf<button class="btn btn-lg" type="submit">{{ __('Pay now') }}</button></form>
                <p class="small muted" style="margin-top:.6rem">{{ __('You will be redirected to the payment gateway. The payment is confirmed only after the gateway verifies it.') }}</p>
            @else
                <div class="alert">{{ __('Online payment is not configured yet. Your order is saved as pending. Please contact support.') }}</div>
            @endif
        </div>
    @endif
    <div class="card" style="margin-top:1rem">
        <h2>{{ __('Payments') }}</h2>
        @forelse($order->payments as $payment)
            <div class="list-item"><span><span class="ltr">{{ $payment->gateway }}</span> · {{ display_number(number_format($payment->amount)) }} {{ __('Toman') }} @if($payment->reference_id)<span class="small muted ltr">· {{ $payment->reference_id }}</span>@endif</span><span class="badge {{ $payment->status === 'verified' ? 'badge-ok' : 'badge-warn' }}">{{ $payment->status }}</span></div>
        @empty
            <p class="small muted">{{ __('No items yet.') }}</p>
        @endforelse
        @if($order->refunds->isNotEmpty())
            <h3 style="margin-top:1rem">{{ __('Refunds') }}</h3>
            @foreach($order->refunds as $refund)
                <div class="list-item"><span>{{ display_number(number_format($refund->amount)) }} {{ __('Toman') }} @if($refund->reason)<span class="small muted">· {{ $refund->reason }}</span>@endif</span><span class="badge {{ $refund->status === 'completed' ? 'badge-ok' : 'badge-warn' }}">{{ $refund->status }}</span></div>
            @endforeach
        @endif
    </div>
</section>
@endsection
