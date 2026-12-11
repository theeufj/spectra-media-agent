@extends('layouts.email')

@section('title', 'Payment required for advertising')

@section('content')
    <h1>Please update your payment method</h1>

    <p>Hi there,</p>

    <p>Your payment has failed for the second time. We asked the ad platforms to reduce your daily budgets by 50%. Check the current limits on your campaign page.</p>

    <div style="background:#f7fafc;border:1px solid #e8e5ef;border-radius:6px;padding:16px;margin:16px 0;">
        <p style="margin:0 0 8px;"><strong>Error:</strong> {{ $error }}</p>
        <p style="margin:0;"><strong>Current Balance:</strong> ${{ number_format($credit->current_balance, 2) }}</p>
    </div>

    <h2>Urgent Action Required</h2>

    <p>If the next payment fails, we will ask the ad platforms to pause your campaigns.</p>

    <p style="text-align:center;margin:24px 0;">
        <a href="{{ ($tenantBaseUrl ?? url('')) }}{{ route('billing.ad-spend', absolute: false) }}" class="btn-primary">Fix Payment Now</a>
    </p>

    <h2>Current Status:</h2>

    <table style="width:100%;border-collapse:collapse;margin:16px 0;">
        <thead>
            <tr>
                <th style="text-align:left;padding:8px 12px;border:1px solid #e8e5ef;background:#f7fafc;">Status</th>
                <th style="text-align:left;padding:8px 12px;border:1px solid #e8e5ef;background:#f7fafc;">Value</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td style="padding:8px 12px;border:1px solid #e8e5ef;">Requested budget reduction</td>
                <td style="padding:8px 12px;border:1px solid #e8e5ef;">50%</td>
            </tr>
            <tr>
                <td style="padding:8px 12px;border:1px solid #e8e5ef;">Failed Attempts</td>
                <td style="padding:8px 12px;border:1px solid #e8e5ef;">{{ $credit->failed_charge_count }}</td>
            </tr>
            <tr>
                <td style="padding:8px 12px;border:1px solid #e8e5ef;">Time Until Pause</td>
                <td style="padding:8px 12px;border:1px solid #e8e5ef;">~24 hours</td>
            </tr>
        </tbody>
    </table>

    <p>Please update your payment method immediately to prevent campaign interruption.</p>
@endsection
