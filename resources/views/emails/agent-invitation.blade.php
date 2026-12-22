@extends('layouts.email')
@section('title', 'Your workspace invitation')
@section('content')
    <h1>Your workspace is ready</h1>
    <p>The Site to Spend team has invited you to review agent reports and approve requests for <strong>{{ $businessName }}</strong>.</p>
    <p><a href="{{ $acceptUrl }}" class="btn-primary">Open your invitation</a></p>
    <p>This link is for you only and expires in seven days. If you weren't expecting this invitation, you can ignore it.</p>
@endsection
