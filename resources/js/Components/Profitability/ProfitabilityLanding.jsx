import { useEffect, useState } from 'react';
import { ArrowDownRightIcon } from '@heroicons/react/24/outline';
import KeywordEstimates, { useKeywordEstimates } from './KeywordEstimates';
import ReportBrief from './ReportBrief';
import EstimatePanel from './EstimatePanel';
import ReportOffer from './ReportOffer';
import { toForm, useEstimate } from './estimate';

const example = { budget_cents: 100000, cpc_cents: 500, profit_cents: 35000, lead_rate_bps: 800, close_rate_bps: 2500, currency: 'AUD' };

export default function ProfitabilityLanding({ onShowSample, lookupWebsite, lookupKeywords }) {
    const [values, setValues] = useState(() => toForm(example));
    const planner = useKeywordEstimates(lookupKeywords, setValues, example);
    const { brief: confirmedBrief, busy } = planner.plan;
    const [website, setWebsite] = useState('');
    const state = useEstimate(values);

    useEffect(() => {
        const id = window.location.hash.slice(1);
        if (id) document.getElementById(id)?.scrollIntoView();
    }, []);

    return (
        <div className="min-h-screen bg-[#f8f8f5] text-[#1c2523]">
            <header className="border-b border-stone-200 bg-white">
                <div className="mx-auto flex h-16 max-w-[1160px] items-center justify-between gap-2 px-5 sm:px-8">
                    <a href="/" className="text-[23px] font-extrabold tracking-[-0.055em] text-brand-dark">sitetospend</a>
                    <nav className="hidden items-center gap-8 text-sm font-semibold text-stone-700 md:flex" aria-label="Page sections">
                        <a href="#calculator" className="hover:text-brand-dark">Calculator</a>
                        <a href="#report" className="hover:text-brand-dark">Profitability report</a>
                        <a href="#management" className="hover:text-brand-dark">Management</a>
                    </nav>
                    <span className="rounded-full bg-stone-100 px-3 py-1 text-sm font-medium text-stone-600">Free calculator</span>
                </div>
            </header>
            <main>
                <section id="calculator" aria-labelledby="main-title" className="mx-auto max-w-[1080px] px-4 pb-10 pt-8 sm:px-8 sm:pb-14 sm:pt-12">
                    <div className="mx-auto mb-7 text-center sm:mb-9">
                        <p className="text-[11px] font-bold uppercase tracking-[0.13em] text-brand-darker sm:text-xs">Free Google Ads profitability calculator</p>
                        <h1 id="main-title" className="mt-3 text-balance text-[42px] font-bold leading-[1.03] tracking-[-0.055em] sm:text-[60px] lg:text-[68px]">Will <span className="whitespace-nowrap">Google Ads</span> <span className="text-brand-dark">pay off?</span></h1>
                        <p className="mx-auto mt-4 max-w-xl text-balance text-base leading-6 text-stone-600 sm:text-lg">Start with your website. See what people search for and how much a click could cost you.</p>
                    </div>
                    <div className="mx-auto mb-6 max-w-2xl rounded-[24px] border border-stone-200 bg-white px-4 pb-4 pt-1 shadow-sm sm:px-7 sm:pb-6 sm:pt-3">
                        <ReportBrief {...{ website, setWebsite, lookupWebsite, busy }} onConfirm={planner.confirm} onEdit={planner.edit} />
                        <KeywordEstimates planner={planner} currency={values.currency} />
                    </div>
                    {confirmedBrief && !busy && <>
                        <div id="numbers" className="scroll-mt-4">
                            <EstimatePanel state={state} values={values} update={planner.update} reset={planner.reset} />
                        </div>
                        <div className="mt-6 text-center text-[15px]">
                            <a href="#report" className="inline-flex items-center gap-2 font-semibold text-brand-darker underline underline-offset-4">Preview the US$49 report <ArrowDownRightIcon className="h-4 w-4" /></a>
                        </div>
                    </>}
                </section>
                <ReportOffer {...{ state, onShowSample, confirmedBrief }} />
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
                <span>Calculator inputs stay on this device</span>
            </footer>
        </div>
    );
}
