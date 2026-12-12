import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { brandTint, CtaLink } from '@/Components/Marketing/Hero';

const example = { spend: '1000', rate: '40', diy: '4', starter: '1', quote: '', agency: '1' };

// Store cents and hundredths of an hour as integers. The input bounds keep even
// the largest hourly rate × hours product within Number.MAX_SAFE_INTEGER.
function hundredths(value, hours = false) {
    let text = value.trim();
    if (!hours) {
        text = text.replace(/^(?:USD|US\$|\$)\s*/i, '');
        if (/^\d{1,3}(?:,\d{3}){1,2}(?:\.\d{1,2})?$/.test(text)) text = text.replaceAll(',', '');
    }
    if (!/^(?:\d{1,7}(?:[.,]\d{0,2})?|[.,]\d{1,2})$/.test(text)) return null;
    const [whole, fraction = ''] = text.split(/[.,]/);
    const amount = Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
    return hours && amount > 74400 ? null : amount;
}

function usd(cents) {
    const fraction = cents % 100;
    return 'US$' + Math.floor(cents / 100).toLocaleString('en-US')
        + (fraction ? '.' + String(fraction).padStart(2, '0') : '');
}

function option(name, fee, hours, spend, rate) {
    const time = Math.floor((hours * rate + 50) / 100);
    return { name, fee, time, cash: spend + fee, total: spend + fee + time };
}

export default function ManagementCostCalculator({ starterPriceCents, previewCta }) {
    const [values, setValues] = useState(example);
    const hasQuote = values.quote.trim() !== '';
    const fields = [
        ['spend', 'Monthly ad spend'],
        ['rate', 'Value of your time per hour'],
        ['diy', 'Your hours doing it yourself', true],
        ['starter', 'Your hours with Site to Spend', true],
        ['quote', 'Monthly agency fee (optional)'],
        ['agency', 'Your hours with an agency', true],
    ];
    const amounts = Object.fromEntries(fields.map(([key, , hours]) => [
        key, !hasQuote && (key === 'quote' || key === 'agency') ? 0 : hundredths(values[key], hours),
    ]));
    const valid = !Object.values(amounts).includes(null);
    const { spend, rate, diy, starter, quote, agency } = amounts;
    const rows = valid ? [
        option('Do it yourself', 0, diy, spend, rate),
        option('Site to Spend', starterPriceCents, starter, spend, rate),
        ...(hasQuote ? [option('Your agency quote', quote, agency, spend, rate)] : []),
    ] : [];
    const difference = valid ? rows[1].total - rows[0].total : 0;

    return (
        <section id="cost-calculator" aria-labelledby="compare-costs" className="mb-10 scroll-mt-20 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-8">
            <h2 id="compare-costs" className="text-2xl font-bold tracking-tight text-gray-900">Compare your monthly costs</h2>
            <p className="mt-2 text-gray-600">
                Edit the example in US dollars. Include your monthly hours for approvals and reviewing leads.
                Enter an agency fee without ad spend to add a third option.
            </p>
            <div className="mt-5 grid grid-cols-1 gap-x-5 gap-y-4 sm:grid-cols-2">
                {fields.map(([key, label, hours]) => {
                    const disabled = key === 'agency' && !hasQuote;
                    const invalid = amounts[key] === null;
                    return (
                        <div key={key}>
                            <label htmlFor={'cost-' + key} className="block text-sm font-medium text-gray-800">{label}</label>
                            <div className="relative mt-1.5">
                                <input
                                    type="text" inputMode="decimal" autoComplete="off" id={'cost-' + key}
                                    value={values[key]} disabled={disabled}
                                    placeholder={key === 'quote' ? 'Enter a quote' : undefined}
                                    onChange={event => setValues({ ...values, [key]: event.target.value })}
                                    aria-invalid={invalid} aria-describedby={invalid ? 'issue-' + key : undefined}
                                    className="block min-h-[44px] w-full min-w-0 rounded-lg border-gray-300 pr-14 text-base text-gray-900 tabular-nums focus:border-brand-dark focus:ring-brand-dark disabled:bg-gray-100 disabled:text-gray-500"
                                />
                                <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-gray-500">{hours ? 'hrs' : 'USD'}</span>
                            </div>
                            {invalid && <p id={'issue-' + key} className="mt-1 text-sm text-red-700">
                                {hours ? 'Use 0 to 744 hours with up to two decimals.' : 'Enter a positive amount or zero, with up to 7 digits and 2 decimal places.'}
                            </p>}
                        </div>
                    );
                })}
            </div>
            <button type="button" onClick={() => setValues(example)} className="my-1 min-h-[44px] text-sm font-semibold text-brand-darker underline underline-offset-4">
                Restore example
            </button>
            <div aria-live="polite" aria-atomic="true">
                {valid ? (
                    <>
                        <div className={hasQuote ? 'grid grid-cols-1 gap-3 md:grid-cols-3' : 'grid grid-cols-1 gap-3 sm:grid-cols-2'}>
                            {rows.map(row => (
                                <section key={row.name} aria-label={row.name} className="min-w-0 rounded-xl bg-gray-50 p-4 tabular-nums">
                                    <h3 className="mb-3 font-semibold text-gray-900">{row.name}</h3>
                                    <dl className="space-y-1.5 text-sm text-gray-700">
                                        {[
                                            ['Management fee', row.fee], ['Ad spend + fee', row.cash], ['Your time', row.time],
                                        ].map(([name, amount]) => (
                                            <div key={name} className="flex flex-wrap justify-between gap-x-2">
                                                <dt>{name}</dt><dd>{usd(amount)}</dd>
                                            </div>
                                        ))}
                                        <div className="border-t border-gray-200 pt-2">
                                            <dt>Including your time</dt>
                                            <dd className="break-words text-xl font-bold text-gray-900">{usd(row.total)}</dd>
                                        </div>
                                    </dl>
                                </section>
                            ))}
                        </div>
                        <p className="mt-4 rounded-lg px-4 py-3 text-sm font-medium text-brand-darker" style={{ backgroundColor: brandTint(7) }}>
                            Including your time, Site to Spend costs {difference === 0 ? 'the same as doing it yourself' : usd(Math.abs(difference)) + (difference < 0 ? ' less' : ' more') + ' per month than doing it yourself'}.
                        </p>
                    </>
                ) : <p className="text-sm font-medium text-red-700">Check the highlighted entries to see your totals.</p>}
            </div>
            <p className="mt-4 text-sm leading-relaxed text-gray-600">
                Your time is an estimate. Only ad spend and fees are cash costs. Taxes, one-off work and any early cancellation fees are excluded.{' '}
                <Link href="/pricing" className="font-semibold text-brand-darker underline underline-offset-4">Check pricing and account terms</Link>
            </p>
            <CtaLink href={previewCta.href} className="mt-4 inline-flex min-h-[44px] items-center rounded-lg bg-brand-dark px-5 py-3 font-semibold text-white hover:bg-brand-darker">
                {previewCta.label}
            </CtaLink>
        </section>
    );
}
