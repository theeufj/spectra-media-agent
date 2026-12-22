<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <!-- Favicons -->
        <link rel="icon" type="image/x-icon" href="/favicon.ico?v=2">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png?v=2">
        <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16.png?v=2">
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
        <link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png?v=2">
        <link rel="icon" type="image/png" sizes="512x512" href="/favicon-512.png?v=2">

        {{--
            Per-page metadata, rendered server-side.

            The React pages already set <Head> tags, but Inertia applies those in
            the browser. Google runs JavaScript so it eventually sees them;
            Facebook, LinkedIn, Slack and X do not, so every shared link showed
            the same generic title and description no matter which page it
            pointed at — and the server HTML carried no <title> at all.

            Controllers pass a `meta` prop; anything they omit falls back to the
            site defaults below.
        --}}
        @php
            $meta = data_get($page ?? [], 'props.meta', []);
            // Defaults speak the tenant's own brand — a realpropertyads.com
            // page must not fall back to a sitetospend title.
            $tenantCfg = request()->attributes->get('tenant', config('tenants.'.config('tenants.default'), []));
            $tenantBrand = ($tenantCfg['logo_text'] ?? 'sitetospend').' — '.($tenantCfg['tagline'] ?? 'AI-Powered Ad Campaign Management');
            $singlePlan = \App\Support\Tenant::singlePlan($tenantCfg['key'] ?? null);
            $agentPage = str_starts_with($page['component'] ?? '', 'Agents/')
                || (data_get($page, 'props.inviteOnly') && str_starts_with($page['component'] ?? '', 'Auth/'))
                || data_get($page, 'props.auth.user.active_customer.advertising_enabled') === false;
            if ($agentPage) {
                $tenantBrand = 'Agent workspace | Site to Spend';
                $meta['description'] ??= 'Review work and requests from your Site to Spend agents.';
            }
            $metaTitle = $meta['title'] ?? $tenantBrand;
            $metaDescription = $meta['description'] ?? ($singlePlan ? 'Google Ads management for one small business workspace. Review your ads and budget before launch and track your campaign results.' : 'AI-powered ad campaign management across Google Ads, Facebook Ads, Microsoft Ads, and LinkedIn. 6 autonomous agents optimize your campaigns 24/7.');
            $metaCanonical = $meta['canonical'] ?? str_replace('http://', 'https://', url()->current());
            $metaBrand = parse_url($metaCanonical, PHP_URL_HOST) === config('public_seo.shared_host')
                ? 'sitetospend' : ($tenantCfg['logo_text'] ?? 'sitetospend');
            $metaType = $meta['type'] ?? 'website';
            $metaSchema = $meta['schema'] ?? null;
        @endphp

        {{--
            One title element, not two. A second hard-coded <title inertia> used to
            sit above the favicons, so every page shipped two of them: browsers and
            crawlers take the first, which meant the per-page title below was never
            the one that counted. The `inertia` attribute stays here so client-side
            navigation still updates it.
        --}}
        <title inertia>{{ $metaTitle }}</title>

        @if(request()->getHost() === 'sitetospend.com' && request()->routeIs('landing'))
            <meta name="msvalidate.01" content="7232E052219964466E2A0C364CB73E2F">
        @endif

        <!-- Canonical URL -->
        <link rel="canonical" href="{{ $metaCanonical }}" />

        <!-- SEO Meta Tags -->
        <meta name="description" content="{{ $metaDescription }}">
        @unless($agentPage)
        <meta name="keywords" content="{{ $singlePlan ? 'Google Ads management, small business advertising, Google Ads automation, conversion tracking' : 'AI ad management, AI marketing platform, Google Ads automation, Facebook Ads AI, automated ad campaigns, digital advertising AI, campaign optimization, ad spend management' }}">
        @endunless
        <meta name="author" content="{{ $metaBrand }}">

        <!-- Open Graph Meta Tags (for social sharing) -->
        <meta property="og:title" content="{{ $meta['og_title'] ?? $metaTitle }}">
        <meta property="og:description" content="{{ $meta['og_description'] ?? $metaDescription }}">
        <meta property="og:image" content="{{ url('/og-image.png?v=2') }}">
        <meta property="og:url" content="{{ $metaCanonical }}">
        <meta property="og:type" content="{{ $metaType }}">
        <meta property="og:site_name" content="{{ $metaBrand }}">

        <!-- Twitter Card Meta Tags -->
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="{{ $meta['og_title'] ?? $metaTitle }}">
        <meta name="twitter:description" content="{{ $meta['og_description'] ?? $metaDescription }}">
        <meta name="twitter:image" content="{{ url('/twitter-image.png') }}">

        {{--
            Structured data, rendered server-side for the same reason the tags
            above are.

            The pages used to build this graph inside a React <Head>, so it
            existed only after hydration. Google's renderer gets there; GPTBot,
            ClaudeBot, PerplexityBot, Google-Extended and Applebot-Extended do
            not run JavaScript, and public/robots.txt names every one of them and
            lets them in. They were being invited to a page whose <body> is a
            single empty div.

            JSON_HEX_TAG is what stops a `</script>` inside any answer from
            closing this element early; the rest is cosmetic. Controllers pass
            @graph nodes, not a whole document, so pages can compose several
            types without each one shipping its own @context.
        --}}
        @if($metaSchema)
        <script type="application/ld+json">{!! json_encode(
            ['@'.'context' => 'https://schema.org', '@graph' => $metaSchema],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG,
        ) !!}</script>
        @endif

        @php
            $funnel = app(\App\Services\SignupFunnel::class);
            $previewHome = request()->routeIs('landing') && data_get($page, 'props.publicContent') && $funnel->ownHost(request());
            $fontStyles = 'https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap';
        @endphp
        <link rel="preconnect" href="https://fonts.bunny.net">
        @if($previewHome)
            {{-- A stalled font provider must not hold up HTML parsing or the interactive form. --}}
            <link href="{{ $fontStyles }}" rel="stylesheet" media="print" onload="this.media='all'" />
            <noscript><link href="{{ $fontStyles }}" rel="stylesheet" /></noscript>
        @else
            <link href="{{ $fontStyles }}" rel="stylesheet" />
        @endif

        <!-- Scripts -->
        @routes
        @viteReactRefresh
        @if($previewHome && $funnel->canMeasurePage(request()))
            @vite('resources/js/visibleHomepage.js')
        @endif
        @vite(['resources/js/app.jsx', "resources/js/Pages/{$page['component']}.jsx"])
        @inertiaHead

        @php($trackBrowser = ! $agentPage && ! $funnel->ignoreBrowserTags(request()))
        @if($trackBrowser)
        <!-- Google Ads tag -->
        {{-- AW-18115663500 owns every conversion action in this account — all seven,
             verified against conversion_action.tag_snippets. AW-16797144138 owned
             none, and loading it here is what made it look like the conversion
             account: utils/conversions.js hardcoded it and Google silently
             discarded every hit, because a label paired with an account that does
             not own it fails without an error. --}}
        <script async src="https://www.googletagmanager.com/gtag/js?id=AW-18115663500"></script>
        <script>
            window.dataLayer = window.dataLayer || [];
            function gtag(){dataLayer.push(arguments);}
            gtag('js', new Date());
            gtag('config', 'AW-18115663500');
            gtag('config', 'G-WKHRP9NJPD');
        </script>
        <!-- End Google Ads tag -->

        <!-- Google Tag Manager (existing) -->
            <script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
            new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
            j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
            'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
            })(window,document,'script','dataLayer','GTM-KHFLQZ8S');</script>
        <!-- End Google Tag Manager -->

        <!-- Google Tag Manager (Spectra — conversion tracking) -->
            <script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
            new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
            j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
            'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
            })(window,document,'script','dataLayer','GTM-NF47M2K8');</script>
        <!-- End Google Tag Manager (Spectra) -->

