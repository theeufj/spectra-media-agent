<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="description" content="Plan a Google Ads test or check your agency or AI agent’s results. Get a free report with an optional independent AI review, agency brief and file for Claude or Codex.">
    <link rel="icon" href="data:,">
    <title>Free Google Ads Profitability Calculator &amp; Campaign Review | Site to Spend</title>
    {{-- This standalone page has no dynamic imports. Keep inline prefetch scripts out of its CSP. --}}
    @php
        $assets = (clone app(\Illuminate\Foundation\Vite::class))->usePrefetchStrategy(null);
    @endphp
    {{ $assets('resources/js/landingPageV2.jsx') }}
</head>
<body class="font-sans antialiased">
    <div id="calculator-preview" data-website="{{ $websiteUrl }}" data-keywords="{{ $keywordsUrl }}" data-competitors="{{ $competitorsUrl }}" data-review="{{ $reviewUrl }}"></div>
    <noscript>Turn on JavaScript to check your website and calculate Google Ads profitability.</noscript>
</body>
</html>
