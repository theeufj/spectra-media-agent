import { useRef, useState } from 'react';
import { ArrowRightIcon, CheckIcon, LockClosedIcon } from '@heroicons/react/24/outline';
import { BriefSummary } from './ReportBrief';
import { formatMoney } from './estimate';

const benefits = [
    'Which searches fit your service and location, and what those clicks could cost.',
    'A review of your margins, lead targets and break-even point.',
    'A recommendation to test, make changes or hold off, with a budget and stopping rule.',
];

function ReportSummary({ confirmedBrief, state, close }) {
    const { currency, budget_cents: budget, cpc_cents: cost } = state.inputs;
    return (
        <div tabIndex={-1} className="rounded-2xl border border-stone-200 bg-white p-5 outline-none">
            <button type="button" onClick={close} className="mb-2 text-sm font-semibold text-brand-darker underline">Back to sample</button>
            <h3 className="text-lg font-bold">What should we review?</h3>
            {confirmedBrief ? <>
                <BriefSummary {...confirmedBrief} />
                {budget && <p className="mt-3 text-sm font-semibold">
                    {currency} {formatMoney(currency, budget)}/month{cost ? ' at ' + formatMoney(currency, cost, true) + ' per click' : ''}
                </p>}
                <a href="#calculator" className="mt-2 inline-block py-2 text-sm font-semibold text-brand-darker underline underline-offset-2">Edit details</a>
                <button type="button" id="report-checkout" disabled className="mt-5 flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-stone-600 px-2 py-3 font-bold text-white">
                    <LockClosedIcon className="h-4 w-4" /> Checkout disabled · US$49
                </button>
            </> : <>
                <p className="mt-2 text-sm text-stone-600">Start with your website so you can choose an offer and target location for your report.</p>
                <a href="#calculator" className="mt-3 inline-block py-2 font-semibold text-brand-darker underline underline-offset-2">Enter your website</a>
            </>}
            <p className="mt-2 text-sm text-stone-600">This is a preview. No order will be placed.</p>
        </div>
    );
}

export default function ReportOffer(props) {
    const [open, setOpen] = useState(false);
    const form = useRef(null);
    function showForm() {
        setOpen(true);
        requestAnimationFrame(() => {
            form.current?.querySelector('input, [tabindex="-1"]')?.focus({ preventScroll: true });
            form.current?.scrollIntoView({ block: 'nearest' });
        });
    }
    return (
        <section id="report" aria-labelledby="report-title" className="scroll-mt-2 bg-[#faf0e6]">
            <div className="mx-auto grid max-w-[1080px] items-center gap-9 px-5 py-12 sm:px-8 sm:py-16 lg:grid-cols-[1.05fr_1fr] lg:gap-16">
                <div>
                    <p className="flex items-center gap-2 text-xs font-bold uppercase tracking-[0.14em] text-brand-darker">
                        <span className="h-px w-7 bg-brand-dark" /> Human-reviewed report
                    </p>
                    <h2 id="report-title" className="mt-4 text-3xl font-bold leading-[1.08] tracking-[-0.04em] sm:text-[42px]">Are those numbers realistic for your business?</h2>
                    <p className="mt-4 text-base leading-6 text-stone-700">See how a human review would check your website, offer and target area against your estimates.</p>
                    <ul className="mt-5 space-y-3 text-[15px] text-stone-800">
                        {benefits.map(label => <li key={label} className="flex gap-3"><CheckIcon className="mt-0.5 h-5 w-5 shrink-0 text-brand-darker" strokeWidth={2.5}/>{label}</li>)}
                    </ul>
                    {!open && <button onClick={showForm} className="mt-7 inline-flex items-center gap-4 rounded-xl bg-brand-dark px-5 py-3.5 font-bold text-white hover:bg-brand-darker">Preview report · US$49 <ArrowRightIcon className="h-5 w-5" /></button>}
                    <p className="mt-3 text-sm text-stone-600">One-time report. This preview won’t charge you or launch ads.</p>
                </div>
                <div ref={form} className="min-w-0 scroll-mt-6">
                    {open && <ReportSummary {...props} close={() => setOpen(false)} />}
                    {!open && <SampleReport onShowSample={props.onShowSample} />}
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
