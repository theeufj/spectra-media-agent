<div class="mx-auto max-w-4xl space-y-10 px-6 py-10 leading-7 text-slate-900">
    <nav aria-label="Main navigation" class="flex flex-wrap gap-x-5 gap-y-2 underline">
        <a href="{{ route('landing') }}" class="font-bold">SiteToSpend</a>
        <a href="{{ route('commercial.services') }}">Services</a>
        <a href="{{ route('commercial.agents') }}">Meet our agents</a>
        <a href="{{ route('learn.index') }}">Knowledge hub</a>
        <a href="{{ route('commercial.consultation', isset($service) ? ['service' => $service['slug']] : []) }}">Book a consultation</a>
        @if(!empty($auth['user']))
            <a href="{{ route('dashboard') }}">Client workspace</a>
        @else
            <a href="{{ route('login') }}">Sign in</a>
        @endif
    </nav>
    <main class="space-y-8">
        <header class="space-y-4">
            <h1 class="text-4xl font-semibold tracking-tight">{{ $heading }}</h1>
            <p class="text-lg leading-8">{{ $intro }}</p>
        </header>
        @if(in_array($page['component'], ['Agents/Discover', 'Commercial/Services'], true))
            <section class="space-y-4">
                <h2 class="text-2xl font-semibold">Our services</h2>
                @foreach($services as $card)
                    <div>
                        <h3 class="text-lg font-semibold"><a class="underline" href="{{ $card['url'] }}">{{ $card['name'] }}</a></h3>
                        <p>{{ $card['summary'] }}</p>
                    </div>
                @endforeach
            </section>
        @endif
        @if($page['component'] === 'Agents/Discover')
            <section class="space-y-3">
                <h2 class="text-2xl font-semibold">Optional Google connections</h2>
                <p>Client workspaces are invitation only. Signing in with Google only confirms your identity.
                    You choose which reports to share and which agents can read them. Access is read-only and you can remove it at any time.</p>
                <ul class="list-disc space-y-1 pl-6">
                    <li>Google Analytics shows traffic and key events for one GA4 property.</li>
                    <li>Google Search Console shows clicks, impressions and search position for one site.</li>
                    <li>Google Tag Manager lets agents check published tags and triggers in one container.</li>
                </ul>
            </section>
        @elseif($page['component'] === 'Commercial/Consultation')
            <section class="space-y-3">
                <h2 class="text-2xl font-semibold">Request a time by email</h2>
                <p>Email <a class="underline" href="mailto:support@sitetospend.com">support@sitetospend.com</a>
                    with your name, business, what you want to improve and a few times that suit you, including your time zone.
                    We’ll reply to arrange the consultation.</p>
                <p>Please leave out passwords and customer records. A consultation request does not create a client account.</p>
            </section>
        @elseif($page['component'] === 'Commercial/Service')
            <section class="space-y-3">
                <h2 class="text-2xl font-semibold">An example question</h2>
                <p>{{ $service['example'] }}</p>
                <h2 class="text-2xl font-semibold">How it works</h2>
                <ol class="list-decimal space-y-3 pl-6">
                    @foreach($service['steps'] as [$step, $detail])
                        <li><h3 class="font-semibold">{{ $step }}</h3><p>{{ $detail }}</p></li>
                    @endforeach
                </ol>
                <h2 class="text-2xl font-semibold">What you get</h2>
                <ul class="list-disc pl-6">
                    @foreach($service['deliverables'] as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ul>
                <h2 class="text-2xl font-semibold">What to bring</h2>
                <p>{{ $service['inputs'] }}</p>
            </section>
            @if($service['faqs'])
                <section class="space-y-3">
                    <h2 class="text-2xl font-semibold">Frequently asked questions</h2>
                    @foreach($service['faqs'] as [$question, $answer])
                        <details>
                            <summary class="cursor-pointer font-semibold">{{ $question }}</summary>
                            <p>{{ $answer }}</p>
                        </details>
                    @endforeach
                    @if($service['faqUrl'])
                        <a class="block underline" href="{{ $service['faqUrl'] }}">Read all {{ $service['name'] }} FAQs</a>
                    @endif
                </section>
            @endif
            <nav aria-label="Related services" class="space-y-2">
                <h2 class="text-2xl font-semibold">Related services</h2>
                @foreach($service['related'] as $card)
                    <a class="block underline" href="{{ $card['url'] }}">{{ $card['name'] }}</a>
                @endforeach
            </nav>
        @endif
        @if(in_array($page['component'], ['Commercial/Agents', 'Commercial/Service'], true))
            <section class="space-y-4">
                <h2 class="text-2xl font-semibold">Who does the work</h2>
                @foreach($service['agents'] ?? $agents as $agent)
                    <div>
                        <h3 class="text-lg font-semibold">{{ $agent['name'] }}</h3>
                        <p>{{ $agent['description'] }}</p>
                    </div>
                @endforeach
            </section>
        @endif
    </main>
    <footer class="flex flex-wrap gap-5 underline">
        <a href="{{ route('privacy') }}">Privacy policy</a>
        <a href="{{ route('terms') }}">Terms of service</a>
    </footer>
</div>