@if(config('microsoftads.uet_tag_id'))
        <!-- Microsoft Ads UET Tag -->
        <script>(function(w,d,t,r,u){var f,n,i;w[u]=w[u]||[],f=function(){var o={ti:"{{ config('microsoftads.uet_tag_id') }}"};o.q=w[u],w[u]=new UET(o),w[u].push("pageLoad")},n=d.createElement(t),n.src=r,n.async=1,n.onload=n.onreadystatechange=function(){var s=this.readyState;s&&s!=="loaded"&&s!=="complete"||(f(),n.onload=n.onreadystatechange=null)},i=d.getElementsByTagName(t)[0],i.parentNode.insertBefore(n,i)})(window,document,"script","//bat.bing.com/bat.js","uetq");</script>
        {{-- alt="" marks this as decorative: it is a tracking pixel, not content. --}}
        <noscript><img src="//bat.bing.com/action/0?ti={{ config('microsoftads.uet_tag_id') }}&Ver=2" height="0" width="0" alt="" style="display:none; visibility:hidden;" /></noscript>
        <!-- End Microsoft Ads UET Tag -->
        @endif
        @endif
    </head>
    <body class="font-sans antialiased">
        @if($trackBrowser)
        <!-- Google Tag Manager (noscript) -->
            <noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-KHFLQZ8S"
            height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
        <!-- End Google Tag Manager (noscript) -->
        <!-- Google Tag Manager (noscript — Spectra) -->
            <noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-NF47M2K8"
            height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
        <!-- End Google Tag Manager (noscript — Spectra) -->
        @endif
        @if(($page['component'] ?? '') === 'Agents/Discover' && !data_get($page, 'props.auth.user'))
            {{-- Serve product and consent information even when the visitor cannot load the app bundle. --}}
            <div id="app" data-page="{{ json_encode($page) }}">
                <main class="mx-auto max-w-2xl px-6 py-16 text-slate-800">
                    <h1 class="text-3xl font-semibold">SiteToSpend</h1>
                    <p class="mt-4">{{ $metaDescription }}</p>
                    <p class="mt-4">Use your invitation to sign in with Google. You can then share one Google Analytics property, Search Console site or Tag Manager container with your agents for reports.</p>
                    <nav class="mt-6 flex gap-6 underline">
                        <a href="{{ route('login') }}">Sign in</a>
                        <a href="{{ route('privacy') }}">Privacy policy</a>
                        <a href="{{ route('terms') }}">Terms of service</a>
                    </nav>
                </main>
            </div>
        @elseif(data_get($page ?? [], 'props.publicContent'))
            {{-- Everyone receives readable public content; React replaces it on mount. --}}
            <div id="app" data-page="{{ json_encode($page) }}">
                @include('public-content')
            </div>
        @else
            @inertia
        @endif
    </body>
</html>
