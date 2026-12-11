@extends('layouts.email')

@section('title', 'Payment received and campaign restarts confirmed')

@section('content')
    <h1>Payment received</h1>

    <p>Your payment went through and the ad platforms confirmed the campaigns we restarted are enabled. Delivery depends on platform approval, scheduling and budget.</p>

    <p>Your ad spend credit balance is {{ $credit->currency }} {{ number_format($credit->current_balance, 2) }}.</p>

    <p style="text-align:center;margin:24px 0;">
        <a href="{{ ($tenantBaseUrl ?? url('')) }}{{ route('campaigns.index', absolute: false) }}" class="btn-primary">Check campaign delivery</a>
    </p>

    <p>If you have questions, reply to this email.</p>
@endsection
