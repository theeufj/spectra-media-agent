import { Link, router } from '@inertiajs/react';
import { ArrowLeftIcon, ArrowRightIcon, ChevronDownIcon, MagnifyingGlassIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import PageTitle from '@/Components/PageTitle';
import HubIllustration from '@/Components/Learn/HubIllustration';
import ReadingList, { readingLength } from '@/Components/Learn/ReadingList';

const intros = {
    faqs: 'Quick answers about your marketing tools, account access and what agents can do.',
    'service-faqs': 'Explore what each service covers, what access your team controls and what to check before you start.',
    'how-to': 'Step-by-step instructions for connecting tools, checking results and using your agents.',
    glossary: 'Plain English definitions of the terms you’ll see in marketing reports and AI tools.',
    'use-cases': 'See how a marketing team could investigate a business question and decide what to do next.',
};

function withFilters(url, filters) {
    const params = new URLSearchParams(filters).toString();
    return params ? `${url}?${params}` : url;
}

function BrowseServices({ items }) {
    return (
        <details className="group mt-6 rounded-xl border border-stone-200 bg-white [overflow-wrap:anywhere]">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-3 rounded-xl px-5 py-4 font-semibold hover:text-brand-darker [&::-webkit-details-marker]:hidden">
                Browse FAQs by service
                <ChevronDownIcon aria-hidden="true" className="h-5 w-5 shrink-0 text-brand-darker group-open:rotate-180" />
            </summary>
            <ul className="grid gap-x-8 px-5 pb-2 sm:grid-cols-2">
                {items.map(item => (
                    <li key={item.url}>
                        <Link href={item.url} className="flex min-h-12 items-center justify-between gap-3 border-t border-stone-200 py-3 hover:underline">
                            <span className="font-semibold text-brand-darker">{item.title}</span>{' '}
                            <span className="shrink-0 text-sm text-slate-600">{readingLength(item)}</span>
                        </Link>
                    </li>
                ))}
            </ul>
        </details>
    );
}

function Pagination({ page, last, prev, next, pages = [] }) {
    if (last <= 1) return null;

    const link = 'inline-flex min-h-11 min-w-11 items-center justify-center gap-2 rounded-lg text-sm font-semibold hover:bg-brand-tint-10 hover:text-brand-darker focus-visible:outline-brand-dark focus-visible:outline-offset-2';
    const step = `${link} border border-stone-300 bg-white px-3`;
    return (
        <nav aria-label="Article pages" className="mt-8 grid grid-cols-[1fr_auto_1fr] items-center gap-2 tabular-nums lg:grid-cols-[1fr_minmax(0,42rem)_1fr]">
            {prev && <Link href={prev} rel="prev" className={`col-start-1 row-start-1 justify-self-start ${step}`}>
                <ArrowLeftIcon aria-hidden="true" className="h-4 w-4" /> <span className="sr-only min-[380px]:not-sr-only">Previous</span>
            </Link>}
            <span aria-hidden="true" className="col-start-2 row-start-1 text-sm text-slate-600 lg:hidden">Page {page} of {last}</span>
            <ol className="col-span-full row-start-2 flex flex-wrap justify-center gap-1 lg:col-span-1 lg:col-start-2 lg:row-start-1">
                {pages.map(({ number, url }) => (
                    <li key={number}>
                        {number === page ? (
                            <span aria-current="page" className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg bg-brand-dark text-sm font-semibold text-white">
                                <span className="sr-only">Page </span>{number}<span className="sr-only"> of {last}</span>
                            </span>
                        ) : (
                            <Link href={url} aria-label={`Page ${number}`} className={link}>{number}</Link>
                        )}
                    </li>
                ))}
            </ol>
            {next && <Link href={next} rel="next" className={`col-start-3 row-start-1 justify-self-end ${step}`}>
                <span className="sr-only min-[380px]:not-sr-only">Next</span> <ArrowRightIcon aria-hidden="true" className="h-4 w-4" />
            </Link>}
        </nav>
    );
}

export default function Index({ sections, topics, hubUrl, section, topic, query, items, pagination, serviceFaqs = [] }) {
    const active = sections.find(({ key }) => key === section);
    const serviceIndex = section === 'service-faqs';
    const questionTotal = serviceIndex && !query && pagination.total === items.length
        ? items.reduce((total, item) => total + item.questionCount, 0) : 0;
    const resultLabel = serviceIndex
        ? (pagination.total === 1 ? 'service category' : 'service categories')
        : (pagination.total === 1 ? 'article' : 'articles');
    const path = active?.url ?? hubUrl;
    const filters = { ...(query && { q: query }), ...(topic && { topic }) };

    function search(event) {
        event.preventDefault();
        const q = new FormData(event.currentTarget).get('q').trim();
        router.get(path, { ...(q && { q }), ...(topic && { topic }) });
    }

    function changeTopic(event) {
        const selected = event.target.value;
        router.get(path, { ...(query && { q: query }), ...(selected && { topic: selected }) });
    }

    return (
        <AgentLayout>
            <PageTitle />
            <header className="grid grid-cols-1 items-center gap-8 lg:grid-cols-[1fr_32%]">
                <div>
                    {active && <Link href={hubUrl} className="mb-3 inline-flex items-center gap-2 font-semibold text-brand-darker hover:underline">
                        <ArrowLeftIcon aria-hidden="true" className="h-4 w-4" /> Knowledge hub
                    </Link>}
                    <h1 className="text-4xl font-semibold leading-tight tracking-tight sm:text-5xl lg:text-6xl">{active?.label ?? 'Knowledge hub'}</h1>
                    <p className="mt-3 max-w-xl text-lg leading-7 text-slate-600">
                        {intros[section] ?? 'Explore how AI agents work, connect your marketing tools and make sense of your results.'}
                    </p>
                    <form role="search" action={path} onSubmit={search}
                        className="mt-6 flex max-w-2xl items-center rounded-xl border border-stone-300 bg-white p-1.5 shadow-sm focus-within:ring-2 focus-within:ring-brand-dark">
                        <MagnifyingGlassIcon aria-hidden="true" className="ml-3 h-5 w-5 shrink-0 text-slate-500" />
                        <input type="search" name="q" key={query} defaultValue={query} maxLength={100}
                            aria-label={active ? `Search ${active.label}` : 'Search the knowledge hub'}
                            placeholder={serviceIndex ? 'Search service FAQs' : 'Search articles'}
                            className="min-w-0 flex-1 border-0 bg-transparent text-base placeholder:text-slate-500 focus:ring-0" />
                        {topic && <input type="hidden" name="topic" value={topic} />}
                        <button className="min-h-11 rounded-lg bg-brand-dark px-4 font-semibold text-white hover:bg-brand-darker sm:px-6" type="submit">Search</button>
                    </form>
                </div>
                <HubIllustration />
            </header>
            <nav aria-label="Knowledge hub sections" className="mt-10 flex flex-wrap items-center gap-x-5 border-b border-stone-300 sm:gap-x-7">
                {[{ key: null, label: 'All', url: hubUrl }, ...sections].map(({ key, label, url, count }) => (
                    <Link key={key ?? 'all'} href={withFilters(url, filters)} aria-current={section === key ? 'page' : undefined}
                        className={`inline-flex min-h-12 items-center gap-1.5 border-b-[3px] py-2 text-sm font-semibold sm:text-base ${section === key
                            ? 'border-brand-primary text-brand-darker'
                            : 'border-transparent text-slate-600 hover:border-stone-400 hover:text-slate-950'}`}>
                        {label}
                        {!topic && !query && count != null && <span className="hidden text-sm font-normal tabular-nums sm:inline">{count}</span>}
                    </Link>
                ))}
            </nav>
            {serviceFaqs.length > 0 && <BrowseServices items={serviceFaqs} />}
            <section aria-labelledby="results-heading" className="[overflow-wrap:anywhere]">
                <div className="my-6 flex flex-wrap items-center justify-between gap-3">
                    <h2 id="results-heading" aria-live="polite" className="text-lg font-semibold">
                        {pagination.total} {resultLabel}{query && <> for “{query}”</>}
                        {questionTotal > 0 && <> <span className="font-normal text-slate-600">· {questionTotal} questions</span></>}
                    </h2>
                    <div className="flex max-w-full flex-wrap items-center gap-4">
                        {(topic || query) && <Link href={path} className="text-sm font-semibold text-brand-darker hover:underline">Clear filters</Link>}
                        <select value={topic ?? ''} onChange={changeTopic} aria-label="Filter by topic"
                            className="min-h-11 max-w-full rounded-lg border-stone-300 text-sm font-semibold focus:border-brand-dark focus:ring-brand-dark">
                            <option value="">All topics</option>
                            {topics.map(({ key, label, count }) => <option key={key} value={key} disabled={count === 0}>{label}{!query && count != null ? ` (${count})` : ''}</option>)}
                        </select>
                    </div>
                </div>
                {items.length ? <ReadingList items={items} topics={topics} /> : (
                    <div className="rounded-2xl border border-stone-200 bg-white px-6 py-12 text-center">
                        <h3 className="text-xl font-semibold">{serviceIndex ? 'No matching service FAQs' : 'No matching articles'}</h3>
                        <p className="my-3 text-slate-600">Try a shorter phrase or choose another topic.</p>
                        <Link href={hubUrl} className="font-semibold text-brand-darker underline underline-offset-4">Browse all articles</Link>
                    </div>
                )}
                <Pagination {...pagination} />
            </section>
        </AgentLayout>
    );
}
