import { useState } from 'react';
import { ArrowDownIcon, ChartBarIcon, MagnifyingGlassIcon } from '@heroicons/react/24/outline';

function SearchAd() {
    return (
        <div className="space-y-4">
            <div className="flex items-center gap-3 rounded-full border border-gray-200 px-4 py-3 text-[15px] text-gray-900 shadow-sm">
                <MagnifyingGlassIcon className="h-5 w-5 shrink-0 text-gray-500" aria-hidden="true" />
                leaking pipe repair near me
            </div>
            <div className="pt-1">
                <p className="text-sm font-semibold text-gray-900">Sponsored</p>
                <div className="mt-3 flex items-center gap-3">
                    <svg viewBox="0 0 40 40" aria-hidden="true" className="h-10 w-10 shrink-0">
                        <circle cx="20" cy="20" r="20" fill="#e0f2fe" />
                        <path d="M20 6C18 11 10 17 10 23a10 10 0 0 0 20 0C30 17 22 11 20 6Z" fill="#0369a1" />
                        <path d="M10 24q5-4 10-1t10-1a10 10 0 0 1-20 2Z" fill="#38bdf8" />
                        <path d="M14 23q0 3 3 5" fill="none" stroke="white" strokeLinecap="round" strokeWidth="2" />
                    </svg>
                    <div>
                        <p className="font-medium text-gray-900">Harbour Plumbing</p>
                        <p className="text-sm text-gray-600">harbourplumbing.example</p>
                    </div>
                </div>
                <p className="mt-3 text-xl font-medium leading-tight text-blue-800 sm:text-[22px]">Leaking Pipe Repairs | Local Plumbers</p>
                <p className="mt-2 text-[15px] leading-relaxed text-gray-700">
                    Damp walls or a dripping pipe? We find and fix leaks in homes across Sydney. Request a quote online.
                </p>
            </div>
        </div>
    );
}

function SearchTerms() {
    return (
        <div>
            <p className="text-lg font-bold text-gray-900">Which searches fit the job?</p>
            <p className="mt-1 text-[15px] text-gray-600">Harbour Plumbing repairs leaks in Sydney homes.</p>
            <dl className="mt-4 divide-y divide-gray-100 border-y border-gray-100 text-[15px]">
                {['leaking pipe repair near me', 'fix water leak sydney'].map(term => (
                    <div key={term} className="flex items-center justify-between gap-3 py-3">
                        <dt>{term}</dt>
                        <dd className="font-semibold text-emerald-800">Relevant</dd>
                    </div>
                ))}
                <div className="flex items-center justify-between gap-3 py-3">
                    <dt>plumbing courses</dt>
                    <dd className="font-semibold text-brand-darker">Excluded</dd>
                </div>
            </dl>
            <p className="mt-4 text-sm text-gray-600">Excluding training searches helps keep the budget for repair enquiries.</p>
        </div>
    );
}

export default function SampleSearchAd() {
    const [view, setView] = useState('Ad preview');

    return (
        <div className="relative isolate mx-auto w-full max-w-lg lg:mr-0">
            <div aria-hidden="true" className="pointer-events-none absolute -inset-x-24 -inset-y-8 -z-10 rounded-full opacity-30 lg:-inset-y-24"
                style={{
                    background: 'repeating-radial-gradient(ellipse closest-side, transparent 0 14px, var(--color-brand-primary) 15px, transparent 16px)',
                    maskImage: 'radial-gradient(ellipse closest-side, black 55%, transparent 100%)',
                }} />
            <figure className="overflow-hidden rounded-2xl border border-gray-900/10 bg-white text-gray-900 shadow-[0_24px_60px_-18px_rgba(82,42,20,0.2),0_3px_10px_rgba(17,24,39,0.04)]">
                <figcaption className="flex flex-wrap items-center justify-between gap-x-2 border-b border-gray-200 bg-gray-50 px-3 sm:px-7">
                    <div role="group" aria-label="Example campaign views" className="flex gap-4 sm:gap-6">
                        {['Ad preview', 'Search terms'].map(label => (
                            <button key={label} type="button" aria-pressed={view === label} onClick={() => setView(label)}
                                className={`border-b-2 py-4 text-sm font-semibold focus-visible:outline-brand-dark ${view === label ? 'border-brand-primary text-gray-900' : 'border-transparent text-gray-600 hover:text-brand-dark'}`}>
                                {label}
                            </button>
                        ))}
                    </div>
                    <span className="text-xs font-semibold uppercase tracking-wider text-gray-600">Example</span>
                </figcaption>
                <div className="p-5 sm:min-h-[328px] sm:p-7" aria-live="polite">
                    {view === 'Ad preview' ? <SearchAd /> : <SearchTerms />}
                </div>
                <a href="#sample-report" className="group flex items-center gap-3 border-t border-gray-100 px-5 py-4 font-semibold text-brand-darker hover:bg-brand-tint-10 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-dark sm:px-7">
                    <ChartBarIcon className="h-5 w-5" aria-hidden="true" />
                    See an example report
                    <ArrowDownIcon className="ml-auto h-4 w-4 motion-safe:transition-transform motion-safe:group-hover:translate-y-0.5" aria-hidden="true" />
                </a>
            </figure>
        </div>
    );
}
