@extends('admin.layout')
@section('title', __('Refunds').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Refunds') }}</h1>
@if($refunds->isEmpty())
    <div class="empty">{{ __('No items yet.') }}</div>
@else
    <div class="table-wrap">
        <table>
            <thead><tr><th>#</th><th>{{ __('Order') }}</th><th>{{ __('User') }}</th><th>{{ __('Amount') }} ({{ __('Toman') }})</th><th>{{ __('Reason') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($refunds as $refund)
                <tr>
                    <td>{{ display_number($refund->id) }}</td>
                    <td><a href="{{ route('admin.orders.show', $refund->order_id) }}">#{{ display_number($refund->order_id) }}</a></td>
                    <td>{{ $refund->order?->user?->name }}</td>
                    <td>{{ display_number(number_format($refund->amount)) }}</td>
                    <td>{{ $refund->reason }}</td>
                    <td><span class="badge">{{ $refund->status }}</span></td>
                    <td>
                        <form method="POST" action="{{ route('admin.refunds.update', $refund) }}" class="btn-row">@csrf
                            <select name="status" aria-label="{{ __('Status') }}">@foreach(['requested', 'approved', 'rejected', 'processed'] as $st)<option value="{{ $st }}" @selected($refund->status === $st)>{{ $st }}</option>@endforeach</select>
                            <button class="btn btn-sm" type="submit">{{ __('Save') }}</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    {{ $refunds->links() }}
@endif
@endsection
