@extends('layouts.email')

@section('title', 'Ad spend billing is on hold')

@section('content')
    <h1>Ad spend billing is on hold</h1>

    <p>We could not collect your ad spend payment. Please update your payment method.</p>

    @if (($summary['failed'] ?? 0) > 0)
        <p><strong>Some ads may still be spending.</strong> We could not confirm every campaign pause. We will retry, but please check your campaign status now.</p>
    @elseif (($summary['paused'] ?? 0) > 0)
        <p>The ad platforms confirmed the requested campaign stops. Spend incurred before the stops may still appear on your account.</p>
    @else
        <p>Check your campaign page for the latest status of each campaign.</p>
    @endif

    <p>After payment, we only request restarts for eligible campaigns that billing paused. Some campaigns may need your review.</p>

    <p style="text-align:center;margin:24px 0;">
        <a href="{{ ($tenantBaseUrl ?? url('')) }}{{ route('billing.ad-spend', absolute: false) }}" class="btn-primary">Update payment method</a>
    </p>

    <p>If you need help, reply to this email.</p>
@endsection
