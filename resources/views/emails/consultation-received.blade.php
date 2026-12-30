<!doctype html>
<html lang="en">
<body style="margin:0;background:#faf9f7;color:#172033;font:16px/1.55 Arial,sans-serif">
<div style="max-width:560px;margin:24px auto;background:white;padding:28px;border:1px solid #e6e2de;border-radius:12px">
    <div style="font-weight:bold;color:#ae3600">SiteToSpend</div>
    <h1 style="font-size:22px;margin:8px 0 20px">Consultation request #{{ $reference }}</h1>
    <p><strong>{{ $details['name'] }}</strong> from {{ $details['business'] }}<br>
        {{ $details['email'] }}</p>
    <p><strong>Service</strong><br>{{ $service }}</p>
    @if(filled($details['preferred_time'] ?? null))
        <p><strong>Availability</strong><br>{{ $details['preferred_time'] }}</p>
    @endif
    <p><strong>Message from the visitor</strong></p>
    <blockquote style="margin:0 0 24px;padding:12px 16px;background:#faf9f7;border-left:3px solid #eb510b;white-space:pre-wrap;overflow-wrap:anywhere">{{ $details['message'] }}</blockquote>
    <p>Check the <a href="{{ route('admin.agents.consultations.index') }}" style="color:#ae3600">consultation inbox</a> to see if a teammate has already responded. Reply to this email to contact the visitor, then mark the request as contacted.</p>
</div>
</body>
</html>
