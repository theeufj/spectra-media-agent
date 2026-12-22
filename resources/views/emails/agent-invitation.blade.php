@extends('layouts.email')
@section('title', 'Your workspace invitation')
@section('content')
    <h1>Your workspace is ready</h1>
    @if ($agents !== null)
        <p>You've been invited to join Site to Spend as a workspace owner.</p>
        @if ($agents)
            <p>Your assigned agents</p>
            <ul>
                @foreach ($agents as $agent)
                    <li>{{ $agent }}</li>
                @endforeach
            </ul>
        @endif
        <p>Sign in with the Google Account that received this invitation. You can then choose which tools to share. Your agents can only read data unless you approve a change.</p>
    @else
        <p>The Site to Spend team has invited you to review agent reports and approve requests for <strong>{{ $businessName }}</strong>.</p>
    @endif
    <p><a href="{{ $acceptUrl }}" class="btn-primary">Open your invitation</a></p>
    <p>This link is for you only and expires in seven days. If you weren't expecting this invitation, you can ignore it.</p>
@endsection
