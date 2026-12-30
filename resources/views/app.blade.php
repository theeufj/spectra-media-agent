<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        @if($clarityId = \App\Services\PortalAnalytics::clarityProjectId(request(), $page))
            {{-- Public guest documents have no forms. Keep the CSRF token out of the replay DOM. --}}
            <script>window.portalClarityId = @json($clarityId);</script>
        @else
            <meta name="csrf-token" content="{{ csrf_token() }}">
        @endif

        <!-- Favicons -->
        <link rel="icon" type="image/x-icon" href="/favicon.ico?v=2">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png?v=2">
        <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16.png?v=2">
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
        <link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png?v=2">
        <link rel="icon" type="image/png" sizes="512x512" href="/favicon-512.png?v=2">

        @php
            $meta = data_get($page, 'props.meta', []);
            $metaDescription = $meta['description'] ?? 'Review work, reports and requests from your SiteToSpend agents.';
        @endphp
        <title inertia>{{ $meta['title'] ?? 'Agent workspace | SiteToSpend' }}</title>
        <meta name="description" content="{{ $metaDescription }}">
        @if(request()->routeIs('learn.*') || data_get($page, 'props.commercial'))
            @include('learn.head')
        @elseif(request()->routeIs('landing', 'privacy', 'terms'))
            <link rel="canonical" href="{{ url()->current() }}">
        @else
            <meta name="robots" content="noindex, nofollow">
        @endif
        @if(request()->getHost() === 'sitetospend.com' && request()->routeIs('landing'))
            <meta name="msvalidate.01" content="7232E052219964466E2A0C364CB73E2F">
        @endif
        @if($analyticsId = \App\Services\PortalAnalytics::measurementId(request()))
            {{-- This loader only runs after opt-in, inside the empty measurement document. --}}
            <script>
                window.portalTag = Object.freeze({
                    id: @json($analyticsId),
                    load: function (target) {
                        const tag = target.createElement('script');
                        tag.async = true;
                        tag.referrerPolicy = 'no-referrer';
                        tag.src = 'https://www.googletagmanager.com/gtag/js?id={{ $analyticsId }}';
                        target.head.appendChild(tag);
                    }
                });
            </script>
        @endif
        @routes
        @viteReactRefresh
        @vite(['resources/js/app.jsx', "resources/js/Pages/{$page['component']}.jsx"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @if(data_get($page, 'props.commercial'))
            <div id="app" data-page="{{ json_encode($page) }}">
                @include('commercial.document', $page['props'])
            </div>
        @elseif(($page['component'] ?? '') === 'Agents/Discover' && !data_get($page, 'props.auth.user'))
            {{-- Serve product and consent information even when the visitor cannot load the app bundle. --}}
            <div id="app" data-page="{{ json_encode($page) }}">
                <main class="mx-auto max-w-2xl px-6 py-16 text-slate-800">
                    <h1 class="text-3xl font-semibold">SiteToSpend</h1>
                    <p class="mt-4">{{ $metaDescription }}</p>
                    <p class="mt-4">Use your invitation to sign in with Google. You can then share one Google Analytics property, Search Console site or Tag Manager container with your agents for reports.</p>
                    <nav class="mt-6 flex gap-6 underline">
                        <a href="{{ route('login') }}">Sign in</a>
                        <a href="{{ route('learn.index') }}">Knowledge hub</a>
                        <a href="{{ route('privacy') }}">Privacy policy</a>
                        <a href="{{ route('terms') }}">Terms of service</a>
                    </nav>
                </main>
            </div>
        @elseif(request()->routeIs('learn.*'))
            <div id="app" data-page="{{ json_encode($page) }}">
                @include('learn.document', $page['props'])
            </div>
        @elseif(request()->routeIs('privacy', 'terms'))
            {{-- Everyone receives readable public content; React replaces it on mount. --}}
            <div id="app" data-page="{{ json_encode($page) }}">
                <main class="mx-auto max-w-4xl px-6 py-16"><article>{!! data_get($page, 'props.legalContent') !!}</article></main>
            </div>
        @else
            @inertia
        @endif
    </body>
</html>
