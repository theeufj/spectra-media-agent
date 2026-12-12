import React from 'react';
import { Link } from '@inertiajs/react';
import { ChevronDownIcon } from '@heroicons/react/24/outline';
import { CTA_PRIMARY, CTA_SIZE_COMPACT } from '@/Components/Marketing/Hero';
import PreviewFollowUp from '@/Components/Marketing/PreviewFollowUp';

const num = value => value == null ? '—' : Number(value).toLocaleString();
const money = value => value == null ? '—' : '$' + Number(value).toLocaleString(undefined, {
    minimumFractionDigits: 2, maximumFractionDigits: 2,
});

function BrandDetails({ visuals }) {
    const colors = visuals?.colors ?? [];
    const fonts = visuals?.fonts ?? [];
    if (!colors.length && !fonts.length && !visuals?.style_description) return null;

    return (
        <details className="group border-t border-gray-200">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 font-semibold text-gray-900 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-dark sm:px-7 [&::-webkit-details-marker]:hidden">
                Brand details from your website
                <ChevronDownIcon className="h-5 w-5 shrink-0 text-brand-dark group-open:rotate-180" aria-hidden="true" />
            </summary>
            <dl className="space-y-4 px-5 pb-6 text-sm text-gray-700 sm:px-7">
                {colors.length > 0 && (
                    <div>
                        <dt className="font-semibold text-gray-900">Colours</dt>
                        <dd className="mt-2 flex flex-wrap gap-4">
                            {colors.map((color, index) => (
                                <span key={index} className="flex items-center gap-2 uppercase">
                                    <span aria-hidden="true" className="h-6 w-6 rounded-full border border-gray-200" style={{ backgroundColor: color }} />
                                    {color}
                                </span>
                            ))}
                        </dd>
                    </div>
                )}
                {fonts.length > 0 && (
                    <div>
                        <dt className="font-semibold text-gray-900">Typefaces</dt>
                        <dd>{fonts.join(', ')}</dd>
                    </div>
                )}
                {visuals.style_description && (
                    <div>
                        <dt className="font-semibold text-gray-900">Visual style</dt>
                        <dd>{visuals.style_description}</dd>
                    </div>
                )}
            </dl>
        </details>
    );
}

