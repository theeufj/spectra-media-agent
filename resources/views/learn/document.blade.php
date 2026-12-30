<main class="mx-auto max-w-4xl space-y-6 px-6 py-12 text-slate-900">
    <nav class="flex flex-wrap gap-5 underline">
        <a href="{{ $homeUrl }}">SiteToSpend</a>
        <a href="{{ $hubUrl }}">Knowledge hub</a>
        @if(!empty($websiteServices))
            <a href="{{ route('commercial.services') }}">Services</a>
            <a href="{{ route('commercial.agents') }}">Meet our agents</a>
            <a href="{{ route('commercial.consultation') }}">Book a consultation</a>
        @endif
        @foreach($sections as $format)
            <a href="{{ $format['url'] }}">{{ $format['label'] }}</a>
        @endforeach
    </nav>
    @if(isset($article))
        <article class="space-y-6">
            <h1 class="text-4xl font-semibold">{{ $article['title'] }}</h1>
            <p>{{ $article['summary'] }}</p>
            @foreach($article['sections'] as [$heading, $body])
                <h2 id="section-{{ $loop->iteration }}" class="text-2xl font-semibold">{{ $heading }}</h2>
                <p>{{ $body }}</p>
            @endforeach
        </article>
        @if(!empty($servicePage))
            <a class="underline" href="{{ $servicePage['url'] }}">Explore {{ $servicePage['name'] }}</a>
        @endif
        @if(!empty($explore))
            <nav aria-label="More on this subject" class="space-y-2">
                <h2 class="text-xl font-semibold">More on this subject</h2>
                @foreach($explore as $link)
                    <a class="block underline" href="{{ $link['url'] }}">{{ $link['title'] }}</a>
                @endforeach
            </nav>
        @endif
        @if($related)
            <h2 class="text-xl font-semibold">Related reading</h2>
            @foreach($related as $card)
                <a class="block underline" href="{{ $card['url'] }}">{{ $card['title'] }}</a>
            @endforeach
        @endif
    @else
        <h1 class="text-4xl font-semibold">{{ \App\Models\LearnArticle::SECTIONS[$section] ?? 'Knowledge hub' }}</h1>
        <form method="get" role="search" class="flex flex-wrap gap-3">
            <input aria-label="Search articles" name="q" value="{{ $query }}" maxlength="100">
            <select aria-label="Topic" name="topic">
                <option value="">All topics</option>
                @foreach($topics as $filter)
                    <option value="{{ $filter['key'] }}" @selected($topic === $filter['key'])>{{ $filter['label'] }}</option>
                @endforeach
            </select>
            <button type="submit">Search</button>
        </form>
        @if(!empty($serviceFaqs))
            <details>
                <summary>Browse FAQs by service</summary>
                <ul>
                    @foreach($serviceFaqs as $service)
                        <li>
                            <a class="underline" href="{{ $service['url'] }}">{{ $service['title'] }}</a>
                            · {{ $service['questionCount'] }} questions
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
        @forelse($items as $card)
            <article>
                <h2 class="text-xl font-semibold"><a class="underline" href="{{ $card['url'] }}">{{ $card['title'] }}</a></h2>
                @isset($card['questionCount'])
                    <p>{{ $card['questionCount'] }} questions</p>
                @endisset
                <p>{{ $card['summary'] }}</p>
            </article>
        @empty
            <p>No results. <a class="underline" href="{{ $hubUrl }}">Clear filters</a></p>
        @endforelse
        @if($pagination['last'] > 1)
            <nav aria-label="Article pages" class="flex flex-wrap items-center gap-2">
                @if($pagination['prev'])<a rel="prev" href="{{ $pagination['prev'] }}">Previous</a>@endif
                @foreach($pagination['pages'] as $link)
                    @if($link['number'] === $pagination['page'])
                        <span aria-current="page" class="p-2 font-bold">{{ $link['number'] }}</span>
                    @else
                        <a class="p-2 underline" aria-label="Page {{ $link['number'] }}" href="{{ $link['url'] }}">{{ $link['number'] }}</a>
                    @endif
                @endforeach
                @if($pagination['next'])<a rel="next" href="{{ $pagination['next'] }}">Next</a>@endif
            </nav>
        @endif
    @endif
    <a class="block underline" href="{{ $signInUrl }}">Open your workspace</a>
</main>
