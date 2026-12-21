import { useEffect, useRef, useState } from 'react';
import { ArrowRightIcon, CheckIcon } from '@heroicons/react/24/outline';
import ProfitabilityReport from './ProfitabilityReport';

const benefits = [
    'Should you spend on Google Search? See the numbers behind the decision.',
    'Which keywords to test, which to exclude and how much to pay.',
    'Potential competitors and examples of their Google ads where we can verify them.',
    'Three Google search ads you can copy and adapt.',
    'A rewritten headline, supporting copy and next step for your page.',
    'A 30-day plan with spending limits and clear reasons to stop.',
    'An optional independent AI review, a printable agency brief and a file for Claude or Codex.',
];

// The brief is fixed while this form is mounted. Keep completed research
// and pasted ads when the owner goes back to adjust the numbers.
function FreeReport({ plan, state, lookupCompetitors, requestReview }) {
    const [open, setOpen] = useState(false);
    const [ads, setAds] = useState(['', '']);
    const [research, setResearch] = useState();
    const cancel = useRef(null);
    useEffect(() => () => cancel.current?.(), []);

    function stop(status) {
        cancel.current?.();
        cancel.current = null;
        setResearch(status ? { status } : undefined);
    }

    function close() {
        if (cancel.current) stop();
        setOpen(false);
    }

    useEffect(() => {
        if (!state.valid) close();
    }, [state.valid]);

    async function researchCompetitors() {
        if (!lookupCompetitors || cancel.current) return;
        const controller = new AbortController();
        const timer = setTimeout(() => stop('unavailable'), 45000);
        cancel.current = () => {
            clearTimeout(timer);
            controller.abort();
        };
        setResearch({ status: 'loading' });
        try {
            const data = await lookupCompetitors(plan.brief, controller.signal);
            if (controller.signal.aborted) return;
            if (Array.isArray(data?.competitors)) setResearch({ status: 'ready', data });
            else setResearch({ status: ['location', 'limited'].includes(data?.reason) ? data.reason : 'unavailable' });
        } catch (error) {
            if (!controller.signal.aborted) {
                setResearch({ status: error.status === 429 ? 'limited' : 'unavailable', expired: error.status === 403 });
            }
        } finally {
            clearTimeout(timer);
            if (!controller.signal.aborted) cancel.current = null;
        }
    }

    function requestReport() {
        if (!research) researchCompetitors();
        setOpen(true);
    }

    if (!state.valid) return <p className="px-4 pb-8 text-center">
        <a href="#numbers" className="font-semibold text-brand-darker underline">Check your numbers to get your free report</a>
    </p>;
    if (open) return <ProfitabilityReport {...{ plan, state, close, ads, setAds, research, requestReview }}
        retry={researchCompetitors} skip={() => stop('skipped')} />;

    return (
        <div className="px-4 pb-8 text-center">
            <p className="mx-auto mb-4 max-w-lg text-base font-semibold">See your keywords, competitor analysis, three ads, page rewrite and 30-day plan.</p>
            {lookupCompetitors && <p id="report-research-notice" className="mx-auto mb-4 max-w-lg text-sm text-stone-600">
                Requesting the report uses your public domain, offer and location for AI suggestions. Site to Spend checks public websites and Google ad records. Your financial inputs stay on this device unless you run the separate AI review.
            </p>}
            <button id="report-generate" type="button" aria-describedby={lookupCompetitors ? 'report-research-notice' : undefined} onClick={requestReport} className="inline-flex min-h-12 items-center justify-center gap-3 rounded-xl bg-brand-dark px-6 py-3.5 font-bold text-white hover:bg-brand-darker">
                Get my free report <ArrowRightIcon aria-hidden className="h-5 w-5" />
            </button>
            <p className="mt-2 text-sm text-stone-600">US$49 report · Free during review. No signup or payment.</p>
        </div>
    );
}

export default function ReportOffer({ plan, state, onShowSample, lookupCompetitors, requestReview }) {
    const ready = plan.brief && !plan.busy;
    return (
        <section id="report" aria-label="Profitability report" className="scroll-mt-4">
            {ready && <FreeReport key={JSON.stringify(plan.brief)} {...{ plan, state, lookupCompetitors, requestReview }} />}
            <div className="bg-[#faf0e6]">
                <div className="mx-auto grid max-w-[1080px] items-center gap-9 px-5 py-12 sm:px-8 sm:py-16 lg:grid-cols-[1.05fr_1fr] lg:gap-16">
                    <div>
                        <p className="flex items-center gap-2 text-xs font-bold uppercase tracking-[0.14em] text-brand-darker">
                            <span className="h-px w-7 bg-brand-dark" /> Google Ads plan · US$49
                        </p>
                        <h2 id="report-title" className="mt-4 text-3xl font-bold leading-[1.08] tracking-[-0.04em] sm:text-[42px]">What should you do with your ad budget?</h2>
                        <p className="mt-4 text-base leading-6 text-stone-700">Get a plan for your offer and market, even if the best move is to spend nothing.</p>
                        <ul className="mt-5 space-y-3 text-[15px] text-stone-800">
                            {benefits.map(label => <li key={label} className="flex gap-3"><CheckIcon className="mt-0.5 h-5 w-5 shrink-0 text-brand-darker" strokeWidth={2.5}/>{label}</li>)}
                        </ul>
                        <p className="mt-5 font-bold">Free during review · No payment required</p>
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
                <button onClick={onShowSample}>View a sample of the numbers</button>
            </div>
        </article>
    );
}
