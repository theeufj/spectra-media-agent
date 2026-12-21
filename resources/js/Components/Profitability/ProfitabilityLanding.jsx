import { useEffect, useState } from 'react';
import KeywordEstimates, { comparisonGroup, useKeywordEstimates } from './KeywordEstimates';
import ReportBrief from './ReportBrief';
import EstimatePanel from './EstimatePanel';
import ReportOffer from './ReportOffer';
import { toForm, useEstimate } from './estimate';
import { BuildingOfficeIcon, CalculatorIcon, CpuChipIcon, CheckIcon } from '@heroicons/react/24/outline';
import AccountReview from './AccountReview';

const paths = [
    ['plan', 'I’m considering Google Ads', 'Check demand and break-even costs', CalculatorIcon],
    ['agency', 'I have an agency', 'Check fees and customer results', BuildingOfficeIcon],
    ['agent', 'I use an AI agent', 'Check decisions and spend limits', CpuChipIcon],
];

const example = { budget_cents: 100000, cpc_cents: 500, profit_cents: 35000, lead_rate_bps: 800, close_rate_bps: 2500, currency: 'AUD' };

function PlanningReview({ onShowSample, lookupWebsite, lookupKeywords, lookupCompetitors, requestReview }) {
    const [values, setValues] = useState(() => toForm(example));
    const planner = useKeywordEstimates(lookupKeywords, setValues, example);
    const { brief: confirmedBrief, busy } = planner.plan;
    const [website, setWebsite] = useState('');
    const state = useEstimate(values);

    return <>
        <section id="calculator" aria-label="Plan a Google Ads test" className="mx-auto max-w-[1080px] px-4 pb-6 sm:px-8">
            <div className="mx-auto mb-6 max-w-2xl rounded-[24px] border border-stone-200 bg-white px-4 pb-4 pt-1 shadow-sm sm:px-7 sm:pb-6 sm:pt-3">
                <ReportBrief {...{ website, setWebsite, lookupWebsite, busy }} onConfirm={planner.confirm} onEdit={planner.edit} />
                <KeywordEstimates planner={planner} currency={values.currency} />
            </div>
            {confirmedBrief && !busy && <>
                <div id="numbers" className="scroll-mt-4">
                    <EstimatePanel comparison={comparisonGroup(planner.plan)} state={state} values={values} update={planner.update} reset={planner.reset} />
                </div>
            </>}
        </section>
        <ReportOffer state={state} plan={planner.plan} onShowSample={onShowSample} lookupCompetitors={lookupCompetitors} requestReview={requestReview} />
    </>;
}

export default function ProfitabilityLanding(props) {
    const [mode, setMode] = useState(() => {
        const path = new URLSearchParams(window.location.search).get('review');
        return paths.some(([id]) => id === path) ? path : 'plan';
    });
    useEffect(() => {
        const id = window.location.hash.slice(1);
        if (id) document.getElementById(id)?.scrollIntoView();
    }, []);

    function choose(id) {
        if (id === mode) return;
        setMode(id);
        const url = new URL(window.location.href);
        url.hash = '';
        if (id === 'plan') url.searchParams.delete('review');
        else url.searchParams.set('review', id);
        window.history.replaceState(window.history.state, '', url);
    }

    return (
        <div className="min-h-screen bg-[#f8f8f5] text-[#1c2523]">
            <header className="border-b border-stone-200 bg-white">
                <div className="mx-auto flex h-16 max-w-[1160px] items-center justify-between gap-2 px-5 sm:px-8">
                    <a href="/" className="text-[23px] font-extrabold tracking-[-0.055em] text-brand-dark">sitetospend</a>
                    <nav className="hidden items-center gap-8 text-sm font-semibold text-stone-700 md:flex" aria-label="Page sections">
                        <a href="#review-options" className="hover:text-brand-dark">Choose a review</a>
                        <a href="#report" className="hover:text-brand-dark">{mode === 'plan' ? 'Profitability report' : 'Campaign review'}</a>
                        <a href="#management" className="hover:text-brand-dark">Management</a>
                    </nav>
                    <span className="rounded-full bg-[#edf6ef] px-3 py-1 text-sm font-semibold text-[#1a4d35]">Free during review</span>
                </div>
            </header>
            <main>
                <section id="review-options" aria-labelledby="main-title" className="opinion-hero">
                    <h1 id="main-title">Get a second opinion <br className="hidden sm:block" />on <span className="text-brand-dark whitespace-nowrap">Google Ads.</span></h1>
                    <p>See what you can afford to spend and what to ask whoever runs your ads. Get a report, then run an independent AI review to see what to check before spending more.</p>
                    <div className="opinion-choices" role="group" aria-label="Which review would you like?">
                        {paths.map(([id, title, detail, Icon]) => <button type="button" key={id} id={'choose-' + id}
                            aria-pressed={mode === id} onClick={() => choose(id)}>
                            <Icon aria-hidden="true" />
                            <span><strong>{title}</strong><small>{detail}</small></span>
                            <span className="opinion-tick">{mode === id && <CheckIcon aria-hidden="true" />}</span>
                        </button>)}
                    </div>
                </section>
                {mode === 'plan' ? <PlanningReview {...props} /> : <AccountReview mode={mode} key={mode} requestReview={props.requestReview} />}
                <section id="management" className="bg-white">
                    <div className="mx-auto flex max-w-[1080px] flex-wrap items-center justify-between gap-6 px-5 py-12 sm:px-8">
                        <div className="max-w-xl">
                            <h2 className="text-2xl font-bold tracking-tight">Prefer us to manage Google Ads?</h2>
                            <p className="mt-2 leading-6 text-stone-600">We can prepare your campaign, monitor spend and review results. Management is optional. You approve the campaign and budget before launch.</p>
                        </div>
                        <div>
                            <p className="text-xl font-bold">US$99/month</p>
                            <p className="mt-1 text-sm text-stone-600">Ad spend is separate.</p>
                        </div>
                    </div>
                </section>
            </main>
            <footer className="mx-auto flex max-w-[1080px] flex-wrap justify-between gap-3 px-5 py-6 text-sm text-stone-600 sm:px-8">
                <span>Site to Spend · support@sitetospend.com</span>
                <span>Your figures stay on this device unless you run the AI review</span>
            </footer>
        </div>
    );
}
