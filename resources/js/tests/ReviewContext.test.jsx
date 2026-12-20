import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import AccountReview from '@/Components/Profitability/AccountReview';
import { agencyBrief } from '@/Components/Profitability/ReviewDownloads';
import { parseReviewCsv } from '@/Components/Profitability/reviewCsv';
import { accountReview, reviewInputs } from '@/Components/Profitability/reviewModel';

const field = key => document.getElementById('review-' + key);
const edit = (key, value) => fireEvent.change(field(key), { target: { value } });
const submit = () => fireEvent.click(field('submit'));
const toggleDetails = () => fireEvent.click(field('details').querySelector('summary'));
const minimum = { business: 'Solar', currency: 'AUD', spend: '80.25', clicks: '10' };
const details = {
    model: 'service', offer: 'Rooftop solar installation', market: 'Brisbane', win: 'Signed quote and deposit',
    timezone: 'Australia/Brisbane', changeDate: '2026-01-18', expected: 'Two more enquiries per week',
    payback: '30', sitelinkSpend: '12,35', notes: 'Three site visits',
};

function assess(form, file) {
    const { errors, values } = reviewInputs(form, file);
    expect(errors).toEqual({});
    return accountReview('agency', form, file, values);
}

describe('Business details for an independent AI review', () => {
    beforeEach(() => vi.stubGlobal('fetch', vi.fn()));
    afterEach(() => {
        expect(fetch).not.toHaveBeenCalled();
        vi.unstubAllGlobals();
    });

    it('keeps the business context separate from the agency brief and preserves zeros and unknowns', () => {
        const form = {
            ...minimum, start: '2026-02-01', end: '2026-02-28', fees: '0', conversions: '1.5',
            goal: 'Qualified lead', tracking: 'Checked', change: 'Bids', approval: 'Within approval',
        };
        const plain = assess(form);
        expect(plain.context).toMatchObject({ payback: null, includeKeywords: false, values: { sitelinkSpend: null } });
        const review = assess({ ...form, ...details, market: ' Brisbane ', includeKeywords: true });
        expect(review.context).toEqual({
            model: 'service', offer: details.offer, market: 'Brisbane', win: details.win, timezone: details.timezone,
            changeDate: '2026-01-18', expected: details.expected, payback: 30, notes: details.notes, includeKeywords: false,
            goal: form.goal, tracking: form.tracking, change: form.change, approval: form.approval,
            values: {
                spend: 8025, clicks: 10, impressions: null, conversions: 1.5, leads: null, sales: null, profit: null,
                fees: 0, cap: null, limit: null, sitelinks: null, visits: null, sitelinkSpend: 1235,
            },
        });
        expect(agencyBrief(review)).toEqual(agencyBrief(plain));
    });

    it.each(['agent', 'agency'])('allows a minimal %s review and retains optional details when editing', mode => {
        render(<AccountReview mode={mode} />);
        edit('spend', '80');
        edit('clicks', '10');
        submit();
        fireEvent.click(screen.getByText('Edit review'));
        expect(field('details')).not.toHaveAttribute('open');
        expect(Array.from(field('model').options, option => option.value)).toEqual(['', 'subscription', 'service', 'store', 'other']);
        toggleDetails();
        for (const [key, value] of Object.entries(details)) edit(key, value);
        submit();
        expect(screen.getByText(/Rooftop solar installation/)).toBeVisible();
        expect(screen.getByText(/Signed quote and deposit/)).toBeVisible();
        fireEvent.click(screen.getByText('Edit review'));
        for (const [key, value] of Object.entries(details)) expect(field(key)).toHaveValue(value);
    });

    it('reopens collapsed details and focuses the invalid amount or count', () => {
        render(<AccountReview mode="agent" />);
        edit('spend', '80');
        edit('clicks', '10');
        toggleDetails();
        edit('payback', '1.5');
        edit('sitelinkSpend', '80.01');
        toggleDetails();
        submit();
        expect(field('details')).toHaveAttribute('open');
        expect(field('payback')).toHaveFocus();
        edit('payback', '30');
        toggleDetails();
        submit();
        expect(field('sitelinkSpend')).toHaveFocus();
        expect(field('sitelinkSpend')).toHaveAccessibleDescription(/cannot exceed ad spend/);
        edit('sitelinkSpend', '-1');
        expect(field('sitelinkSpend')).toHaveAttribute('aria-invalid', 'true');
        edit('sitelinkSpend', '0');
        submit();
        expect(screen.getByText('Edit review')).toBeVisible();
    });

    it('accepts explicit keyword consent only for keyword reports', () => {
        for (const column of ['Keyword', 'Search term', 'Campaign', 'Landing page']) {
            const file = parseReviewCsv(column + ',Cost,Clicks\nexample.org,3,1');
            expect(assess(minimum, file).context.includeKeywords).toBe(false);
            expect(assess({ ...minimum, includeKeywords: true }, file).context.includeKeywords).toBe(column === 'Keyword');
        }
    });

    it('clears all details and consent on a fresh import or reset', async () => {
        render(<AccountReview mode="agency" />);
        const load = async (column, spend) => {
            const csv = new File([column + ',Cost (AUD),Clicks\nsolar,' + spend + ',3'], 'ads.csv');
            fireEvent.change(field('csv'), { target: { files: [csv] } });
            await waitFor(() => expect(field('spend')).toHaveValue(spend));
        };
        expect(field('includeKeywords')).toBeNull();
        await load('Search term', '2.50');
        expect(field('includeKeywords')).toBeNull();
        await load('Keyword', '2.75');
        expect(field('includeKeywords')).not.toBeChecked();
        toggleDetails();
        for (const [key, value] of Object.entries(details)) edit(key, value);
        fireEvent.click(field('includeKeywords'));
        await load('Keyword', '3.50');
        for (const key of Object.keys(details)) expect(field(key)).toHaveValue('');
        expect(field('includeKeywords')).not.toBeChecked();
        fireEvent.click(field('includeKeywords'));
        edit('notes', 'Four site visits');
        fireEvent.click(screen.getByText('Remove & reset'));
        expect(field('includeKeywords')).toBeNull();
        expect(field('notes')).toHaveValue('');
        await load('Keyword', '4.00');
        expect(field('includeKeywords')).not.toBeChecked();
    });
});
