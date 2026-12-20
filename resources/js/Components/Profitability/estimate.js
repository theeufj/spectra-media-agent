import { useMemo } from 'react';
import { calculate } from './calculate';

export const symbols = { AUD: '$', USD: '$', GBP: '£', NZD: '$', CAD: '$', EUR: '€' };

export const fields = [
    { key: 'budget_cents', label: 'Monthly ad budget', max: 500000 },
    { key: 'cpc_cents', label: 'Cost per click', max: 10000 },
    { key: 'lead_rate_bps', label: 'Clicks to leads', max: 100, percent: true },
    { key: 'close_rate_bps', label: 'Leads to sales', max: 100, percent: true },
    { key: 'profit_cents', label: 'Gross profit per sale', max: 500000 },
];

export function formatMoney(currency, cents, precision = false) {
    const digits = precision || cents % 100 ? 2 : 0;
    return (cents < 0 ? '−' : '') + symbols[currency] +
        (Math.abs(cents) / 100).toLocaleString('en-US', { minimumFractionDigits: digits, maximumFractionDigits: digits });
}

export function toForm(example) {
    return Object.fromEntries(Object.entries(example).map(([key, value]) =>
        [key, key === 'currency' ? value : String(value / 100)]));
}

// Convert decimal text directly to cents / basis points, including phones
// whose decimal keyboard emits a comma. Reject ambiguous precision.
export function hundredths(value, max) {
    let text = String(value).trim();
    if (/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/.test(text)) text = text.replaceAll(',', '');
    if (!/^(?:\d{1,6}([.,]\d{0,2})?|[.,]\d{1,2})$/.test(text)) return null;
    const [whole, fraction = ''] = text.split(/[.,]/);
    const number = Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
    return number > 0 && number <= max * 100 ? number : null;
}

export function parseFields(values) {
    const inputs = { currency: values.currency };
    for (const field of fields) inputs[field.key] = hundredths(values[field.key], field.max);
    return inputs;
}

// All monetary calculations stay in the browser. Only public website
// information and the chosen market go to the discovery endpoints.
export function useEstimate(values) {
    return useMemo(() => {
        const inputs = parseFields(values);
        const valid = !Object.values(inputs).includes(null);
        return { inputs, valid, result: valid ? calculate(inputs) : null };
    }, [values]);
}
