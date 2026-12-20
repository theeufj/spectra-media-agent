import { useState } from 'react';
import { ArrowRightIcon, CheckIcon } from '@heroicons/react/24/outline';
import ProfitabilityReport from './ProfitabilityReport';

const benefits = [
    'Which searches fit your service and location, and what those clicks could cost.',
    'A review of your margins, lead targets and break-even point.',
    'A recommendation to test, make changes or hold off, with a budget and stopping rule.',
];

function FreeReport({ plan, state }) {
    const [open, setOpen] = useState(false);
    if (open) return <ProfitabilityReport plan={plan} state={state} close={() => setOpen(false)} />;

    return (
        <div className="px-4 pb-8 text-center">
            <button type="button" onClick={() => setOpen(true)} className="inline-flex min-h-12 items-center justify-center gap-3 rounded-xl bg-brand-dark px-6 py-3.5 font-bold text-white hover:bg-brand-darker">
                Get my free report <ArrowRightIcon aria-hidden className="h-5 w-5" />
            </button>
            <p className="mt-2 text-sm text-stone-600">Personalized, automated and ready to save. No signup or payment.</p>
        </div>
    );
}

export default function ReportOffer({ plan, state, onShowSample }) {
    const ready = plan.brief && !plan.busy;
    return (
        <section id="report" aria-label="Profitability report" className="scroll-mt-4">
            {ready && (state.valid
                ? <FreeReport plan={plan} state={state} />
                : <p className="px-4 pb-8 text-center"><a href="#numbers" className="font-semibold text-brand-darker underline">Check your numbers to get your free report</a></p>)}
            <div className="bg-[#faf0e6]">
                <div className="mx-auto grid max-w-[1080px] items-center gap-9 px-5 py-12 sm:px-8 sm:py-16 lg:grid-cols-[1.05fr_1fr] lg:gap-16">
                    <div>
                        <p className="flex items-center gap-2 text-xs font-bold uppercase tracking-[0.14em] text-brand-darker">
                            <span className="h-px w-7 bg-brand-dark" /> Optional human review
                        </p>
                        <h2 id="report-title" className="mt-4 text-3xl font-bold leading-[1.08] tracking-[-0.04em] sm:text-[42px]">Are those numbers realistic for your business?</h2>
                        <p className="mt-4 text-base leading-6 text-stone-700">A reviewer would check your website, offer and market against the assumptions in your automated report.</p>
                        <ul className="mt-5 space-y-3 text-[15px] text-stone-800">
                            {benefits.map(label => <li key={label} className="flex gap-3"><CheckIcon className="mt-0.5 h-5 w-5 shrink-0 text-brand-darker" strokeWidth={2.5}/>{label}</li>)}
                        </ul>
                        <p className="mt-5 font-bold">US$49 once · Checkout disabled</p>
                        {!plan.brief && <a href="#calculator" className="mt-4 inline-block font-semibold text-brand-darker underline">Enter your website for a free automated report</a>}
                    </div>
                    <SampleReport onShowSample={onShowSample} />
                </div>
            </div>
        </section>
    );
}

function SampleReport({ onShowSample }) {
    return (
        <article className="rounded-2xl border border-stone-200 bg-white p-6 shadow-[0_14px_42px_-26px_rgba(50,20,0,.32)] sm:p-8">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-stone-200 pb-4">
                <span className="text-lg font-extrabold tracking-tight text-brand-dark">sitetospend</span>
                <span className="text-xs font-semibold text-stone-500">Fictional example · AUD</span>
            </div>
            <h3 className="mt-5 text-2xl font-bold tracking-tight">Harbour Plumbing</h3>
            <p className="text-sm text-stone-600">Residential leak repairs · Sydney</p>
            <dl className="my-5 grid grid-cols-2 gap-4">
                <div><dt className="text-sm text-stone-600">Break-even click</dt><dd className="text-2xl font-semibold">$7.00</dd></div>
                <div><dt className="text-sm text-stone-600">Break-even lead</dt><dd className="text-2xl font-semibold">$87.50</dd></div>
            </dl>
            <div className="rounded-xl bg-[#edf6ef] p-4 text-sm leading-6 text-[#1a4d35]">
                <h4 className="font-bold">Start with a small test</h4>
                <p>At $350 gross profit per job, you need 3 jobs to cover $1,000 in ad spend. Track booked repairs separately from calls for advice.</p>
            </div>
            <div className="mt-5 text-sm font-bold text-brand-darker underline underline-offset-4">
                <button onClick={onShowSample}>Read the full sample report</button>
            </div>
        </article>
    );
}
