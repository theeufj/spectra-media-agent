@php
    $publicProps = data_get($page, 'props', []);
    $publicType = data_get($publicProps, 'publicContent.type');
    $publicTenant = data_get($publicProps, 'tenant', []);
    $publicBrand = data_get($publicTenant, 'logo_text', 'sitetospend');
    $singlePlan = \App\Support\Tenant::singlePlan(data_get($publicTenant, 'key'));
    $previewHomepage = data_get($page, 'component') === 'Landing';
    $previewGuide = $singlePlan && in_array($publicType, ['blog-article', 'blog-index'], true);
    $previewEntry = $publicType === 'service' || ($singlePlan && ($previewGuide || $publicType === 'marketing'));
    $earlyExitMonths = data_get($publicProps, 'earlyExitMonths', 3);
    $earlyExitFeeUsd = data_get($publicProps, 'earlyExitFeeUsd');
    $monthlyFeeCents = data_get($publicProps, 'plans.0.price_cents');
    $formatUsd = static fn ($usd) => 'US$'.number_format($usd, fmod($usd, 1.0) ? 2 : 0);
@endphp
<div class="min-h-screen bg-gray-50 text-gray-900">
    <header class="border-b border-gray-200 bg-white">
        <nav class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-6 py-5" aria-label="Main navigation">
            <a href="/" class="text-2xl font-bold text-gray-900">{{ $publicBrand }}</a>
            <div class="flex flex-wrap gap-5 text-sm font-semibold">
                <a href="/google-ads-management">Google Ads</a>
                <a href="/features">Features</a>
                <a href="/pricing">Pricing</a>
                <a href="/blog">Blog</a>
                @if($previewEntry)<a href="{{ $previewHomepage ? '#build-my-ads' : '/#build-my-ads' }}">{{ $previewHomepage ? 'Free ad preview' : ($publicType === 'service' ? 'Build my ads' : 'Preview my ads') }}</a>@else<a href="/register">Get started</a>@endif
            </div>
        </nav>
    </header>
    <main class="mx-auto max-w-5xl px-6 py-10 sm:py-16">
        @if($publicType === 'blog-index')
            <h1 class="text-3xl font-extrabold sm:text-4xl">Google Ads &amp; digital advertising guides</h1>
            <p class="mt-5 max-w-3xl text-lg leading-relaxed text-gray-600">Plain-English guides to Google Ads, Smart Bidding, AI campaign management and everything in between.</p>
            @if($previewGuide)
                <p class="mt-4"><a href="/#build-my-ads" class="font-semibold underline">Preview my ads</a> · Free with your website. No signup or credit card.</p>
            @endif
            <nav aria-label="Article categories" class="my-8 flex flex-wrap gap-3">
                <a href="/blog" class="rounded-full border border-gray-200 bg-white px-4 py-3" @if(!data_get($publicProps, 'activeCategory')) aria-current="page" @endif>All ({{ data_get($publicProps, 'articleCount', 0) }})</a>
                @foreach(data_get($publicProps, 'categories', []) as $category)
                    <a href="/blog?{{ http_build_query(['category' => $category['name']]) }}" class="rounded-full border border-gray-200 bg-white px-4 py-3" @if(data_get($publicProps, 'activeCategory') === $category['name']) aria-current="page" @endif>{{ $category['name'] }} ({{ $category['count'] }})</a>
                @endforeach
            </nav>
            <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                @foreach(data_get($publicProps, 'articles', []) as $article)
                    <article class="rounded-xl border border-gray-200 bg-white p-6">
                        <p class="mb-3 text-sm text-gray-600">{{ $article['category'] }} · {{ $article['read_time'] }}</p>
                        <h2 class="text-xl font-bold"><a href="{{ $article['href'] }}">{{ $article['title'] }}</a></h2>
                        <p class="mt-3 leading-relaxed text-gray-600">{{ $article['description'] }}</p>
                    </article>
                @endforeach
            </div>
            @if(data_get($publicProps, 'pagination.last_page', 1) > 1)
                <nav aria-label="Article pages" class="mt-10 flex flex-wrap justify-center gap-3">
                    @if(data_get($publicProps, 'pagination.previous'))
                        <a href="{{ data_get($publicProps, 'pagination.previous') }}" rel="prev" class="rounded-lg border bg-white px-4 py-3">← Previous</a>
                    @endif
                    @foreach(data_get($publicProps, 'pagination.pages', []) as $link)
                        <a href="{{ $link['url'] }}" class="rounded-lg border bg-white px-4 py-3" @if($link['number'] === data_get($publicProps, 'pagination.current_page')) aria-current="page" @endif>{{ $link['number'] }}</a>
                    @endforeach
                    @if(data_get($publicProps, 'pagination.next'))
                        <a href="{{ data_get($publicProps, 'pagination.next') }}" rel="next" class="rounded-lg border bg-white px-4 py-3">Next →</a>
                    @endif
                </nav>
            @endif
            @if(count(data_get($publicProps, 'moreGuides', [])))
                <nav aria-labelledby="more-guides" class="mt-10 border-t pt-8">
                    <h2 id="more-guides" class="text-2xl font-bold">More advertising guides</h2>
                    <ul class="mt-4 grid gap-x-10 sm:grid-cols-2">
                        @foreach($publicProps['moreGuides'] as $guide)
                            <li class="border-b"><a class="block py-3 font-medium underline" href="{{ $guide['href'] }}">{{ $guide['title'] }}</a></li>
                        @endforeach
                    </ul>
                </nav>
            @endif
        @elseif($publicType === 'blog-article')
            @php($article = data_get($publicProps, 'article', []))
            <nav aria-label="Breadcrumb" class="mb-5 text-sm"><a href="/blog">Blog</a> / {{ $article['title'] }}</nav>
            <h1 class="text-3xl font-extrabold sm:text-4xl">{{ $article['title'] }}</h1>
            <p class="mt-5 text-lg leading-relaxed text-gray-600">{{ $article['description'] }}</p>
            <p class="mt-4 text-sm text-gray-600">{{ $article['read_time'] }} @if(isset($article['modified'])) · Updated <time datetime="{{ $article['modified'] }}">{{ \Carbon\Carbon::parse($article['modified'])->format('j M Y') }}</time> @endif</p>
            @if($previewGuide)
                <p class="mt-4"><a href="/#build-my-ads" class="font-semibold underline">Preview my ads</a> · Free with your website. No signup or credit card.</p>
            @endif
            @if(data_get($publicProps, 'publicContent.starterPriceCents') > 0)
                <noscript><section class="mt-6" id="cost-calculator">
                    <h2 class="text-2xl font-bold">Compare your monthly costs</h2>
                    <p>Enable JavaScript to enter your own budget, hours and agency quote, or follow the worked example below.</p>
                </section></noscript>
            @endif
            <article class="prose-article mt-8 rounded-2xl border border-gray-200 bg-white p-6 sm:p-10">{!! $article['content'] !!}</article>
            @if($previewGuide)
                <section class="mt-8">
                    <h2 class="text-2xl font-bold">What would your Google ad look like?</h2>
                    <p>Enter your website for a free draft. Create an account only if you want to save it.</p>
                    <a class="mt-3 inline-block font-semibold underline" href="/#build-my-ads">Preview my ads</a>
                </section>
            @endif
            <aside class="mt-10" aria-label="Related articles">
                <h2 class="text-2xl font-bold">More articles</h2>
                <ul class="mt-4 space-y-3">
                    @foreach(data_get($publicProps, 'relatedArticles', []) as $related)
                        <li><a href="{{ $related['href'] }}" class="font-semibold underline">{{ $related['title'] }}</a></li>
                    @endforeach
                </ul>
            </aside>
        @elseif($publicType === 'legal')
            <article class="prose-article rounded-2xl border border-gray-200 bg-white p-6 sm:p-10">{!! data_get($publicProps, 'legalContent') !!}</article>
        @elseif($publicType === 'marketing')
            @php($marketing = data_get($publicProps, 'publicContent', []))
            @if(!empty($marketing['eyebrow']))<p class="mb-4 text-sm font-semibold uppercase tracking-wider">{{ $marketing['eyebrow'] }}</p>@endif
            <h1 class="text-3xl font-extrabold sm:text-4xl">{{ $marketing['headline'] }}</h1>
            <p class="mt-5 text-lg leading-relaxed text-gray-600">{{ $marketing['intro'] }}</p>
            @if($previewHomepage)
                <noscript><p id="build-my-ads" class="mt-5">Enable JavaScript to enter your website and generate your ad preview.</p></noscript>
                @if($marketing['managementPrice'])
                    <p class="mt-4 text-sm text-gray-600">Optional Google Ads management costs <strong>{{ $marketing['managementPrice'] }}/month</strong>. Ad spend is separate.</p>
                @endif
                <section id="sample-report" aria-labelledby="sample-report-title" class="mt-8 rounded-2xl border border-gray-200 p-6 sm:p-8">
                    <h2 id="sample-report-title" class="text-2xl font-bold">What did the ads buy?</h2>
                    <p class="mt-3 font-semibold">Example report · Fictional campaign</p>
                    <p class="mt-2 leading-relaxed text-gray-600">Harbour Plumbing’s residential leak repair campaign spent US$280 on Google Search for 56 clicks and 7 tracked enquiry forms. That works out to US$40 in ad spend per enquiry. The management fee is separate.</p>
                    <p class="mt-2 leading-relaxed text-gray-600">After reviewing search terms, we excluded “plumbing courses” because the business sells repairs. The owner can check which enquiries turned into booked jobs before increasing the budget.</p>
                </section>
            @endif
            @if($singlePlan && data_get($page, 'component') === 'About')
                <p class="mt-4">For help with the service or a guide correction, email <a class="font-semibold underline" href="mailto:support@sitetospend.com">support@sitetospend.com</a>.</p>
            @endif
            @foreach($marketing['sections'] ?? [] as $section)
                <section @if(data_get($page, 'component') === 'HowItWorks') id="step-{{ $loop->iteration }}" @endif class="mt-8 rounded-2xl border border-gray-200 bg-white p-6 sm:p-8">
                    <h2 class="text-2xl font-bold">{{ $section['title'] }}</h2>
                    <p class="mt-4 leading-relaxed text-gray-600">{{ $section['body'] }}</p>
                </section>
            @endforeach
            @if(count(data_get($publicProps, 'plans', [])) > 0)
                <section class="mt-10" aria-labelledby="marketing-plans">
                    <h2 id="marketing-plans" class="text-2xl font-bold">{{ $singlePlan ? 'Google Ads management' : 'Current management plans' }}</h2>
                    <p class="mt-3 text-gray-600">Prices are in USD. Advertising spend is separate.</p>
                    <div class="mt-6 grid gap-6 sm:grid-cols-2">
                        @foreach(data_get($publicProps, 'plans', []) as $plan)
                            <div class="rounded-xl border border-gray-200 bg-white p-6">
                                <h3 class="text-xl font-bold">{{ data_get($plan, 'name') }}</h3>
                                <p class="mt-3 text-xl font-semibold">@if(data_get($plan, 'price_cents') > 0) US${{ number_format(data_get($plan, 'price_cents') / 100, 0) }}/{{ data_get($plan, 'billing_interval') === 'year' ? 'year' : 'mo' }} @else Contact us @endif</p>
                                <p class="mt-3 text-gray-600">{{ data_get($plan, 'description') }}</p>
                                <ul class="mt-4 space-y-2">@foreach((data_get($plan, 'features') ?? []) as $feature)<li>{{ $feature }}</li>@endforeach</ul>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
            @if($singlePlan && data_get($page, 'component') === 'Pricing')
                @if(count(data_get($publicProps, 'plans', [])) === 0)
                    <p class="mt-6">Paid signup is currently unavailable. You can still <a href="/#build-my-ads" class="font-semibold underline">preview ads for your business</a>.</p>
                @endif
                <section id="management-billing" class="mt-8 rounded-xl border border-gray-200 bg-white p-6">
                    <h2 class="text-2xl font-bold">Before you launch</h2>
                    <p class="mt-3">Your first prepaid ad credit covers seven days of estimated advertising spend. A US$20 daily budget means US$140 in initial ad credit. We reconcile actual spend and top up the balance when it runs low.</p>
                    @if($earlyExitMonths > 0)
                    <p class="mt-3">If we build in an advertising account you own or control, cancelling or removing access in your first {{ $earlyExitMonths === 1 ? 'paid month' : $earlyExitMonths.' paid months' }} can trigger a {{ $formatUsd($earlyExitFeeUsd) }} setup fee, less subscription fees already paid. @if($earlyExitMonths > 1 && $monthlyFeeCents) After one paid month at {{ $formatUsd($monthlyFeeCents / 100) }}, that leaves {{ $formatUsd(max(0, $earlyExitFeeUsd - $monthlyFeeCents / 100)) }}. @endif Accounts we provision and operate for you are exempt. <a href="/terms-of-service#early-exit" class="font-semibold underline">Read the early-exit terms</a>.</p>
                    @endif
                </section>
            @endif
            @if(data_get($publicProps, 'setupFeeUsd'))
                <section class="mt-8 rounded-xl border border-gray-200 bg-white p-6"><h2 class="text-2xl font-bold">One-time Google Ads setup</h2><p class="mt-3">US${{ data_get($publicProps, 'setupFeeUsd') }} once. A paused campaign build and handover; advertising spend and ongoing management are separate.</p><a href="/google-ads-setup" class="mt-4 inline-block font-semibold underline">See the one-time setup</a></section>
            @endif
            @if(count(data_get($publicProps, 'faqs', [])) > 0)
                <section class="mt-10" aria-labelledby="marketing-questions"><h2 id="marketing-questions" class="text-2xl font-bold">Questions before you start</h2><dl class="mt-6 space-y-6">@foreach(data_get($publicProps, 'faqs', []) as $faq)<div><dt class="font-semibold">{{ $faq['question'] }}</dt><dd class="mt-2 leading-relaxed text-gray-600">{{ $faq['answer'] }}</dd></div>@endforeach</dl></section>
            @endif
            <nav aria-label="Related resources" class="mt-10 flex flex-wrap gap-5 font-semibold">@foreach($marketing['links'] ?? [] as $link)<a href="{{ $link['href'] }}" class="underline">{{ $link['label'] }}</a>@endforeach</nav>
        @elseif($publicType === 'service')
            @php($service = data_get($publicProps, 'service', []))
            @php($hero = $service['slug'] === 'google-ads-management' ? data_get($publicProps, 'publicContent.hero') : null)
            <p class="mb-4 text-sm font-semibold uppercase tracking-wider">{{ $service['eyebrow'] }}</p>
            <h1 class="text-3xl font-extrabold sm:text-4xl">{{ $hero['headline'] ?? $service['headline'] }}</h1>
            <p class="mt-5 text-lg leading-relaxed text-gray-600">{{ $hero['intro'] ?? $service['intro'] }}</p>
            @if($hero)
                <div class="mt-6 flex flex-wrap gap-4">
                    <a href="{{ $hero['primaryCta']['href'] }}" class="inline-block rounded-lg bg-gray-900 px-6 py-3 font-semibold text-white">{{ $hero['primaryCta']['label'] }}</a>
                    <a href="{{ $hero['secondaryCta']['href'] }}" class="inline-block rounded-lg border border-gray-300 bg-white px-6 py-3 font-semibold">{{ $hero['secondaryCta']['label'] }}</a>
                </div>
                <p class="mt-4 text-sm text-gray-600">{{ $hero['note'] }}</p>
            @else
                <p class="mt-5"><a href="/#build-my-ads" class="inline-block rounded-lg bg-gray-900 px-6 py-3 font-semibold text-white">Build my ads</a></p>
            @endif
            <article class="prose-article mt-8 rounded-2xl border border-gray-200 bg-white p-6 sm:p-10">{!! $service['content'] !!}</article>
            <section class="mt-10" aria-labelledby="service-questions">
                <h2 id="service-questions" class="text-2xl font-bold">Questions before you start</h2>
                <dl class="mt-6 space-y-6">
                    @foreach($service['faqs'] as $faq)
                        <div class="rounded-xl border border-gray-200 bg-white p-6"><dt class="font-semibold">{{ $faq['question'] }}</dt><dd class="mt-2 leading-relaxed text-gray-600">{{ $faq['answer'] }}</dd></div>
                    @endforeach
                </dl>
            </section>
            @if($service['slug'] !== 'google-ads-setup')
                <section class="mt-10" aria-labelledby="current-plans">
                    <h2 id="current-plans" class="text-2xl font-bold">{{ $singlePlan ? 'Google Ads management' : 'Current management plans' }}</h2>
                    <p class="mt-3 text-gray-600">Subscription prices are in USD. Advertising spend is additional.</p>
                    <div class="mt-6 grid gap-6 sm:grid-cols-2">
                        @foreach(data_get($publicProps, 'plans', []) as $plan)
                            <div class="rounded-xl border border-gray-200 bg-white p-6">
                                <h3 class="text-xl font-bold">{{ data_get($plan, 'name') }}</h3>
                                <p class="mt-3 text-xl font-semibold">@if(data_get($plan, 'price_cents') > 0) US${{ number_format(data_get($plan, 'price_cents') / 100, 0) }}/{{ data_get($plan, 'billing_interval') === 'year' ? 'year' : 'mo' }} @else Contact us @endif</p>
                                <ul class="mt-4 space-y-2">@foreach((data_get($plan, 'features') ?? []) as $feature)<li>{{ $feature }}</li>@endforeach</ul>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
            <p class="mt-10"><a href="/#build-my-ads" class="inline-block rounded-lg bg-gray-900 px-6 py-3 font-semibold text-white">Build my ads</a> <a href="/pricing" class="ml-5 font-semibold underline">{{ $singlePlan ? 'See pricing' : 'Compare pricing' }}</a></p>
        @endif
    </main>
    <footer class="border-t border-gray-200 bg-white px-6 py-8">
        <nav aria-label="More from Site to Spend" class="mx-auto flex max-w-5xl flex-wrap gap-5 text-sm font-semibold">
            <a href="/google-ads-management">Google Ads management</a>
            <a href="/ai-ads-management">AI ads management</a>
            @unless($singlePlan)<a href="/google-ads-setup">One-time Google Ads setup</a>@endunless
            <a href="/blog">Guides</a>
            <a href="/about">About</a>
        </nav>
    </footer>
</div>
