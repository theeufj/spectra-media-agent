import { Link } from '@inertiajs/react';
import { ArrowLeftIcon, ArrowUpRightIcon, CheckCircleIcon, PlusIcon } from '@heroicons/react/24/outline';
import Layout, { BookLink, Container, TextLink } from '@/Components/Commercial/Layout';
import { AgentList, SymbolIcon } from '@/Components/Commercial/Catalogue';

function Answers({ service }) {
    if (!service.faqs.length) return null;

    return (
        <div className="grid gap-8 border-t border-stone-300 py-14 md:grid-cols-[1fr_2fr]">
            <h2 className="text-3xl font-bold tracking-tight">Frequently asked questions</h2>
            <div className="min-w-0 [overflow-wrap:anywhere]">
                {service.faqs.map(([question, answer], index) => (
                    <details key={index} className="group border-b border-stone-300 first:-mt-5">
                        <summary className="flex cursor-pointer list-none items-center justify-between gap-4 py-5 font-semibold hover:text-brand-darker sm:text-lg [&::-webkit-details-marker]:hidden">
                            {question} <PlusIcon aria-hidden="true" className="h-5 w-5 shrink-0 group-open:rotate-45" />
                        </summary>
                        <p className="whitespace-pre-line pb-6 leading-7 text-stone-600">{answer}</p>
                    </details>
                ))}
                <div className="mt-5"><TextLink href={service.faqUrl}>Read all {service.name} FAQs</TextLink></div>
            </div>
        </div>
    );
}

export default function Service({ services, heading, intro, service }) {
    return (
        <Layout services={services} slug={service.slug}>
            <Container className="pt-8 sm:pt-12">
                <Link className="inline-flex items-center gap-2 text-sm font-semibold text-stone-600 hover:text-brand-darker" href={route('commercial.services')}>
                    <ArrowLeftIcon aria-hidden="true" className="h-4 w-4" /> All services
                </Link>
                <div className="grid items-center gap-10 pb-16 pt-8 md:grid-cols-[1.35fr_1fr] lg:gap-20 lg:pb-20">
                    <div>
                        <p className="flex items-center gap-3 font-bold"><SymbolIcon id={service.slug} />{service.name}</p>
                        <h1 className="mt-6 text-[2.65rem] font-bold leading-[1.04] tracking-[-0.045em] sm:text-5xl lg:text-6xl">{heading}</h1>
                        <p className="mb-7 mt-5 text-lg leading-8 text-stone-600">{intro}</p>
                        <BookLink slug={service.slug} />
                    </div>
                    <div className="overflow-hidden rounded-3xl border border-stone-200 bg-white">
                        <blockquote className="bg-[#eeeafa] p-7 text-2xl font-bold leading-snug tracking-tight sm:p-9">“{service.example}”</blockquote>
                        <div className="p-7 sm:p-9">
                            <h2 className="text-xl font-bold tracking-tight">What you get</h2>
                            <ul className="mt-4 space-y-4">
                                {service.deliverables.map(item => <li key={item} className="flex gap-3 leading-6 text-stone-700">
                                    <CheckCircleIcon aria-hidden="true" className="h-6 w-6 shrink-0 text-emerald-700" />{item}
                                </li>)}
                            </ul>
                        </div>
                    </div>
                </div>
            </Container>
            <div className="border-y border-stone-200 bg-white">
                <Container className="py-14 sm:py-16">
                    <h2 className="text-3xl font-bold tracking-tight sm:text-4xl">How it works</h2>
                    <ol className="mt-9 grid gap-8 md:grid-cols-3">
                        {service.steps.map(([title, body], index) => <li key={title}>
                            <span className="inline-flex h-10 w-10 items-center justify-center rounded-full bg-[#ffdfc9] font-bold">0{index + 1}</span>
                            <h3 className="mb-2 mt-5 text-xl font-bold tracking-tight">{title}</h3>
                            <p className="leading-7 text-stone-600">{body}</p>
                        </li>)}
                    </ol>
                    <div className="mt-10 rounded-2xl bg-[#faf9f6] p-6 sm:flex sm:items-baseline sm:gap-10">
                        <h2 className="mb-2 shrink-0 text-lg font-bold sm:mb-0">What to bring</h2>
                        <p className="leading-7 text-stone-700">{service.inputs}</p>
                    </div>
                </Container>
            </div>
            <Container>
                <section className="py-14 sm:py-16">
                    <div className="mb-7 flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-3xl font-bold tracking-tight sm:text-4xl">Who does the work</h2>
                        <TextLink href={route('commercial.agents')}>Meet our agents</TextLink>
                    </div>
                    <AgentList agents={service.agents} />
                </section>
                <Answers service={service} />
                <div className="flex flex-wrap items-center justify-between gap-5 rounded-2xl bg-[#191c24] p-8 text-white sm:p-10">
                    <h2 className="text-3xl font-bold tracking-tight">Let’s talk about your business.</h2>
                    <BookLink slug={service.slug} />
                </div>
                <nav aria-label="Related services" className="py-14">
                    <h2 className="text-2xl font-bold tracking-tight">Related services</h2>
                    <div className="mt-5 grid gap-5 md:grid-cols-2">
                        {service.related.map(item => <Link key={item.slug} className="flex items-center gap-4 rounded-2xl border border-stone-200 bg-white p-5 font-bold hover:border-stone-500" href={item.url}>
                            <SymbolIcon id={item.slug} />{item.name} <ArrowUpRightIcon aria-hidden="true" className="ml-auto h-5 w-5 shrink-0" />
                        </Link>)}
                    </div>
                </nav>
            </Container>
        </Layout>
    );
}