function SearchForecast({ forecast }) {
    return (
        <div className="border-t border-gray-200 p-5 sm:p-7">
            <h2 className="text-xl font-bold text-gray-900">Search forecast</h2>
            <p className="mt-1 text-sm leading-relaxed text-gray-600">
                Google Keyword Planner estimates for {forecast.days} days with a maximum bid of {money(forecast.max_cpc)} per click.
                {forecast.budget_capped && <> We scaled clicks and impressions to a monthly ad budget of {money(forecast.budget)}.</>}
            </p>

            <dl className="mt-4 grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-gray-200 bg-gray-200 sm:grid-cols-4">
                {[
                    ['Clicks', num(forecast.clicks)],
                    ['Conversions', num(forecast.conversions)],
                    ['Ad spend', money(forecast.cost)],
                    ['Impressions', num(forecast.impressions)],
                ].map(([label, value]) => (
                    <div key={label} className="bg-gray-50 p-3 sm:p-4">
                        <dt className="text-sm text-gray-600">{label}</dt>
                        <dd className="text-xl font-bold tabular-nums text-gray-900 sm:text-2xl">{value}</dd>
                    </div>
                ))}
            </dl>
            <p className="mt-3 text-sm leading-relaxed text-gray-600">
                We assume {(forecast.conversion_rate * 100).toFixed(1)}% of clicks lead to a conversion. Your actual rate depends on your offer and landing page.
            </p>

            <div className="mt-4 overflow-x-auto">
                <table className="w-full text-sm" aria-label="Forecast keywords">
                    <thead>
                        <tr className="border-b border-gray-200 text-left text-gray-600">
                            <th scope="col" className="py-2 pr-2 font-semibold">Keyword</th>
                            <th scope="col" className="py-2 pr-2 text-right font-semibold">Monthly searches</th>
                            <th scope="col" className="py-2 text-right font-semibold">Top-of-page bid</th>
                        </tr>
                    </thead>
                    <tbody>
                        {forecast.keywords.map(k => (
                            <tr key={k.keyword} className="border-b border-gray-100 last:border-0">
                                <td className="py-2 pr-2 text-gray-800">{k.keyword}</td>
                                <td className="py-2 pr-2 text-right tabular-nums text-gray-600">{num(k.monthly_searches)}</td>
                                <td className="py-2 text-right tabular-nums text-gray-600">{money(k.cpc)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

function copyLines(lines) {
    return Array.isArray(lines) ? lines.filter(line => typeof line === 'string' && line.trim()) : [];
}

export function hasUsableAd(copy) {
    return copyLines(copy?.headlines).length > 0 && copyLines(copy?.descriptions).length > 0;
}

export default function DemoResultsPanel({ result, onSaveClick, onRestart }) {
    if (!result) return null;

    const { url, ad_copy, visuals, forecast, notes = [], preview_token: previewToken } = result;

    const headlines = copyLines(ad_copy?.headlines);
    const descriptions = copyLines(ad_copy?.descriptions);
    const hasDraft = headlines.length > 0 && descriptions.length > 0;
    const canSave = hasDraft && typeof previewToken === 'string' && previewToken.trim().length > 0;

    const displayUrl = url?.split(/[?#]/, 1)[0];

    return (
        <div className="mx-auto max-w-5xl overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm [overflow-wrap:anywhere]">
            <div className="grid lg:grid-cols-[3fr_2fr]">
                <div className="p-5 sm:p-7">
                    <h1 className="text-2xl font-bold tracking-tight text-gray-900 sm:text-3xl">Your Google Search ad draft</h1>
                    {hasDraft ? (
                        <article aria-label="Draft Google Search ad" className="mt-5">
                            <p className="text-sm font-semibold text-gray-900">Sponsored</p>
                            <p className="mt-1 text-sm text-gray-600">{displayUrl}</p>
                            <h2 className="mt-2 text-xl font-medium leading-tight text-blue-800">{headlines.slice(0, 3).join(' | ')}</h2>
                            <p className="mt-2 leading-relaxed text-gray-700">{descriptions.slice(0, 2).join(' ')}</p>
                        </article>
                    ) : (
                        <p className="mt-4 text-gray-700">We could not create a complete ad from this page.</p>
                    )}
                    {notes.length > 0 && (
                        <ul className="mt-4 space-y-1 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                            {notes.map((note, index) => <li key={index}>{note}</li>)}
                        </ul>
                    )}
                    {onRestart && (
                        <button type="button" onClick={onRestart} className="mt-3 py-3 text-sm font-semibold text-brand-darker underline underline-offset-4 hover:text-brand-dark">
                            Preview another website
                        </button>
                    )}
                </div>
                <div className="flex flex-col justify-center border-t border-gray-200 bg-gray-50 p-5 sm:p-7 lg:border-l lg:border-t-0">
                    <h2 className="text-xl font-bold text-gray-900">Build your campaign</h2>
                    <p className="mt-2 leading-relaxed text-gray-700">
                        {canSave
                            ? 'Create a free account to keep this draft. You review the campaign and budget before launch.'
                            : 'This preview is unavailable to save. You can still start a free workspace.'}
                    </p>
                    <Link href={canSave ? `/register?preview_token=${encodeURIComponent(previewToken)}` : '/register'}
                        onClick={canSave ? onSaveClick : undefined}
                        className={`${CTA_PRIMARY} ${CTA_SIZE_COMPACT} mt-5 sm:self-start`}>
                        {canSave ? 'Save this ad draft' : 'Create a free account'}
                    </Link>
                    {canSave && <PreviewFollowUp key={previewToken} previewToken={previewToken} website={url} />}
                </div>
            </div>

            {forecast && <SearchForecast forecast={forecast} />}
            <BrandDetails visuals={visuals} />
        </div>
    );
}
