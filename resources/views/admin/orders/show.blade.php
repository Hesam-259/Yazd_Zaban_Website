@extends('admin.layout')
@section('title', __('Order').' #'.display_number($order->id).' | '.__('Admin panel'))
@section('admin_content')
<nav class="small muted"><a href="{{ route('admin.orders.index') }}">{{ __('Orders') }}</a> / #{{ display_number($order->id) }}</nav>
<div class="row-between" style="margin:.6rem 0 1rem"><h1 style="margin:0">{{ __('Order') }} #{{ display_number($order->id) }}</h1><span class="badge {{ $order->status === 'paid' ? 'badge-ok' : ($order->status === 'pending' ? 'badge-warn' : '') }}">{{ $order->status }}</span></div>
<div class="card stack">
    <div class="list-item"><span>{{ __('User') }}</span><span>{{ $order->user?->name }} · <span class="ltr">{{ $order->user?->phone }}</span></span></div>
    <div class="list-item"><span>{{ __('Description') }}</span><span>{{ $order->description }}</span></div>
    <div class="list-item"><span>{{ __('Item') }}</span><span class="ltr">{{ class_basename($order->orderable_type) }} #{{ $order->orderable_id }}</span></div>
    <div class="list-item"><span>{{ __('Amount') }}</span><span>{{ display_number(number_format($order->amount)) }} {{ __('Toman') }}</span></div>
    @if($order->discount_amount > 0)<div class="list-item"><span>{{ __('Discount') }} @if($order->coupon)({{ $order->coupon->code }})@endif</span><span>− {{ display_number(number_format($order->discount_amount)) }} {{ __('Toman') }}</span></div>@endif
    <div class="list-item"><span><strong>{{ __('Total') }}</strong></span><strong>{{ display_number(number_format($order->total_amount)) }} {{ __('Toman') }}</strong></div>
    @if($order->reference)<div class="list-item"><span>{{ __('Reference') }}</span><span class="ltr">{{ $order->reference }}</span></div>@endif
    <div class="list-item"><span>{{ __('Date') }}</span><span>{{ locale_date($order->created_at, 'Y-m-d H:i') }}</span></div>
</div>
<div class="card" style="margin-top:1rem">
    <h2>{{ __('Payments') }}</h2>
    @forelse($order->payments as $payment)
        <div class="list-item"><span><span class="ltr">{{ $payment->gateway }}</span> · {{ display_number(number_format($payment->amount)) }} {{ __('Toman') }} @if($payment->reference_id)<span class="small muted ltr">· {{ $payment->reference_id }}</span>@endif</span><span class="badge {{ $payment->status === 'verified' ? 'badge-ok' : 'badge-warn' }}">{{ $payment->status }}</span></div>
    @empty
        <p class="small muted">{{ __('No items yet.') }}</p>
    @endforelse
</div>
<div class="card" style="margin-top:1rem">
    <h2>{{ __('Refunds') }}</h2>
    @forelse($order->refunds as $refund)
        <div class="list-item"><span>{{ display_number(number_format($refund->amount)) }} {{ __('Toman') }} — {{ $refund->reason }} <span class="small muted">({{ $refund->requester?->name }})</span></span><span class="badge">{{ $refund->status }}</span></div>
    @empty
        <p class="small muted">{{ __('No items yet.') }}</p>
    @endforelse
    @if(in_array($order->status, ['paid', 'partially_refunded'], true) && ($refundable ?? 0) > 0)
        <form method="POST" action="{{ route('admin.orders.refund', $order) }}" class="form-grid" style="margin-top:1rem">
            @csrf
            <div class="field"><label for="amount">{{ __('Amount') }} ({{ __('Toman') }})</label><input id="amount" type="number" name="amount" min="1" max="{{ $refundable }}" value="{{ $refundable }}" required></div>
            <div class="field"><label for="reason">{{ __('Reason') }}</label><textarea id="reason" name="reason" required></textarea></div>
            <p class="small muted" style="margin:0">{{ __('This records the refund decision only. The money return must be performed in the payment gateway panel.') }}</p>
            <button class="btn" type="submit">{{ __('Create refund request') }}</button>
        </form>
    @endif
</div>
@endsection
