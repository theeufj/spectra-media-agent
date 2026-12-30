import { Link, usePage } from '@inertiajs/react';
import { ArrowRightIcon, ChevronRightIcon } from '@heroicons/react/24/outline';
import HubLayout from '@/Components/Learn/HubLayout';
import ReadingList, { Format, readingLength } from '@/Components/Learn/ReadingList';

function Contents({ article }) {
    return (
        <ol className="border-l border-stone-300 pl-4 text-sm leading-5 text-slate-600">
            {article.sections.map(([heading], index) => (
                <li key={index}>
                    <a href={`#section-${index + 1}`} className="block py-3 hover:text-brand-darker hover:underline lg:py-1.5">
                        {article.section === 'how-to' && `${index + 1}. `}{heading}
                    </a>
                </li>
            ))}
        </ol>
    );
}

function ArticleSections({ article }) {
    const numbered = article.section === 'how-to';
    const List = numbered ? 'ol' : 'div';
    const Item = numbered ? 'li' : 'section';

    return (
        <List className="space-y-9">
            {article.sections.map(([heading, paragraph], index) => (
                <Item key={index}>
                    <h2 id={`section-${index + 1}`} tabIndex={-1}
                        className="mb-2 flex scroll-mt-6 items-start gap-3 text-2xl font-semibold leading-snug tracking-tight">
                        {numbered && <span className="mt-0.5 flex h-8 w-8 flex-none items-center justify-center rounded-full bg-brand-tint-10 text-lg font-semibold text-brand-darker">{index + 1}</span>}
                        {heading}
                    </h2>
                    <p className="whitespace-pre-line text-lg leading-8 text-slate-700">{paragraph}</p>
                </Item>
            ))}
        </List>
    );
}

export default function Show({ websiteServices, servicePage, article, related, explore = [], sections, topics, homeUrl, hubUrl, signInUrl }) {
    const section = sections.find(({ key }) => key === article.section);
    const topic = topics.find(({ key }) => key === article.topic);
    const signedIn = !!usePage().props.auth?.user;
    const showContents = article.sections.length > 2;
    const browseServices = article.section === 'service-faqs' && topic?.count === 1;

    return (
        <HubLayout services={websiteServices}>
            <nav aria-label="Breadcrumb" className="mb-9 flex flex-wrap items-center gap-2 text-sm font-semibold text-slate-600">
                <Link href={homeUrl} className="hover:underline">Home</Link>
                <ChevronRightIcon aria-hidden="true" className="h-3.5 w-3.5" />
                <Link href={hubUrl} className="hover:underline">Knowledge hub</Link>
                <ChevronRightIcon aria-hidden="true" className="h-3.5 w-3.5" />
                <Link href={section.url} className="hover:underline">{section.label}</Link>
            </nav>
            <div className="grid grid-cols-1 items-start gap-10 [overflow-wrap:anywhere] lg:grid-cols-[minmax(0,1fr)_17rem] lg:gap-20">
                <article>
                    <header className="mb-8 border-b border-stone-200 pb-8">
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm text-slate-600">
                            <Format section={article.section} />
                            <span aria-hidden="true">/</span>
                            {readingLength(article)}
                            {article.updated && <>
                                <span aria-hidden="true">/</span>
                                <time dateTime={article.updated}>Updated {new Date(article.updated).toLocaleDateString('en-AU', { timeZone: 'UTC', dateStyle: 'medium' })}</time>
                            </>}
                        </div>
                        <h1 className="mb-5 mt-4 text-4xl font-semibold leading-tight tracking-tight sm:text-5xl sm:leading-[1.12]">{article.title}</h1>
                        <p className="text-xl leading-8 text-slate-700">{article.summary}</p>
                        {article.section === 'service-faqs' && showContents && <details className="mt-4 lg:hidden">
                            <summary className="cursor-pointer py-3 font-semibold text-brand-darker">Jump to a question</summary>
                            <Contents article={article} />
                        </details>}
                    </header>
                    <ArticleSections article={article} />
                    {topic && <Link href={browseServices ? section.url : `${hubUrl}?topic=${encodeURIComponent(topic.key)}`}
                        className="mt-10 inline-flex items-center gap-2 font-semibold text-brand-darker hover:underline">
                        {browseServices ? 'Browse all service FAQs' : `More on ${topic.label}`} <ArrowRightIcon aria-hidden="true" className="h-4 w-4" />
                    </Link>}
                </article>
                <aside className="space-y-8">
                    {showContents && <nav aria-label="On this page" className="hidden lg:block">
                        <h2 className="mb-3 text-sm font-semibold">On this page</h2>
                        <Contents article={article} />
                    </nav>}
                    {explore.length > 0 && <nav aria-labelledby="more-on-subject">
                        <h2 id="more-on-subject" className="mb-2 text-sm font-semibold">More on this subject</h2>
                        <ul className="divide-y divide-stone-200 border-y border-stone-200">
                            {explore.map(link => <li key={link.url}>
                                <Link href={link.url} className="flex items-center justify-between gap-3 py-3 text-sm font-medium leading-5 text-brand-darker hover:underline focus-visible:outline-brand-dark">
                                    {link.title}<ArrowRightIcon aria-hidden="true" className="h-4 w-4 shrink-0" />
                                </Link>
                            </li>)}
                        </ul>
                    </nav>}
                    {servicePage && <Link href={servicePage.url} className="flex items-center justify-between gap-3 rounded-2xl bg-[#eeeafa] p-5 font-bold hover:underline">
                        Explore {servicePage.name} <ArrowRightIcon aria-hidden="true" className="h-5 w-5 shrink-0" />
                    </Link>}
                    <div className="rounded-2xl border border-stone-200 bg-white p-6 shadow-sm">
                        <h2 className="text-lg font-semibold tracking-tight">{signedIn ? 'Your agent workspace' : 'Have an invitation?'}</h2>
                        <p className="mb-4 mt-2 text-sm leading-6 text-slate-600">
                            {signedIn ? 'Check your agents’ findings and decide which steps to take next.' : 'Open the link in your invitation to get started. If you’ve already joined, sign in to see your agents.'}
                        </p>
                        <Link href={signInUrl} className="inline-flex items-center gap-2 rounded-lg bg-brand-dark px-4 py-3 text-sm font-semibold text-white hover:bg-brand-darker">
                            {signedIn ? 'Open workspace' : 'Sign in to SiteToSpend'} <ArrowRightIcon aria-hidden="true" className="h-4 w-4" />
                        </Link>
                    </div>
                </aside>
            </div>
            {related.length > 0 && <section aria-labelledby="related-reading" className="mt-14 border-t border-stone-200 pt-9 [overflow-wrap:anywhere]">
                <h2 id="related-reading" className="mb-6 text-2xl font-semibold tracking-tight">Related reading</h2>
                <ReadingList items={related} topics={topics} />
            </section>}
        </HubLayout>
    );
}
